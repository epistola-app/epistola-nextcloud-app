<?php

declare(strict_types=1);

namespace OCA\Epistola\Epistola;

use OCA\Epistola\Connection\Connection;
use OCA\Epistola\Epistola\Model\Catalog;
use OCA\Epistola\Epistola\Model\CatalogRef;
use OCA\Epistola\Epistola\Model\CollectedBatch;
use OCA\Epistola\Epistola\Model\CollectedResult;
use OCA\Epistola\Epistola\Model\Environment;
use OCA\Epistola\Epistola\Model\GenerationRequest;
use OCA\Epistola\Epistola\Model\JobItem;
use OCA\Epistola\Epistola\Model\JobState;
use OCA\Epistola\Epistola\Model\JobStatus;
use OCA\Epistola\Epistola\Model\Partitions;
use OCA\Epistola\Epistola\Model\Submission;
use OCA\Epistola\Epistola\Model\Template;
use OCA\Epistola\Epistola\Model\TemplateRelease;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IResponse;
use OCP\Http\Client\LocalServerException;

/**
 * The Epistola API over Nextcloud's HTTP client (ADR 0006).
 *
 * Nextcloud's client is used rather than a bundled one, so the app brings no
 * second Guzzle into the server's process. It refuses private addresses unless
 * the administrator allows them for the whole server, and this client follows that.
 */
final class HttpEpistolaApi implements EpistolaApi {
	private const JSON = 'application/vnd.epistola.v2+json';
	private const NDJSON = 'application/vnd.epistola.v2+ndjson';
	private const PROBLEM = 'application/problem+json';
	private const PAGE_SIZE = 100;
	private const TIMEOUT_SECONDS = 30;
	/** Someone waits for the form to open, and it can open without the answer. */
	private const PING_TIMEOUT_SECONDS = 5;

	public function __construct(
		private readonly IClient $client,
		private readonly Connection $connection,
		private readonly ClientIdentity $identity,
		private readonly ?string $nodeId = null,
	) {
	}

	public function listCatalogs(): array {
		return $this->allPages('/catalogs', [], static function (array $item): Catalog {
			return new Catalog(
				new CatalogRef(self::string($item, 'registry'), self::string($item, 'namespace'), self::string($item, 'catalogKey')),
				self::string($item, 'name'),
			);
		});
	}

	public function listEnvironments(): array {
		return $this->allPages('/environments', [], static fn (array $item): Environment => new Environment(
			self::string($item, 'key'),
			self::string($item, 'name'),
			($item['production'] ?? false) === true,
		));
	}

	public function listTemplates(CatalogRef $catalog, ?string $environment): array {
		$query = $environment !== null ? ['environmentKey' => $environment] : [];
		return $this->allPages($this->catalogPath($catalog) . '/templates', $query, static function (array $item): Template {
			$releases = [];
			foreach (is_array($item['releases'] ?? null) ? $item['releases'] : [] as $release) {
				if (is_array($release) && is_string($release['releaseId'] ?? null)) {
					$releases[] = new TemplateRelease(
						$release['releaseId'],
						is_string($release['version'] ?? null) ? $release['version'] : null,
						($release['status'] ?? null) === 'draft',
					);
				}
			}
			$description = is_string($item['description'] ?? null) && trim($item['description']) !== '' ? $item['description'] : null;
			return new Template(self::string($item, 'key'), self::string($item, 'name'), $releases, $description);
		});
	}

	public function dataContract(CatalogRef $catalog, string $release, string $templateKey): array {
		$path = $this->catalogPath($catalog) . '/releases/' . rawurlencode($release) . '/templates/' . rawurlencode($templateKey);
		try {
			$schema = $this->json($this->send('GET', $path . '/data-contract', ['headers' => ['Accept' => 'application/schema+json, ' . self::PROBLEM]]));
		} catch (EpistolaException $e) {
			if ($e->status !== 404) {
				throw $e;
			}
			// New in contract 2.2, and Suite 2.2.2 still implements 2.1. There the
			// template itself has the schema, with references to shared types left in;
			// a field behind one is not prefilled. A template that does not exist
			// answers 404 here as well.
			$schema = $this->json($this->send('GET', $path))['dataModel'] ?? [];
		}
		/** @var array<string, mixed> $schema */
		return is_array($schema) ? $schema : [];
	}

