<?php

declare(strict_types=1);

namespace OCA\Epistola\Tests\Support;

use OCA\Epistola\Collector\DeliveryLease;

/** A lease as the database keeps it, for one process and a clock the test moves. */
final class InMemoryLease extends DeliveryLease {
	/** @var array<string, array{holder: ?string, until: int}> */
	public array $rows = [];
	/** Set to have the next renewal find the lease taken over. */
	public bool $lost = false;
	public int $renewals = 0;

	/** @param \Closure(): int $now */
	public function __construct(
		private readonly \Closure $now,
	) {
	}

	#[\Override]
	public function acquire(string $connectionId, bool $paced): bool {
		$row = $this->rows[$connectionId] ?? ['holder' => null, 'until' => 0];
		if ($row['until'] > ($this->now)() && ($paced || $row['holder'] !== null)) {
			return false;
		}
		$this->rows[$connectionId] = ['holder' => 'me', 'until' => ($this->now)() + self::HOLD_SECONDS];
		return true;
	}

	#[\Override]
	public function renew(string $connectionId): bool {
		$this->renewals++;
		if ($this->lost || ($this->rows[$connectionId]['holder'] ?? null) !== 'me') {
			return false;
		}
		$this->rows[$connectionId]['until'] = ($this->now)() + self::HOLD_SECONDS;
		return true;
	}

	#[\Override]
	public function release(string $connectionId, int $pauseSeconds): void {
		if (!$this->lost) {
			$this->rows[$connectionId] = ['holder' => null, 'until' => ($this->now)() + $pauseSeconds];
		}
	}
}
