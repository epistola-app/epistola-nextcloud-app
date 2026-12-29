<?php

declare(strict_types=1);

namespace OCA\Epistola\Support;

use OCA\Epistola\Collector\Pause;
use OCP\DB\Exception;
use OCP\IDBConnection;

/**
 * Database work of Nextcloud that may meet a busy database.
 *
 * Nextcloud's tagging leaves its transaction open when a statement in it fails,
 * which SQLite does as soon as another request writes in between. Everything after
 * it in the same process then fails too, and is rolled back at the end: also the
 * release of the delivery lease, for which everyone waits.
 */
class BusyDatabase {
	/** Milliseconds before each next try, at most: random, so no two processes stay in step. */
	private const PAUSES = [20, 40, 80, 160, 320];

	private IDBConnection $db;
	protected Pause $pause;

	public function __construct(IDBConnection $db, Pause $pause) {
		$this->db = $db;
		$this->pause = $pause;
	}

	/**
	 * Runs it again when the database was only busy, so it must be safe to repeat.
	 *
	 * @template T
	 * @param \Closure(): T $do
	 * @return T
	 */
	public function retry(\Closure $do): mixed {
		$pauses = self::PAUSES;
		while (true) {
			try {
				return $this->clean($do);
			} catch (\Throwable $e) {
				$pause = array_shift($pauses);
				if ($pause === null || $this->inTransaction() || !self::wasBusy($e)) {
					throw $e;
				}
				$this->pause->for((float)random_int(intdiv($pause, 2), $pause) / 1000.0);
			}
		}
	}

	/**
	 * Leaves no transaction behind when it fails. One the caller had open is theirs.
	 *
	 * @template T
	 * @param \Closure(): T $do
	 * @return T
	 */
	public function clean(\Closure $do): mixed {
		$callers = $this->inTransaction();
		try {
			return $do();
		} catch (\Throwable $e) {
			while (!$callers && $this->inTransaction()) {
				$this->rollBack();
			}
			throw $e;
		}
	}

	protected function inTransaction(): bool {
		return $this->db->inTransaction();
	}

	protected function rollBack(): void {
		$this->db->rollBack();
	}

	private static function wasBusy(\Throwable $e): bool {
		for (; $e !== null; $e = $e->getPrevious()) {
			if ($e instanceof Exception && in_array($e->getReason(), [Exception::REASON_LOCK_WAIT_TIMEOUT, Exception::REASON_DEADLOCK], true)) {
				return true;
			}
		}
		return false;
	}
}
