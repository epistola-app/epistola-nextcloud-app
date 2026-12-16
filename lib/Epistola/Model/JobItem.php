<?php

declare(strict_types=1);

namespace OCA\Epistola\Epistola\Model;

final readonly class JobItem {
	public function __construct(
		public JobState $state,
		public ?string $correlationId,
		public ?string $documentId,
		public ?string $filename,
	) {
	}
}
