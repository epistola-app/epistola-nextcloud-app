<?php

declare(strict_types=1);

namespace OCA\Epistola\Generation;

use OCA\Epistola\Connection\ConnectionRepository;
use OCA\Epistola\Destination\DestinationSealer;
use OCA\Epistola\Epistola\EpistolaApiFactory;
use OCA\Epistola\Epistola\EpistolaException;
use OCA\Epistola\Epistola\Model\JobState;
use OCA\Epistola\Storage\DocumentWriter;
use OCP\Files\File;
use OCP\IUser;

/**
 * What became of a job, for the person who started it (ADR 0007).
 *
 * A request id arrives in a URL anyone can make, so a job is shown only when the
 * destination sealed into it names the user asking and the connection it came
 * through. Nextcloud keeps no record of jobs: Epistola's item carries the seal.
 */
class JobTracker {
	public function __construct(
		private readonly ConnectionRepository $connections,
		private readonly EpistolaApiFactory $apiFactory,
		private readonly DestinationSealer $sealer,
		private readonly DocumentWriter $writer,
	) {
	}

	public function view(IUser $user, string $connectionId, string $requestId): JobView {
		if (preg_match('/^[0-9a-f-]{36}$/', $requestId) !== 1) {
			throw new JobNotFound();
		}
		$connection = $this->connections->find($connectionId);
		if ($connection === null || !$connection->isComplete()) {
			throw new JobNotFound();
		}
		$api = $this->apiFactory->forConnection($connection);

		try {
			$items = $api->jobItems($requestId);
		} catch (EpistolaException $e) {
			if ($e->status === 404) {
				throw new JobNotFound();
			}
			throw $e;
		}
		$destination = $this->sealer->unseal($items[0]->correlationId ?? null);
		if ($destination === null || $destination->userId !== $user->getUID() || $destination->connectionId !== $connection->id) {
			throw new JobNotFound();
		}

		$status = $api->jobStatus($requestId);
		$folder = $this->writer->targetFolder($user, $destination->folderId);
		$file = $status->state === JobState::Completed ? $this->deliveredFile($folder, $requestId) : null;
		return new JobView(
			$status->state,
			$status->state === JobState::AwaitingInput ? $status->formUrl : null,
			$file?->getId(),
			$file?->getName(),
			$this->writer->displayPath($user, $folder),
		);
	}

	/** The collector names the file after the request (FilenameBuilder::forResult). */
	private function deliveredFile(\OCP\Files\Folder $folder, string $requestId): ?File {
		$suffix = ' (' . substr(str_replace('-', '', $requestId), 0, 8) . ').pdf';
		foreach ($folder->getDirectoryListing() as $node) {
			if ($node instanceof File && str_ends_with($node->getName(), $suffix)) {
				return $node;
			}
		}
		return null;
	}
}