	public function generate(#[\SensitiveParameter] GenerationRequest $request): Submission {
		$body = $this->json($this->send('POST', '/documents/generate', [
			'headers' => ['Content-Type' => self::JSON],
			'body' => json_encode($request->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
		]));
		return new Submission(self::string($body, 'requestId'), JobState::parse($body['status'] ?? null), self::formUrl($body));
	}

	public function jobStatus(string $requestId): JobStatus {
		$body = $this->json($this->send('GET', '/documents/jobs/' . rawurlencode($requestId)));
		return new JobStatus(
			self::string($body, 'requestId'),
			JobState::parse($body['status'] ?? null),
			self::formUrl($body),
			is_string($body['cancelReason'] ?? null) ? $body['cancelReason'] : null,
		);
	}

	public function jobItems(string $requestId): array {
		$body = $this->json($this->send('GET', '/documents/jobs/' . rawurlencode($requestId) . '/items', ['query' => ['size' => self::PAGE_SIZE]]));
		$items = [];
		foreach (is_array($body['items'] ?? null) ? $body['items'] : [] as $item) {
			if (is_array($item)) {
				$items[] = new JobItem(
					JobState::parse($item['status'] ?? null),
					self::optionalString($item, 'correlationId'),
					self::optionalString($item, 'documentId'),
					self::optionalString($item, 'filename'),
				);
			}
		}
		return $items;
	}

	public function collect(?int $acknowledgeUpTo, int $limit): CollectedBatch {
		$response = $this->send('POST', '/generation/collect', [
			'headers' => [
				'Content-Type' => self::JSON,
				'Accept' => self::NDJSON . ', ' . self::PROBLEM,
				// lz4 and zstd are not standard PHP extensions (ADR 0003).
				'Accept-Encoding' => 'gzip',
			],
			'body' => json_encode(['acknowledgeUpTo' => $acknowledgeUpTo, 'limit' => $limit], JSON_THROW_ON_ERROR),
		]);
		return self::parseCollectStream(self::bodyString($response));
	}

	public function download(string $documentId) {
		$response = $this->send('GET', '/documents/' . rawurlencode($documentId) . '/content', [
			'headers' => ['Accept' => 'application/pdf, ' . self::PROBLEM],
			'stream' => true,
		]);
		$body = $response->getBody();
		// Buffered, on disk when it is large, so the whole document is known to have
		// arrived, and its size with it, before anything is written for the user.
		$stream = fopen('php://temp', 'r+b');
		if ($stream === false) {
			throw new EpistolaUnavailable('Could not buffer a downloaded document');
		}
		if (is_resource($body)) {
			$size = stream_copy_to_stream($body, $stream);
			fclose($body);
		} else {
			$size = fwrite($stream, (string)$body);
		}
		$announced = $response->getHeader('Content-Length');
		$encoded = $response->getHeader('Content-Encoding') !== '';
		if ($size === false || $size === 0 || (!$encoded && ctype_digit($announced) && $size < (int)$announced)) {
			fclose($stream);
			throw new EpistolaUnavailable('A document did not download completely');
		}
		rewind($stream);
		return $stream;
	}

	public function delete(string $documentId): void {
		$this->send('DELETE', '/documents/' . rawurlencode($documentId));
	}

	public function formEmbedOrigins(): ?array {
		// Without our node id. Epistola takes a ping that has one for a node that is
		// collecting again and gives it partitions, outside the rules that keep
		// results from getting lost then (ADR 0013).
		$body = $this->json($this->request('POST', $this->connection->apiBase() . '/ping', [
			'headers' => ['Content-Type' => self::JSON],
			'body' => '{}',
			'timeout' => self::PING_TIMEOUT_SECONDS,
		]));
		$details = is_array($body['details'] ?? null) ? $body['details'] : [];
		$origins = $details['formEmbedOrigins'] ?? null;
		return is_array($origins) ? array_values(array_filter($origins, is_string(...))) : null;
	}

	/**
	 * Parses a collect response: one result per line, the meta line last. The
	 * body is decoded here if the HTTP client left it compressed.
	 */
	public static function parseCollectStream(string $body): CollectedBatch {
		if (str_starts_with($body, "\x1f\x8b")) {
			$decoded = @gzdecode($body);
			if ($decoded === false) {
				throw new EpistolaUnavailable('The collect feed sent a gzip body that does not decode');
			}
			$body = $decoded;
		}

		$results = [];
		$hasMore = false;
		$sawMeta = false;
		$partitions = null;
		foreach (preg_split('/\r?\n/', $body) ?: [] as $line) {
			if (trim($line) === '') {
				continue;
			}
			$node = json_decode($line, true);
			if (!is_array($node)) {
				throw new EpistolaUnavailable('The collect feed sent a line that is not JSON');
			}
			if (($node['_meta'] ?? false) === true) {
				$hasMore = ($node['hasMore'] ?? false) === true;
				$partitions = Partitions::parse($node['partitions'] ?? null);
				$sawMeta = true;
				continue;
			}
			$results[] = new CollectedResult(
				sequence: is_int($node['sequence'] ?? null) ? $node['sequence'] : throw new EpistolaUnavailable('A collected result has no sequence'),
				requestId: self::string($node, 'requestId'),
				batchId: self::optionalString($node, 'batchId'),
				state: JobState::parse($node['status'] ?? null),
				documentId: self::optionalString($node, 'documentId'),
				correlationId: self::optionalString($node, 'correlationId'),
				catalog: new CatalogRef(self::string($node, 'registry'), self::string($node, 'namespace'), self::string($node, 'catalogKey')),
				templateKey: self::string($node, 'templateKey'),
				filename: self::optionalString($node, 'filename'),
				error: self::optionalString($node, 'error'),
				cancelReason: self::optionalString($node, 'cancelReason'),
			);
		}
		if (!$sawMeta) {
			// The meta line comes last. Without it the stream was cut off, and
			// acting on part of it would acknowledge what was never seen whole.
			throw new EpistolaUnavailable('The collect feed ended without its meta line');
		}
		usort($results, static fn (CollectedResult $a, CollectedResult $b): int => $a->sequence <=> $b->sequence);
		return new CollectedBatch($results, $hasMore, $partitions);
	}

	/**
	 * @template T
	 * @param array<string, scalar> $query
	 * @param callable(array<array-key, mixed>): T $map
	 * @return list<T>
	 */
	private function allPages(string $path, array $query, callable $map): array {
		$items = [];
		$page = 0;
		do {
			$body = $this->json($this->send('GET', $path, ['query' => $query + ['page' => $page, 'size' => self::PAGE_SIZE]]));
			foreach (is_array($body['items'] ?? null) ? $body['items'] : [] as $item) {
				if (is_array($item)) {
					$items[] = $map($item);
				}
			}
			$totalPages = is_array($body['page'] ?? null) && is_int($body['page']['totalPages'] ?? null) ? $body['page']['totalPages'] : 1;
			$page++;
		} while ($page < $totalPages);
		return $items;
	}

	/** @param array<string, mixed> $options */
	private function send(string $method, string $path, #[\SensitiveParameter] array $options = []): IResponse {
		$options['headers'] = ($options['headers'] ?? []) + ['X-EP-Node-Id' => $this->nodeId ?? $this->identity->nodeId()];
		return $this->request($method, $this->connection->apiBase() . '/tenants/' . rawurlencode($this->connection->tenant) . $path, $options);
	}

	/** @param array<string, mixed> $options */
	private function request(string $method, string $url, #[\SensitiveParameter] array $options): IResponse {
		$options['headers'] = ($options['headers'] ?? []) + [
			'Authorization' => 'ApiKey ' . $this->connection->apiKey(),
			'Accept' => self::JSON . ', ' . self::PROBLEM,
			'User-Agent' => $this->identity->userAgent(),
		];
		$options['timeout'] ??= self::TIMEOUT_SECONDS;
		$options['http_errors'] = false;
		// No override of Nextcloud's own rule on local addresses: an Epistola on
		// the same network needs allow_local_remote_servers, as any other service.

		try {
			$response = match ($method) {
				'GET' => $this->client->get($url, $options),
				'POST' => $this->client->post($url, $options),
				'DELETE' => $this->client->delete($url, $options),
				default => throw new \LogicException('Unsupported method ' . $method),
			};
		} catch (\LogicException $e) {
			throw $e;
		} catch (LocalServerException) {
			throw new EpistolaUnavailable('Nextcloud does not connect to local addresses unless allow_local_remote_servers is set', localAddress: true);
		} catch (\Exception $e) {
			throw new EpistolaUnavailable('Epistola could not be reached: ' . $e->getMessage());
		}

		if ($response->getStatusCode() >= 400) {
			throw EpistolaException::fromResponse($response->getStatusCode(), self::bodyString($response));
		}
		return $response;
	}

	/** @return array<array-key, mixed> */
	private function json(IResponse $response): array {
		$decoded = json_decode(self::bodyString($response), true);
		if (!is_array($decoded)) {
			throw new EpistolaUnavailable('Epistola answered with something that is not JSON');
		}
		return $decoded;
	}

	private static function bodyString(IResponse $response): string {
		$body = $response->getBody();
		if (is_resource($body)) {
			$contents = stream_get_contents($body);
			fclose($body);
			return $contents === false ? '' : $contents;
		}
		return (string)$body;
	}

	private function catalogPath(CatalogRef $catalog): string {
		return '/catalogs/' . rawurlencode($catalog->registry) . '/' . rawurlencode($catalog->namespace) . '/' . rawurlencode($catalog->catalogKey);
	}

	/** @param array<array-key, mixed> $body */
	private static function formUrl(array $body): ?string {
		$interactive = $body['interactive'] ?? null;
		return is_array($interactive) ? self::optionalString($interactive, 'url') : null;
	}

	/** @param array<array-key, mixed> $node */
	private static function string(array $node, string $key): string {
		$value = $node[$key] ?? null;
		if (!is_string($value)) {
			throw new EpistolaUnavailable("Epistola's answer lacks $key");
		}
		return $value;
	}

	/** @param array<array-key, mixed> $node */
	private static function optionalString(array $node, string $key): ?string {
		return is_string($node[$key] ?? null) ? $node[$key] : null;
	}
}
