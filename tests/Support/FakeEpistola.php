<?php

declare(strict_types=1);

namespace OCA\Epistola\Tests\Support;

use OCA\Epistola\Epistola\EpistolaApi;
use OCA\Epistola\Epistola\EpistolaException;
use OCA\Epistola\Epistola\EpistolaUnavailable;
use OCA\Epistola\Epistola\Model\Catalog;
use OCA\Epistola\Epistola\Model\CatalogRef;
use OCA\Epistola\Epistola\Model\CollectedBatch;
use OCA\Epistola\Epistola\Model\CollectedResult;
use OCA\Epistola\Epistola\Model\GenerationRequest;
use OCA\Epistola\Epistola\Model\JobItem;
use OCA\Epistola\Epistola\Model\JobState;
use OCA\Epistola\Epistola\Model\JobStatus;
use OCA\Epistola\Epistola\Model\Submission;
use OCA\Epistola\Epistola\Model\Template;

/**
 * An Epistola with a collect feed that behaves as the contract describes: a
 * server-side cursor that moves only when a collect call acknowledges, and
 * everything after the cursor delivered again until it does.
 */
final class FakeEpistola implements EpistolaApi {
	/** @var list<CollectedResult> */
	public array $feed = [];
	public int $cursor = 0;
	/** @var list<?int> the acknowledgeUpTo of every collect call */
	public array $acknowledgements = [];
	/** @var list<string> */
	public array $downloaded = [];
	/** @var list<string> */
	public array $deleted = [];
	/** @var list<GenerationRequest> */
	public array $generated = [];
	/** @var array<string, string> */
	public array $documents = [];
	public bool $unavailable = false;
	/** @var array<string, mixed> */
	public array $dataContract = [];
	/** @var list<array{catalog: CatalogRef, release: string, templateKey: string}> */
	public array $dataContractsRead = [];
	/** @var list<Catalog> */
	public array $catalogs = [];
	/** @var array<string, list<Template>> catalog ref => its templates */
	public array $templates = [];
	public int $catalogListings = 0;
	/** @var list<string>|null */
	public ?array $formEmbedOrigins = null;
	public int $pings = 0;
	/** @var array<string, list<JobItem>> */
	public array $jobItems = [];
	/** @var array<string, JobStatus> */
	public array $jobStatuses = [];

	public static function result(int $sequence, ?string $correlationId, JobState $state = JobState::Completed, ?string $cancelReason = null): CollectedResult {
		return new CollectedResult(
			$sequence,
			sprintf('0193a1b2-c3d4-7e5f-8a9b-%012d', $sequence),
			null,
			$state,
			$state === JobState::Completed ? "document-$sequence" : null,
			$correlationId,
			new CatalogRef('exchange.epistola.app', 'epistola', 'epistola-demo'),
			'simple-letter',
			'Brief - Bob - 2026-12-16.pdf',
			$state === JobState::Failed ? 'Rendering failed' : null,
			$cancelReason,
		);
	}

	public function listCatalogs(): array {
		if ($this->unavailable) {
			throw new EpistolaUnavailable('Connection refused');
		}
		$this->catalogListings++;
		return $this->catalogs;
	}

	public function listEnvironments(): array {
		return [];
	}

	public function listTemplates(CatalogRef $catalog, ?string $environment): array {
		return $this->templates[$catalog->toString()] ?? [];
	}

	public function dataContract(CatalogRef $catalog, string $release, string $templateKey): array {
		$this->dataContractsRead[] = ['catalog' => $catalog, 'release' => $release, 'templateKey' => $templateKey];
		return $this->dataContract;
	}

	public function generate(GenerationRequest $request): Submission {
		$this->generated[] = $request;
		$interactive = $request->interaction !== null;
		return new Submission('0193a1b2-0000-7000-8000-000000000001', $interactive ? JobState::AwaitingInput : JobState::Pending, $interactive ? 'https://epistola.example/form/abc' : null);
	}

	public function jobStatus(string $requestId): JobStatus {
		return $this->jobStatuses[$requestId] ?? throw new EpistolaException(404, null, 'Not Found', null);
	}

	public function jobItems(string $requestId): array {
		return $this->jobItems[$requestId] ?? throw new EpistolaException(404, null, 'Not Found', null);
	}

	public function collect(?int $acknowledgeUpTo, int $limit): CollectedBatch {
		if ($this->unavailable) {
			throw new EpistolaUnavailable('Connection refused');
		}
		$this->acknowledgements[] = $acknowledgeUpTo;
		if ($acknowledgeUpTo !== null) {
			$this->cursor = max($this->cursor, $acknowledgeUpTo);
		}
		$waiting = array_values(array_filter($this->feed, fn (CollectedResult $r): bool => $r->sequence > $this->cursor));
		return new CollectedBatch(array_slice($waiting, 0, $limit), count($waiting) > $limit);
	}

	public function download(string $documentId) {
		$this->downloaded[] = $documentId;
		$stream = fopen('php://memory', 'r+');
		fwrite($stream, $this->documents[$documentId] ?? '%PDF-1.7 fake');
		rewind($stream);
		return $stream;
	}

	public function delete(string $documentId): void {
		$this->deleted[] = $documentId;
	}

	public function formEmbedOrigins(): ?array {
		$this->pings++;
		if ($this->unavailable) {
			throw new EpistolaUnavailable('Connection refused');
		}
		return $this->formEmbedOrigins;
	}
}
