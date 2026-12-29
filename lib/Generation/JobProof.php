<?php

declare(strict_types=1);

namespace OCA\Epistola\Generation;

/** What a waiting page may look for: one job, and where its document arrives. */
final readonly class JobProof {
	public function __construct(
		public string $connectionId,
		public string $requestId,
		public int $folderId,
		/** The name the delivered file gets, when it is known. */
		public ?string $fileName,
	) {
	}
}
