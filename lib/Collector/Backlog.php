<?php

declare(strict_types=1);

namespace OCA\Epistola\Collector;

/**
 * What the collector has to know about results Epistola will send again, because
 * one before them failed: which failed, how often and when to try again, and which
 * behind it are handled. Not a list of jobs (ADR 0012): it is empty unless
 * something fails.
 */
final class Backlog {
	/** Seconds before the next attempt: someone may be waiting, so never long. */
	private const FIRST_WAIT = 30;
	private const WAIT = 60;

	/**
	 * @param array<int, array{attempts: int, since: int, retryAt: int}> $failing by sequence
	 * @param array<int, bool> $handled by sequence: whether Epistola's copy may go
	 */
	private function __construct(
		private array $failing = [],
		private array $handled = [],
	) {
	}

	public static function fromArray(mixed $stored): self {
		$failing = $handled = [];
		if (is_array($stored)) {
			foreach (is_array($stored['failing'] ?? null) ? $stored['failing'] : [] as $sequence => $f) {
				if (is_array($f)) {
					$failing[(int)$sequence] = ['attempts' => (int)($f['attempts'] ?? 1), 'since' => (int)($f['since'] ?? 0), 'retryAt' => (int)($f['retryAt'] ?? 0)];
				}
			}
			foreach (is_array($stored['handled'] ?? null) ? $stored['handled'] : [] as $sequence => $deletable) {
				$handled[(int)$sequence] = (bool)$deletable;
			}
		}
		return new self($failing, $handled);
	}

	/** @return array{failing: array<int, array{attempts: int, since: int, retryAt: int}>, handled: array<int, bool>} */
	public function toArray(): array {
		return ['failing' => $this->failing, 'handled' => $this->handled];
	}

	public function isEmpty(): bool {
		return $this->failing === [] && $this->handled === [];
	}

	public function size(): int {
		return count($this->failing) + count($this->handled);
	}

	/** Whether it failed so recently that it is left alone for now. */
	public function isResting(int $sequence, int $now): bool {
		return ($this->failing[$sequence]['retryAt'] ?? 0) > $now;
	}

	/** Counts a failed attempt, and says whether that was enough of them. */
	public function failed(int $sequence, int $now, int $maxAttempts, int $giveUpSeconds): bool {
		$attempts = ($this->failing[$sequence]['attempts'] ?? 0) + 1;
		$since = $this->failing[$sequence]['since'] ?? $now;
		$wait = $attempts === 1 ? self::FIRST_WAIT : self::WAIT;
		$this->failing[$sequence] = ['attempts' => $attempts, 'since' => $since, 'retryAt' => $now + $wait];
		return $attempts >= $maxAttempts && $now - $since >= $giveUpSeconds;
	}

	public function attempts(int $sequence): int {
		return $this->failing[$sequence]['attempts'] ?? 0;
	}

	/** Handled, while one before it is not. */
	public function handledAhead(int $sequence, bool $deletable): void {
		unset($this->failing[$sequence]);
		$this->handled[$sequence] = $deletable;
	}

	/** Whether it was handled ahead; null when it was not, else whether its copy may go. */
	public function wasHandled(int $sequence): ?bool {
		return $this->handled[$sequence] ?? null;
	}

	/**
	 * Forgets what did not come again though everything unacknowledged did: another
	 * node has it now, with the partition it is in.
	 *
	 * @param list<int> $sequences
	 */
	public function keepOnly(array $sequences): void {
		$came = array_flip($sequences);
		$this->failing = array_intersect_key($this->failing, $came);
		$this->handled = array_intersect_key($this->handled, $came);
	}

	/** The cursor may pass it, so it will not come again. */
	public function forget(int $sequence): void {
		unset($this->failing[$sequence], $this->handled[$sequence]);
	}
}
