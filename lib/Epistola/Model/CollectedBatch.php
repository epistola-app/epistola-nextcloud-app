<?php

declare(strict_types=1);

namespace OCA\Epistola\Epistola\Model;

final readonly class CollectedBatch {
	/** @param list<CollectedResult> $results in sequence order */
	public function __construct(
		public array $results,
		/** More results are waiting: poll again at once. */
		public bool $hasMore,
		/** What part of the results the asking node gets now. */
		public ?Partitions $partitions = null,
	) {
	}
}
