<?php

declare(strict_types=1);

namespace OCA\Epistola\Collector;

/** A server of this Nextcloud, as a node of one connection. */
final readonly class Node {
	public function __construct(
		public string $id,
		/** When Epistola was last asked for its results; 0 for never. */
		public int $seenAt,
		/** Whether a process is collecting for it now. */
		public bool $held,
	) {
	}
}
