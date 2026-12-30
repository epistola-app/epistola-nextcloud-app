<?php

declare(strict_types=1);

namespace OCA\Epistola\Tests\Support;

use OCA\Epistola\Collector\Backlog;
use OCA\Epistola\Collector\DeliveryLease;
use OCA\Epistola\Collector\Node;
use OCA\Epistola\Epistola\Model\Partitions;

/** Leases as the database keeps them, for one process, and a clock the test moves. */
final class InMemoryLease extends DeliveryLease {
	/** Set to have the next renewal find the lease taken over. */
	public bool $lost = false;
	/** Set when the process was killed: nothing it does reaches the database. */
	public bool $dead = false;

	/**
	 * @param \Closure(): int $now
	 * @param \ArrayObject<string, array<string, mixed>> $rows "connection node" => the row; shared by the processes of a test
	 */
	public function __construct(
		private readonly \Closure $now,
		public readonly \ArrayObject $rows = new \ArrayObject(),
		private readonly string $process = 'me',
	) {
	}

	#[\Override]
	public function acquire(string $connectionId, string $nodeId, bool $paced): bool {
		$row = $this->row($connectionId, $nodeId);
		if ($row['until'] > ($this->now)() && ($paced || $row['holder'] !== null)) {
			return false;
		}
		$this->write($connectionId, $nodeId, ['holder' => $this->process, 'until' => ($this->now)() + self::HOLD_SECONDS]);
		return true;
	}

	#[\Override]
	public function renew(string $connectionId, string $nodeId): bool {
		if ($this->lost || $this->dead || $this->row($connectionId, $nodeId)['holder'] !== $this->process) {
			return false;
		}
		$this->write($connectionId, $nodeId, ['until' => ($this->now)() + self::HOLD_SECONDS]);
		return true;
	}

	#[\Override]
	public function release(string $connectionId, string $nodeId, int $pauseSeconds): void {
		if (!$this->lost && $this->row($connectionId, $nodeId)['holder'] === $this->process) {
			$this->write($connectionId, $nodeId, ['holder' => null, 'until' => ($this->now)() + $pauseSeconds]);
		}
	}

	#[\Override]
	public function nodes(string $connectionId): array {
		$nodes = [];
		foreach ($this->rows as $key => $row) {
			[$connection, $id] = explode(' ', $key);
			if ($connection === $connectionId) {
				$nodes[$id] = new Node($id, $row['seen'], $row['holder'] !== null && $row['until'] > ($this->now)());
			}
		}
		return $nodes;
	}

	#[\Override]
	public function seen(string $connectionId, string $nodeId, ?Partitions $partitions): void {
		$this->write($connectionId, $nodeId, ['seen' => ($this->now)(), 'partitions' => $partitions]);
	}

	#[\Override]
	public function partitions(string $connectionId, string $nodeId): ?Partitions {
		return $this->row($connectionId, $nodeId)['partitions'];
	}

	#[\Override]
	public function backlog(string $connectionId, string $nodeId): Backlog {
		return Backlog::fromArray($this->row($connectionId, $nodeId)['backlog']);
	}

	#[\Override]
	public function keepBacklog(string $connectionId, string $nodeId, Backlog $backlog): void {
		$this->write($connectionId, $nodeId, ['backlog' => $backlog->toArray()]);
	}

	/** @return array<string, mixed> */
	private function row(string $connectionId, string $nodeId): array {
		return $this->rows["$connectionId $nodeId"] ?? ['holder' => null, 'until' => 0, 'seen' => 0, 'partitions' => null, 'backlog' => null];
	}

	/** @param array<string, mixed> $values */
	private function write(string $connectionId, string $nodeId, array $values): void {
		if (!$this->dead) {
			$this->rows["$connectionId $nodeId"] = $values + $this->row($connectionId, $nodeId);
		}
	}
}
