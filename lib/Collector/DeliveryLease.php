<?php

declare(strict_types=1);

namespace OCA\Epistola\Collector;

use OCA\Epistola\Epistola\Model\Partitions;
use OCA\Epistola\Support\BusyDatabase;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Lets one process at a time collect for a node, and spaces the turns of waiting
 * pages (ADR 0012). Each server of a Nextcloud is a node (ADR 0013), and all of
 * them see each other here.
 *
 * A row per connection and node says until when it is held. Taking it is one
 * conditional UPDATE, which the database lets only one process win. The holder
 * renews it as it works; if it dies, the lease runs out by itself. Beside it the
 * row says when Epistola was last asked, which partitions it answered, and the
 * [Backlog].
 */
class DeliveryLease {
	/** Longer than handling one result can take: a download, a write and a deletion. */
	public const HOLD_SECONDS = 120;
	private const TABLE = 'epistola_leases';
	private const FORGET_SECONDS = 24 * 60 * 60;

	/** @var array<string, string> connection and node => the token this process holds it with */
	private array $held = [];

	public function __construct(
		private readonly IDBConnection $db,
		private readonly ITimeFactory $time,
		private readonly BusyDatabase $database,
	) {
	}

	/** @param bool $paced whether to respect the pause the last holder asked for */
	public function acquire(string $connectionId, string $nodeId, bool $paced): bool {
		if (!$this->looksFree($connectionId, $nodeId, $paced)) {
			return false;
		}
		$token = bin2hex(random_bytes(16));
		$now = $this->time->getTime();
		$qb = $this->db->getQueryBuilder();
		$free = $qb->expr()->lte('held_until', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT));
		$qb->update(self::TABLE)
			->set('holder', $qb->createNamedParameter($token))
			->set('held_until', $qb->createNamedParameter($now + self::HOLD_SECONDS, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('connection_id', $qb->createNamedParameter($connectionId)))
			->andWhere($qb->expr()->eq('node_id', $qb->createNamedParameter($nodeId)))
			->andWhere($paced ? $free : $qb->expr()->orX($free, $qb->expr()->isNull('holder')));
		if ($qb->executeStatement() !== 1) {
			return false;
		}
		$this->held["$connectionId $nodeId"] = $token;
		return true;
	}

	/** Holds the lease for longer. False when it ran out and someone else took it. */
	public function renew(string $connectionId, string $nodeId): bool {
		return $this->update($connectionId, $nodeId, $this->held["$connectionId $nodeId"] ?? null, self::HOLD_SECONDS, release: false);
	}

	/** Gives the lease back; waiting pages leave the connection alone for the given time. */
	public function release(string $connectionId, string $nodeId, int $pauseSeconds): void {
		$token = $this->held["$connectionId $nodeId"] ?? null;
		unset($this->held["$connectionId $nodeId"]);
		$this->update($connectionId, $nodeId, $token, $pauseSeconds, release: true);
	}

	/** @return array<string, Node> by id: the servers that collected for this connection */
	public function nodes(string $connectionId): array {
		$qb = $this->db->getQueryBuilder();
		$result = $qb->select('node_id', 'holder', 'held_until', 'seen_at')
			->from(self::TABLE)
			->where($qb->expr()->eq('connection_id', $qb->createNamedParameter($connectionId)))
			->executeQuery();
		$nodes = [];
		while (($row = $result->fetchAssociative()) !== false) {
			$id = (string)$row['node_id'];
			$nodes[$id] = new Node($id, (int)$row['seen_at'], $row['holder'] !== null && (int)$row['held_until'] > $this->time->getTime());
		}
		$result->closeCursor();
		return $nodes;
	}

	/** Epistola was asked for this node's results, and said which part it gets. */
	public function seen(string $connectionId, string $nodeId, ?Partitions $partitions): void {
		$this->set($connectionId, $nodeId, [
			'seen_at' => $this->time->getTime(),
			'partitions' => $partitions === null ? null : json_encode($partitions, JSON_THROW_ON_ERROR),
		]);
	}

	/** The part of the results this node got when it last asked. */
	public function partitions(string $connectionId, string $nodeId): ?Partitions {
		return Partitions::parse($this->read($connectionId, $nodeId, 'partitions'));
	}

