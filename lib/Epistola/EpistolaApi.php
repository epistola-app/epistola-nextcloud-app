<?php

declare(strict_types=1);

namespace OCA\Epistola\Epistola;

use OCA\Epistola\Epistola\Model\Catalog;
use OCA\Epistola\Epistola\Model\CatalogRef;
use OCA\Epistola\Epistola\Model\CollectedBatch;
use OCA\Epistola\Epistola\Model\Environment;
use OCA\Epistola\Epistola\Model\GenerationRequest;
use OCA\Epistola\Epistola\Model\JobItem;
use OCA\Epistola\Epistola\Model\JobStatus;
use OCA\Epistola\Epistola\Model\Submission;
use OCA\Epistola\Epistola\Model\Template;

/**
 * The operations of the Epistola API this app uses, for one connection (ADR 0014).
 *
 * Every method throws [EpistolaException] when Epistola answers with a problem,
 * and [EpistolaUnavailable] when it cannot be reached at all.
 */
interface EpistolaApi {
	/** @return list<Catalog> */
	public function listCatalogs(): array;

	/** @return list<Environment> */
	public function listEnvironments(): array;

	/**
	 * The catalog's templates, with their releases newest first. With an
	 * environment, only the releases it serves, its deployed draft included.
	 *
	 * @return list<Template>
	 */
	public function listTemplates(CatalogRef $catalog, ?string $environment): array;

	/**
	 * The template's data contract in one release, as one self-contained JSON
	 * Schema. `[]` for a template without a contract, which accepts any data.
	 *
	 * @return array<string, mixed>
	 */
	public function dataContract(CatalogRef $catalog, string $release, string $templateKey): array;

	public function generate(GenerationRequest $request): Submission;

	public function jobStatus(string $requestId): JobStatus;

	/** @return list<JobItem> The first page of a job's items, which is every item of a single job. */
	public function jobItems(string $requestId): array;

	/**
	 * One round of the collect feed. Results up to and including
	 * [acknowledgeUpTo] are acknowledged first; null acknowledges nothing.
	 */
	public function collect(?int $acknowledgeUpTo, int $limit): CollectedBatch;

	/** @return resource The PDF, as a stream the caller closes. */
	public function download(string $documentId);

	public function delete(string $documentId): void;

	/**
	 * The origins whose pages may show this application's forms in a frame
	 * (contract ADR 0011). Empty: none yet. Null: Epistola does not say, because it
	 * is too old to allow any.
	 *
	 * @return list<string>|null
	 */
	public function formEmbedOrigins(): ?array;
}
