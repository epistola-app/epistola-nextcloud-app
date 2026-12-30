<?php

declare(strict_types=1);

namespace OCA\Epistola\Collector;

use OCA\Epistola\Connection\Connection;
use OCA\Epistola\Epistola\EpistolaApi;

/** One node's part of a connection's results, and how far this process is with it. */
final class Feed {
	private ?int $handledUpTo = null;
	private ?int $acknowledgedUpTo = null;
	/** @var list<string> documents Epistola need not keep once they are acknowledged */
	private array $copies = [];
	/** @var array<string, true> the servers that took part since the first call; see [Servers] */
	public array $others = [];

	public function __construct(
		public readonly Connection $connection,
		public readonly string $node,
		public readonly EpistolaApi $api,
	) {
	}

	/** Everything up to this result is dealt with. */
	public function handled(int $sequence, ?string $copy): void {
		$this->handledUpTo = $sequence;
		if ($copy !== null) {
			$this->copies[] = $copy;
		}
	}

	/** What Epistola has not been told yet; null when there is nothing to tell. */
	public function toAcknowledge(): ?int {
		return $this->handledUpTo === $this->acknowledgedUpTo ? null : $this->handledUpTo;
	}

	public function acknowledged(): void {
		$this->acknowledgedUpTo = $this->handledUpTo;
	}

	/** @return list<string> each only once */
	public function takeCopies(): array {
		$copies = $this->copies;
		$this->copies = [];
		return $copies;
	}
}
