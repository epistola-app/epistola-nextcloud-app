<?php

declare(strict_types=1);

namespace OCA\Epistola\Epistola\Model;

/** One line of the collect feed: a finished generation request. */
final readonly class CollectedResult {
	public function __construct(
		public int $sequence,
		public string $requestId,
		public ?string $batchId,
		public JobState $state,
		public ?string $documentId,
		public ?string $correlationId,
		public CatalogRef $catalog,
		public string $templateKey,
		public ?string $filename,
		public ?string $error,
		public ?string $cancelReason,
	) {
	}
}
