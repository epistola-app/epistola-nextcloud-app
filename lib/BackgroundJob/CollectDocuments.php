<?php

declare(strict_types=1);

namespace OCA\Epistola\BackgroundJob;

use OCA\Epistola\Collector\ResultCollector;
use OCA\Epistola\Connection\ConnectionRepository;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;

/**
 * Delivers the documents nobody is waiting for: whoever stays on the return page
 * gets theirs through that page (ADR 0012). Each run delivers what is there, and
 * stops.
 */
final class CollectDocuments extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private readonly ConnectionRepository $connections,
		private readonly ResultCollector $collector,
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
			$this->collector->run($connections, 0);
		}
	}
}