	/**
	 * The results that failed, and those behind the first of them that were handled
	 * already. Epistola's cursor cannot pass a result that failed, so everything
	 * from there on comes again; this says what not to do twice. Sequence numbers
	 * only, and gone as soon as the cursor has moved on.
	 */
	public function backlog(string $connectionId, string $nodeId): Backlog {
		return Backlog::fromArray($this->read($connectionId, $nodeId, 'backlog'));
	}

	public function keepBacklog(string $connectionId, string $nodeId, Backlog $backlog): void {
		$this->set($connectionId, $nodeId, ['backlog' => $backlog->isEmpty() ? null : json_encode($backlog->toArray(), JSON_THROW_ON_ERROR)]);
	}

	private function read(string $connectionId, string $nodeId, string $column): mixed {
		$qb = $this->db->getQueryBuilder();
		$result = $qb->select($column)
			->from(self::TABLE)
			->where($qb->expr()->eq('connection_id', $qb->createNamedParameter($connectionId)))
			->andWhere($qb->expr()->eq('node_id', $qb->createNamedParameter($nodeId)))
			->executeQuery();
		$value = $result->fetchOne();
		$result->closeCursor();
		return is_string($value) ? json_decode($value, true) : null;
	}

	/** @param array<string, int|string|null> $values */
	private function set(string $connectionId, string $nodeId, array $values): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update(self::TABLE)
			->where($qb->expr()->eq('connection_id', $qb->createNamedParameter($connectionId)))
			->andWhere($qb->expr()->eq('node_id', $qb->createNamedParameter($nodeId)));
		foreach ($values as $column => $value) {
			$qb->set($column, $qb->createNamedParameter($value, match (true) {
				$value === null => IQueryBuilder::PARAM_NULL,
				is_int($value) => IQueryBuilder::PARAM_INT,
				default => IQueryBuilder::PARAM_STR,
			}));
		}
		$this->database->retry(static fn (): int => $qb->executeStatement());
	}

	/** Servers come and go, and a container often has a new name each time. */
	private function forgetOldNodes(): void {
		$old = $this->time->getTime() - self::FORGET_SECONDS;
		$qb = $this->db->getQueryBuilder();
		$qb->delete(self::TABLE)
			->where($qb->expr()->lt('seen_at', $qb->createNamedParameter($old, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->lt('held_until', $qb->createNamedParameter($old, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}

	/** A read first: most of the pages that ask find it taken, and need not write. */
	private function looksFree(string $connectionId, string $nodeId, bool $paced): bool {
		$qb = $this->db->getQueryBuilder();
		$result = $qb->select('holder', 'held_until')
			->from(self::TABLE)
			->where($qb->expr()->eq('connection_id', $qb->createNamedParameter($connectionId)))
			->andWhere($qb->expr()->eq('node_id', $qb->createNamedParameter($nodeId)))
			->executeQuery();
		$row = $result->fetchAssociative();
		$result->closeCursor();
		if ($row === false) {
			$this->create($connectionId, $nodeId);
			return true;
		}
		return (int)$row['held_until'] <= $this->time->getTime() || (!$paced && $row['holder'] === null);
	}

	private function create(string $connectionId, string $nodeId): void {
		$this->forgetOldNodes();
		$qb = $this->db->getQueryBuilder();
		try {
			$qb->insert(self::TABLE)
				->values(['connection_id' => $qb->createNamedParameter($connectionId), 'node_id' => $qb->createNamedParameter($nodeId), 'held_until' => $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)])
				->executeStatement();
		} catch (Exception $e) {
			if ($e->getReason() !== Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw $e;
			}
			// Another process made the row at the same moment.
		}
	}

	private function update(string $connectionId, string $nodeId, ?string $token, int $seconds, bool $release): bool {
		if ($token === null) {
			return false;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->update(self::TABLE)
			->set('held_until', $qb->createNamedParameter($this->time->getTime() + $seconds, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('connection_id', $qb->createNamedParameter($connectionId)))
			->andWhere($qb->expr()->eq('node_id', $qb->createNamedParameter($nodeId)))
			->andWhere($qb->expr()->eq('holder', $qb->createNamedParameter($token)));
		if ($release) {
			$qb->set('holder', $qb->createNamedParameter(null, IQueryBuilder::PARAM_NULL));
		}
		return $this->database->retry(static fn (): int => $qb->executeStatement()) === 1;
	}
}
