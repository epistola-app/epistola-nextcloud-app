<?php

declare(strict_types=1);

namespace OCA\Epistola\BackgroundJob;

use OCA\Epistola\Collector\CollectorStatus;
use OCA\Epistola\Collector\ResultCollector;
use OCA\Epistola\Connection\Connection;
use OCA\Epistola\Connection\ConnectionRepository;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use OCP\IAppConfig;

/**
 * Delivers finished documents from Nextcloud's own background jobs, so the app
 * works without a crontab line of its own (ADR 0003).
 *
 * Every run delivers what is waiting. While people are creating documents it
 * goes on listening, so theirs arrive within seconds instead of at the next run.
 * Where `occ epistola:collect` runs beside it, the collector's lock makes the
 * later of the two stand aside.
 */
final class CollectDocuments extends TimedJob {
	/** A document started this recently may still finish: its form takes time to complete. */
	public const ACTIVE_SECONDS = 15 * 60;
	/** Short of the five minutes between two runs of Nextcloud's cron, whose other jobs wait meanwhile. */
	public const LISTEN_SECONDS = 4 * 60;

	public function __construct(
		ITimeFactory $time,
		private readonly ConnectionRepository $connections,
		private readonly ResultCollector $collector,
		private readonly CollectorStatus $status,
		private readonly IAppConfig $appConfig,
	) {
		parent::__construct($time);
		// Every run of cron: an interval of five minutes would skip a run that
		// comes a second early.
		$this->setInterval(60);
		$this->setAllowParallelRuns(false);
	}

	#[\Override]
	protected function run(mixed $argument): void {
		$connections = $this->connections->usable();
		if ($connections !== []) {
			$this->collector->run($connections, $this->listenFor($connections));
		}
	}

	/** @param list<Connection> $connections */
	private function listenFor(array $connections): int {
		// The other modes run a job inside somebody's page request.
		if ($this->appConfig->getValueString('core', 'backgroundjobs_mode', 'ajax') !== 'cron') {
			return 0;
		}
		$since = $this->time->getTime() - self::ACTIVE_SECONDS;
		foreach ($connections as $connection) {
			if ($this->status->lastStartedAt($connection->id) >= $since) {
				return self::LISTEN_SECONDS;
			}
		}
		return 0;
	}
}
