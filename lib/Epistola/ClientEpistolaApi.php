<?php

declare(strict_types=1);

namespace OCA\Epistola\Epistola;

use OCA\Epistola\Connection\Connection;
use OCA\Epistola\Epistola\Model\Catalog;
use OCA\Epistola\Epistola\Model\CatalogRef;
use OCA\Epistola\Epistola\Model\CollectedBatch;
use OCA\Epistola\Epistola\Model\Environment;
use OCA\Epistola\Epistola\Model\GenerationRequest;
use OCA\Epistola\Epistola\Model\JobItem;
use OCA\Epistola\Epistola\Model\JobState;
use OCA\Epistola\Epistola\Model\JobStatus;
use OCA\Epistola\Epistola\Model\Submission;
use OCA\Epistola\Epistola\Model\Template;
use OCA\Epistola\Epistola\Model\TemplateRelease;
use OCA\Epistola\Vendor\Epistola\Client\Auth\ApiKey;
use OCA\Epistola\Vendor\Epistola\Client\EpistolaClient;
use OCA\Epistola\Vendor\Epistola\Client\Exception\ApiException;
use OCA\Epistola\Vendor\Epistola\Client\Exception\EpistolaException as ClientException;
use OCA\Epistola\Vendor\Epistola\Client\Exception\ProblemDetailException;
use OCA\Epistola\Vendor\Epistola\Client\Http\Transport;
use OCA\Epistola\Vendor\Epistola\Client\Model\CatalogDto;
use OCA\Epistola\Vendor\Epistola\Client\Model\CatalogReleaseStatus;
use OCA\Epistola\Vendor\Epistola\Client\Model\CatalogTemplateDto;
use OCA\Epistola\Vendor\Epistola\Client\Model\CatalogTemplateRelease;
use OCA\Epistola\Vendor\Epistola\Client\Model\DocumentGenerationItemDto;
use OCA\Epistola\Vendor\Epistola\Client\Model\EnvironmentDto;
use OCA\Epistola\Vendor\Epistola\Client\Model\GenerateDocumentRequest;
use OCA\Epistola\Vendor\Epistola\Client\Model\InteractiveGenerationRequest;
use OCA\Epistola\Vendor\Epistola\Client\Model\PageMeta;
use OCA\Epistola\Vendor\Epistola\Client\Model\PingRequest;

/**
 * The Epistola API through the contract's own PHP client (ADR 0014). Everything of
 * that client stays behind this class: the rest of the app sees its own models and
 * exceptions.
 */
final class ClientEpistolaApi implements EpistolaApi {
	private const PAGE_SIZE = 100;

	private ?EpistolaClient $client = null;
	private ?CollectFeed $feed = null;

	public function __construct(
		private readonly Transport $transport,
		private readonly Connection $connection,
		private readonly ClientIdentity $identity,
		private readonly ?string $nodeId = null,
	) {
	}

	public function listCatalogs(): array {
		return $this->allPages(
			fn (int $page) => $this->client()->catalogs()->listCatalogs($this->connection->tenant, page: $page, size: self::PAGE_SIZE),
			static fn (CatalogDto $catalog): Catalog => new Catalog(new CatalogRef($catalog->registry, $catalog->namespace, $catalog->catalogKey), $catalog->name),
		);
	}

	public function listEnvironments(): array {
		return $this->allPages(
			fn (int $page) => $this->client()->environments()->listEnvironments($this->connection->tenant, page: $page, size: self::PAGE_SIZE),
			static fn (EnvironmentDto $environment): Environment => new Environment($environment->key, $environment->name, $environment->production),
		);
	}

	public function listTemplates(CatalogRef $catalog, ?string $environment): array {
		return $this->allPages(
			fn (int $page) => $this->client()->templates()->listCatalogTemplates(
				$this->connection->tenant, $catalog->registry, $catalog->namespace, $catalog->catalogKey,
				environmentKey: $environment, page: $page, size: self::PAGE_SIZE,
			),
			static fn (CatalogTemplateDto $template): Template => new Template(
				$template->key,
				$template->name,
				array_map(static fn (CatalogTemplateRelease $release): TemplateRelease => new TemplateRelease(
					$release->releaseId, $release->version, $release->status === CatalogReleaseStatus::Draft,
				), $template->releases),
				trim($template->description ?? '') !== '' ? $template->description : null,
			),
		);
	}

