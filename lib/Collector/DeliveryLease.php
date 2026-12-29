<?php

declare(strict_types=1);

namespace OCA\Epistola\Collector;

use OCA\Epistola\Support\BusyDatabase;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Lets one process of a whole Nextcloud collect for a connection at a time, on
 * however many servers, and spaces the turns of waiting pages (ADR 0012).
 *
 * A row per connection says until when it is held. Taking it is one conditional
 * UPDATE, which the database lets only one process win. The holder renews it as
 * it works; if it dies, the lease runs out by itself.
 */
class DeliveryLease {
	/** Longer than handling one result can take: a download, a write and a deletion. */
	public const HOLD_SECONDS = 120;
	private const TABLE = 'epistola_leases';

	/** @var array<string, string> connection id => the token this process holds it with */
	private array $held = [];

	public function __construct(
		private readonly IDBConnection $db,
		private readonly ITimeFactory $time,
		private readonly BusyDatabase $database,
	) {
	}

	/** @param bool $paced whether to respect the pause the last holder asked for */
	public function acquire(string $connectionId, bool $paced): bool {
		if (!$this->looksFree($connectionId, $paced)) {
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
			->andWhere($paced ? $free : $qb->expr()->orX($free, $qb->expr()->isNull('holder')));
		if ($qb->executeStatement() !== 1) {
			return false;
		}
		$this->held[$connectionId] = $token;
		return true;
	}

	/** Holds the lease for longer. False when it ran out and someone else took it. */
	public function renew(string $connectionId): bool {
		return $this->update($connectionId, $this->held[$connectionId] ?? null, self::HOLD_SECONDS, release: false);
	}

	/** Gives the lease back; waiting pages leave the connection alone for the given time. */
	public function release(string $connectionId, int $pauseSeconds): void {
		$token = $this->held[$connectionId] ?? null;
		unset($this->held[$connectionId]);
		$this->update($connectionId, $token, $pauseSeconds, release: true);
	}

	/** A read first: most of the pages that ask find it taken, and need not write. */
	private function looksFree(string $connectionId, bool $paced): bool {
		$qb = $this->db->getQueryBuilder();
		$result = $qb->select('holder', 'held_until')
			->from(self::TABLE)
			->where($qb->expr()->eq('connection_id', $qb->createNamedParameter($connectionId)))
			->executeQuery();
		$row = $result->fetchAssociative();
		$result->closeCursor();
		if ($row === false) {
			$this->create($connectionId);
			return true;
		}
		return (int)$row['held_until'] <= $this->time->getTime() || (!$paced && $row['holder'] === null);
	}

	private function create(string $connectionId): void {
		$qb = $this->db->getQueryBuilder();
		try {
			$qb->insert(self::TABLE)
				->values(['connection_id' => $qb->createNamedParameter($connectionId), 'held_until' => $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)])
				->executeStatement();
		} catch (Exception $e) {
			if ($e->getReason() !== Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw $e;
			}
			// Another process made the row at the same moment.
		}
	}

	private function update(string $connectionId, ?string $token, int $seconds, bool $release): bool {
		if ($token === null) {
			return false;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->update(self::TABLE)
			->set('held_until', $qb->createNamedParameter($this->time->getTime() + $seconds, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('connection_id', $qb->createNamedParameter($connectionId)))
			->andWhere($qb->expr()->eq('holder', $qb->createNamedParameter($token)));
		if ($release) {
			$qb->set('holder', $qb->createNamedParameter(null, IQueryBuilder::PARAM_NULL));
		}
		return $this->database->retry(static fn (): int => $qb->executeStatement()) === 1;
	}
}
