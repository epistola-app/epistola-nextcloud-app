<?php

declare(strict_types=1);

namespace OCA\Epistola\Command;

use OCA\Epistola\Collector\ResultCollector;
use OCA\Epistola\Connection\ConnectionRepository;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * The collector (ADR 0003), beside the background job that needs no setup: for
 * delivery within seconds at any time. Run by cron every few minutes, as the web
 * server's user, with a runtime just short of the interval:
 *
 *     /5 * * * *  php occ epistola:collect --max-runtime=280
 */
final class Collect extends Command {
	public function __construct(
		private readonly ConnectionRepository $connections,
		private readonly ResultCollector $collector,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('epistola:collect')
			->setDescription('Deliver documents Epistola has generated into the files of the users who asked for them')
			->addOption('max-runtime', null, InputOption::VALUE_REQUIRED, 'Seconds to keep listening for results; 0 delivers what is waiting and stops', '0')
			->addOption('connection', null, InputOption::VALUE_REQUIRED, 'Only this connection');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$only = $input->getOption('connection');
		$connections = array_values(array_filter(
			$this->connections->usable(),
			static fn ($c): bool => $only === null || $c->id === $only,
		));
		if ($connections === []) {
			$output->writeln($only === null ? 'No Epistola connection is configured.' : "No usable connection named $only.");
			return $only === null ? self::SUCCESS : self::FAILURE;
		}

		$report = $this->collector->run($connections, max(0, (int)$input->getOption('max-runtime')));

		foreach ($connections as $connection) {
			$id = $connection->id;
			if (isset($report->skipped[$id])) {
				$output->writeln("$id: skipped. " . $report->skipped[$id]);
				continue;
			}
			$counts = $report->outcomes[$id] ?? [];
			$summary = $counts === [] ? 'nothing to deliver' : implode(', ', array_map(static fn (string $k, int $v): string => "$v $k", array_keys($counts), $counts));
			$output->writeln("$id: $summary" . (isset($report->errors[$id]) ? '. ' . $report->errors[$id] : ''));
		}
		return $report->errors === [] ? self::SUCCESS : self::FAILURE;
	}
}
