<?php

declare(strict_types=1);

namespace OCA\Epistola\Destination;

/**
 * Where a finished document goes: whose folder, through which connection, and
 * for a batch, which row it came from. It travels sealed in the job's
 * correlationId (ADR 0004), so Nextcloud stores no jobs.
 */
final readonly class Destination {
	public function __construct(
		public string $connectionId,
		public string $userId,
		public int $folderId,
		public ?int $row = null,
	) {
	}
}
