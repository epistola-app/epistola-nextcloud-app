<?php

declare(strict_types=1);

namespace OCA\Epistola\Command;

use OCA\Epistola\Collector\CollectorStatus;
use OCA\Epistola\Connection\ConnectionRepository;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class ConnectionList extends Command {
	public function __construct(
		private readonly ConnectionRepository $connections,
		private readonly CollectorStatus $status,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('epistola:connection:list')
			->setDescription('List Epistola connections and how their collection is doing');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$table = new Table($output);
		$table->setHeaders(['id', 'label', 'url', 'tenant', 'environment', 'form', 'key', 'last collected', 'last error']);
		foreach ($this->connections->all() as $c) {
			$status = $this->status->get($c->id);
			$table->addRow([
				$c->id, $c->label, $c->baseUrl, $c->tenant, $c->environment ?? '-',
				$c->formInNextcloud ? 'nextcloud' : 'epistola',
				$c->apiKey() !== '' ? 'set' : 'missing',
				$status['lastContactAt'] !== null ? date('c', $status['lastContactAt']) : 'never',
				$status['lastError'] ?? '-',
			]);
		}
		$table->render();
		return self::SUCCESS;
	}
}
