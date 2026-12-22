<?php

declare(strict_types=1);

namespace OCA\Epistola\Collector;

use OCP\IConfig;
use OCP\ITempManager;

/**
 * Keeps two collector runs on one host off the same connection.
 *
 * Runs on different hosts need no lock: they send different node ids, and
 * Epistola divides the feed's partitions between them. Two runs on one host send
 * the same node id and would read the same results. An operating-system lock is
 * released when the process dies, so a crashed run never blocks the next.
 */
class CollectorLock {
	/** @var array<string, resource> */
	private array $held = [];

	public function __construct(
		private readonly ITempManager $temp,
		private readonly IConfig $config,
	) {
	}

	public function acquire(string $connectionId): bool {
		if (isset($this->held[$connectionId])) {
			return true;
		}
		// Named after the instance: several Nextclouds on one host share a temporary folder.
		$instance = $this->config->getSystemValueString('instanceid', 'nextcloud');
		$path = rtrim($this->temp->getTempBaseDir(), '/') . '/epistola-collector-' . $instance . '-' . $connectionId . '.lock';
		$handle = @fopen($path, 'c');
		if ($handle === false) {
			throw new \RuntimeException('Cannot open the collector lock file');
		}
		if (!flock($handle, LOCK_EX | LOCK_NB)) {
			fclose($handle);
			return false;
		}
		$this->held[$connectionId] = $handle;
		return true;
	}

	public function release(string $connectionId): void {
		$handle = $this->held[$connectionId] ?? null;
		unset($this->held[$connectionId]);
		if ($handle !== null) {
			flock($handle, LOCK_UN);
			fclose($handle);
		}
	}
}
