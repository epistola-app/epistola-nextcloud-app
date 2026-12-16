<?php

declare(strict_types=1);

namespace OCA\Epistola\Command;

use OCA\Epistola\Epistola\Model\CatalogRef;
use OCA\Epistola\Generation\DocumentStarter;
use OCA\Epistola\Generation\GenerationMode;
use OCA\Epistola\Generation\StartDocument;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IUserManager;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Starts a document on a user's behalf without asking anyone: the path that mail
 * merge and automation will take, and a way to try a connection end to end.
 */
final class Generate extends Command {
	public function __construct(
		private readonly DocumentStarter $starter,
		private readonly IUserManager $users,
		private readonly IRootFolder $rootFolder,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('epistola:generate')
			->setDescription('Generate a document for a user, into a folder of theirs')
			->addArgument('user', InputArgument::REQUIRED, 'The user the document is for')
			->addArgument('template', InputArgument::REQUIRED, 'registry/namespace/catalogKey/templateKey')
			->addArgument('folder', InputArgument::REQUIRED, 'A folder in the user\'s files, such as /Letters')
			->addOption('connection', null, InputOption::VALUE_REQUIRED, 'The connection to use', 'default')
			->addOption('data', null, InputOption::VALUE_REQUIRED, 'JSON with fields of your own, which win over the prefill', '{}')
			->addOption('recipient', null, InputOption::VALUE_REQUIRED, 'A contact id, as the contact search returns it');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$user = $this->users->get((string)$input->getArgument('user'));
		if ($user === null) {
			$output->writeln('<error>No such user.</error>');
			return self::FAILURE;
		}
		$parts = explode('/', (string)$input->getArgument('template'));
		if (count($parts) !== 4) {
			$output->writeln('<error>Give the template as registry/namespace/catalogKey/templateKey.</error>');
			return self::FAILURE;
		}
		$folder = $this->rootFolder->getUserFolder($user->getUID())->get((string)$input->getArgument('folder'));
		if (!$folder instanceof Folder) {
			$output->writeln('<error>That is not a folder.</error>');
			return self::FAILURE;
		}
		$data = json_decode((string)$input->getOption('data'), true, flags: JSON_THROW_ON_ERROR);
		if (!is_array($data)) {
			$output->writeln('<error>--data must be a JSON object.</error>');
			return self::FAILURE;
		}

		$started = $this->starter->start($user, new StartDocument(
			(string)$input->getOption('connection'),
			new CatalogRef($parts[0], $parts[1], $parts[2]),
			$parts[3],
			$folder->getId(),
			$input->getOption('recipient'),
			GenerationMode::Unattended,
			$data,
		));
		$output->writeln('Submitted ' . $started->requestId . '. The collector will deliver it.');
		return self::SUCCESS;
	}
}
