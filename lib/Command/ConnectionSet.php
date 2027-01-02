<?php

declare(strict_types=1);

namespace OCA\Epistola\Command;

use OCA\Epistola\Connection\Connection;
use OCA\Epistola\Connection\ConnectionRepository;
use OCA\Epistola\Connection\InvalidConnection;
use OCA\Epistola\Connection\OrganisationDetails;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/** Configures a connection from the command line, for provisioning without the web interface. */
final class ConnectionSet extends Command {
	public function __construct(
		private readonly ConnectionRepository $connections,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('epistola:connection:set')
			->setDescription('Create or change an Epistola connection')
			->addArgument('id', InputArgument::OPTIONAL, 'Connection id', 'default')
			->addOption('label', null, InputOption::VALUE_REQUIRED, 'Name shown to users')
			->addOption('url', null, InputOption::VALUE_REQUIRED, 'Epistola API base URL, such as https://epistola.example/api')
			->addOption('tenant', null, InputOption::VALUE_REQUIRED, 'Tenant key')
			->addOption('api-key', null, InputOption::VALUE_REQUIRED, 'API key of the Epistola application; read from EPISTOLA_API_KEY when not given')
			->addOption('environment', null, InputOption::VALUE_REQUIRED, 'Environment key; empty for none')
			->addOption('organisation', null, InputOption::VALUE_REQUIRED, 'Organisation name for prefill')
			->addOption('keep-documents', null, InputOption::VALUE_NONE, 'Leave delivered documents in Epistola')
			->addOption('form', null, InputOption::VALUE_REQUIRED, 'Where people complete a document: "nextcloud", where Epistola allows it, or "epistola"');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$id = (string)$input->getArgument('id');
		$current = $this->connections->find($id);
		$option = static fn (string $name, ?string $fallback): ?string => $input->getOption($name) ?? $fallback;
		$environment = $option('environment', $current?->environment);
		$apiKey = $input->getOption('api-key') ?? (getenv('EPISTOLA_API_KEY') ?: '');

		$organisation = $current?->organisation ?? new OrganisationDetails();
		if ($input->getOption('organisation') !== null) {
			$organisation = OrganisationDetails::fromArray(['name' => $input->getOption('organisation')] + $organisation->toArray());
		}

		$form = $input->getOption('form');
		if (!in_array($form, [null, 'nextcloud', 'epistola'], true)) {
			$output->writeln('<error>--form is "nextcloud" or "epistola".</error>');
			return self::INVALID;
		}

		try {
			$this->connections->save(new Connection(
				$id,
				(string)$option('label', $current?->label ?? 'Epistola'),
				(string)$option('url', $current?->baseUrl ?? ''),
				(string)$option('tenant', $current?->tenant ?? ''),
				(string)$apiKey,
				$environment === '' ? null : $environment,
				$organisation,
				$input->getOption('keep-documents') ? false : ($current?->deleteAfterDownload ?? true),
				$form !== null ? $form === 'nextcloud' : ($current?->formInNextcloud ?? true),
			));
		} catch (InvalidConnection $e) {
			$output->writeln('<error>' . $e->getMessage() . '</error>');
			return self::FAILURE;
		}
		$output->writeln("Saved connection $id.");
		return self::SUCCESS;
	}
}
