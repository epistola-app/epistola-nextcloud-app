<?php

declare(strict_types=1);

namespace OCA\Epistola\Generation;

use OCA\Epistola\Collector\ResultCollector;
use OCA\Epistola\Connection\Connection;
use OCA\Epistola\Connection\ConnectionRepository;
use OCA\Epistola\Destination\DestinationSealer;
use OCA\Epistola\Epistola\EpistolaApiFactory;
use OCA\Epistola\Epistola\EpistolaException;
use OCA\Epistola\Epistola\Model\JobState;
use OCA\Epistola\Notification\NotificationSender;
use OCA\Epistola\Storage\DocumentWriter;
use OCA\Epistola\Storage\FilenameBuilder;
use OCA\Epistola\Support\Failure;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\IUser;
use Psr\Log\LoggerInterface;

/**
 * What became of a job, for the person who started it (ADR 0007, 0012).
 *
 * A waiting page [check]s: Nextcloud looks at what it has itself, the file in the
 * folder and the notification about the job, and while there is neither, the page
 * may take a turn at delivering for everyone. Epistola is not asked about the job.
 *
 * It [ask]s Epistola only when it has to: without a proof that the job is its
 * user's, or to learn about a form that was left.
 */
class JobTracker {
	public function __construct(
		private readonly ConnectionRepository $connections,
		private readonly EpistolaApiFactory $apiFactory,
		private readonly DestinationSealer $sealer,
		private readonly DocumentWriter $writer,
		private readonly JobProofs $proofs,
		private readonly NotificationSender $notifications,
		private readonly ResultCollector $collector,
		private readonly LoggerInterface $logger,
	) {
	}

	/** @throws ProofRefused */
	public function check(IUser $user, #[\SensitiveParameter] string $sealedProof): JobView {
		$proof = $this->proofs->read($user, $sealedProof);
		$connection = $proof !== null ? $this->usable($proof->connectionId) : null;
		if ($proof === null || $connection === null) {
			throw new ProofRefused();
		}

		$settled = $this->settled($user, $proof);
		if ($settled !== null) {
			return $settled;
		}
		try {
			$this->collector->turn($connection);
		} catch (\Throwable $e) {
			// Delivering is for everyone; this person's question still has an answer.
			$this->logger->warning('A waiting page could not deliver', ['connection' => $connection->id, 'error' => Failure::describe($e)]);
		}
		return $this->settled($user, $proof)
			?? new JobView(JobState::Pending, $this->writer->displayPath($user, $this->writer->targetFolder($user, $proof->folderId)));
	}

	/**
	 * A request id arrives in a URL anyone can make, so a job is shown only when the
	 * destination sealed into it names the user asking and the connection it came
	 * through. Nextcloud keeps no record of jobs: Epistola's item carries the seal.
	 */
	public function ask(IUser $user, string $connectionId, string $requestId): JobView {
		if (preg_match('/^[0-9a-f-]{36}$/', $requestId) !== 1) {
			throw new JobNotFound();
		}
		$connection = $this->usable($connectionId) ?? throw new JobNotFound();
		$api = $this->apiFactory->forConnection($connection);
		try {
			$item = $api->jobItems($requestId)[0] ?? null;
		} catch (EpistolaException $e) {
			if ($e->status === 404) {
				throw new JobNotFound();
			}
			throw $e;
		}
		$destination = $this->sealer->unseal($item?->correlationId);
		if ($item === null || $destination === null || $destination->userId !== $user->getUID() || $destination->connectionId !== $connection->id) {
			throw new JobNotFound();
		}

		// Only the status has the link to the form, and why a job was cancelled.
		$status = in_array($item->state, [JobState::AwaitingInput, JobState::Cancelled], true) ? $api->jobStatus($requestId) : null;
		$proof = new JobProof($connection->id, $requestId, $destination->folderId, $item->filename !== null ? FilenameBuilder::forResult($item->filename, $requestId, '') : null);
		$folder = $this->writer->targetFolder($user, $destination->folderId);
		$file = $item->state === JobState::Completed ? $this->findFile($folder, $requestId) : null;
		return new JobView(
			$item->state,
			$this->writer->displayPath($user, $folder),
			$item->state === JobState::AwaitingInput ? $status?->formUrl : null,
			$file !== null,
			$file?->getId(),
			$file?->getName(),
			problem: $status?->cancelReason === 'expired' ? JobView::PROBLEM_EXPIRED : null,
			proof: $this->proofs->issue($user, $proof),
		);
	}

	private function usable(string $connectionId): ?Connection {
		$connection = $this->connections->find($connectionId);
		return $connection !== null && $connection->isComplete() ? $connection : null;
	}

	/** How the job ended, as far as Nextcloud itself can tell, or null. */
	private function settled(IUser $user, JobProof $proof): ?JobView {
		$folder = $this->writer->targetFolder($user, $proof->folderId);
		$path = $this->writer->displayPath($user, $folder);
		$file = $proof->fileName !== null ? $this->writer->find($folder, $proof->fileName) : null;
		if ($file !== null) {
			return new JobView(JobState::Completed, $path, delivered: true, fileId: $file->getId(), fileName: $file->getName());
		}
		switch ($this->notifications->outcomeOf($user, $proof->requestId)) {
			case NotificationSender::DOCUMENT_READY:
				// Delivered, but moved or renamed since, or named otherwise.
				$file = $this->findFile($folder, $proof->requestId);
				return new JobView(JobState::Completed, $path, delivered: true, fileId: $file?->getId(), fileName: $file?->getName());
			case NotificationSender::DOCUMENT_FAILED:
				return new JobView(JobState::Failed, $path);
			case NotificationSender::DOCUMENT_DID_NOT_FIT:
				return new JobView(JobState::Failed, $path, problem: JobView::PROBLEM_NO_ROOM);
			case NotificationSender::FORM_EXPIRED:
				return new JobView(JobState::Cancelled, $path, problem: JobView::PROBLEM_EXPIRED);
			default:
				return null;
		}
	}

	/** The collector names the file after the request (FilenameBuilder::forResult). */
	private function findFile(Folder $folder, string $requestId): ?File {
		$suffix = FilenameBuilder::ending($requestId);
		foreach ($folder->getDirectoryListing() as $node) {
			if ($node instanceof File && str_ends_with($node->getName(), $suffix)) {
				return $node;
			}
		}
		return null;
	}
}