	public function dataContract(CatalogRef $catalog, string $release, string $templateKey): array {
		$address = [$this->connection->tenant, $catalog->registry, $catalog->namespace, $catalog->catalogKey, $release, $templateKey];
		try {
			$schema = $this->ask(fn () => $this->client()->templates()->getTemplateDataContract(...$address));
		} catch (EpistolaException $e) {
			if ($e->status !== 404) {
				throw $e;
			}
			// New in contract 2.2, and Suite 2.2.2 still implements 2.1. There the
			// template itself has the schema, with references to shared types left in;
			// a field behind one is not prefilled. A template that does not exist
			// answers 404 here as well.
			$schema = $this->ask(fn () => $this->client()->templates()->getTemplate(...$address)->dataModel);
		}
		/** @var array<string, mixed> */
		return json_decode(json_encode($schema, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
	}

	public function generate(#[\SensitiveParameter] GenerationRequest $request): Submission {
		$job = $this->ask(fn () => $this->client()->generation()->generateDocument($this->connection->tenant, new GenerateDocumentRequest(
			namespace: $request->catalog->namespace,
			catalogKey: $request->catalog->catalogKey,
			templateKey: $request->templateKey,
			data: $request->data,
			registry: $request->catalog->registry,
			environmentKey: $request->environment,
			filename: $request->filename,
			correlationId: $request->correlationId,
			routingKey: $request->routingKey,
			interactive: $request->interaction === null ? null : new InteractiveGenerationRequest(
				trigger: $request->interaction->trigger->value,
				returnUrl: $request->interaction->returnUrl,
				title: $request->interaction->title,
				locale: $request->interaction->locale,
			),
		)));
		return new Submission($job->requestId, JobState::of($job->status), $job->interactive?->url);
	}

	public function jobStatus(string $requestId): JobStatus {
		$job = $this->ask(fn () => $this->client()->generation()->getGenerationJobStatus($this->connection->tenant, $requestId));
		$reason = $job->cancelReason;
		return new JobStatus($job->requestId, JobState::of($job->status), $job->interactive?->url, $reason instanceof \BackedEnum ? $reason->value : $reason);
	}

	public function jobItems(string $requestId): array {
		$items = $this->ask(fn () => $this->client()->generation()->listGenerationJobItems($this->connection->tenant, $requestId, size: self::PAGE_SIZE))->items;
		return array_map(static fn (DocumentGenerationItemDto $item): JobItem => new JobItem(
			JobState::of($item->status), $item->correlationId, $item->documentId, $item->filename,
		), $items);
	}

	public function collect(?int $acknowledgeUpTo, int $limit): CollectedBatch {
		return $this->ask(function () use ($acknowledgeUpTo, $limit): CollectedBatch {
			$this->feed ??= new CollectFeed($this->connection->apiBase(), $this->identity->forNode($this->nodeId), new ApiKey($this->connection->apiKey()), $this->transport);
			return $this->feed->collect($this->connection->tenant, $acknowledgeUpTo, $limit);
		});
	}

	public function download(string $documentId) {
		// Buffered, on disk when it is large, so the whole document is known to have
		// arrived, and its size with it, before anything is written for the user.
		$document = fopen('php://temp', 'w+b');
		if ($document === false) {
			throw new EpistolaUnavailable('Could not buffer a downloaded document');
		}
		try {
			$this->ask(fn () => $this->client()->generation()->downloadDocument($this->connection->tenant, $documentId)->writeTo($document));
			if (ftell($document) === 0) {
				throw new EpistolaUnavailable('A document arrived empty');
			}
		} catch (\Throwable $e) {
			fclose($document);
			throw $e;
		}
		rewind($document);
		return $document;
	}

	public function delete(string $documentId): void {
		$this->ask(fn () => $this->client()->generation()->deleteDocument($this->connection->tenant, $documentId));
	}

	public function formEmbedOrigins(): ?array {
		return $this->ask(fn () => $this->client()->system()->ping(new PingRequest()))->details?->formEmbedOrigins;
	}

	/**
	 * @template R of object{items: list<mixed>, page: PageMeta}
	 * @template T
	 * @param callable(int): R $list
	 * @param callable(mixed): T $map
	 * @return list<T>
	 */
	private function allPages(callable $list, callable $map): array {
		$items = [];
		$page = 0;
		do {
			$answer = $this->ask(static fn () => $list($page));
			$items = [...$items, ...array_map($map, $answer->items)];
			$page++;
		} while ($page < $answer->page->totalPages);
		return $items;
	}

	/**
	 * Runs an operation, and turns what the client throws into the app's own exceptions.
	 * They take no previous one, and are made here, so that the trace Nextcloud logs has
	 * none of the client's calls in it.
	 *
	 * @template T
	 * @param callable(): T $operation
	 * @return T
	 */
	private function ask(#[\SensitiveParameter] callable $operation): mixed {
		try {
			return $operation();
		} catch (ProblemDetailException $e) {
			throw new EpistolaException($e->statusCode, $e->type, $e->title !== '' ? $e->title : null, $e->detail);
		} catch (ApiException $e) {
			throw new EpistolaException($e->statusCode, null, null, null);
		} catch (ClientException $e) {
			throw new EpistolaUnavailable($e->getMessage());
		} catch (EpistolaUnavailable $e) {
			throw new EpistolaUnavailable($e->getMessage(), $e->localAddress);
		} catch (\InvalidArgumentException $e) {
			// Found before anything is sent, such as a URL with a query in the settings.
			throw new EpistolaUnavailable('Epistola cannot be asked this: ' . $e->getMessage());
		}
	}

	/** Made when it is first needed, so that a setting it refuses fails as a request does. */
	private function client(): EpistolaClient {
		return $this->client ??= new EpistolaClient($this->connection->apiBase(), $this->identity->forNode($this->nodeId), new ApiKey($this->connection->apiKey()), $this->transport);
	}
}
