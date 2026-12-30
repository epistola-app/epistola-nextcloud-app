<?php

declare(strict_types=1);

namespace OCA\Epistola\Collector;

use OCA\Epistola\Connection\Connection;
use OCA\Epistola\Destination\DestinationSealer;
use OCA\Epistola\Epistola\EpistolaApi;
use OCA\Epistola\Epistola\EpistolaException;
use OCA\Epistola\Epistola\EpistolaUnavailable;
use OCA\Epistola\Epistola\Model\CollectedResult;
use OCA\Epistola\Epistola\Model\JobState;
use OCA\Epistola\Notification\NotificationSender;
use OCA\Epistola\Storage\ActingUser;
use OCA\Epistola\Storage\DocumentTagger;
use OCA\Epistola\Storage\DocumentWriter;
use OCA\Epistola\Storage\FilenameBuilder;
use OCA\Epistola\Support\BusyDatabase;
use OCA\Epistola\Support\Failure;
use OCP\Files\NotEnoughSpaceException;
use OCP\IUser;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

/**
 * Finishes one generation request from what its result carries: unseal the
 * destination, fetch the PDF, write it, tag it, tell the user.
 *
 * Logs name the request id, never the user or the folder: the destination is
 * sealed because it is personal data (ADR 0004).
 */
class ResultHandler {
	public function __construct(
		private readonly DestinationSealer $sealer,
		private readonly IUserManager $users,
		private readonly DocumentWriter $writer,
		private readonly DocumentTagger $tagger,
		private readonly NotificationSender $notifications,
		private readonly ActingUser $actingUser,
		private readonly BusyDatabase $database,
		private readonly LoggerInterface $logger,
	) {
	}

	/** @throws TransientFailure when the result should be delivered again */
	public function handle(Connection $connection, EpistolaApi $api, CollectedResult $result): Outcome {
		$destination = $this->sealer->unseal($result->correlationId);
		if ($destination === null || $destination->connectionId !== $connection->id) {
			return Outcome::NotOurs;
		}

		$user = $this->users->get($destination->userId);
		if (!$user instanceof IUser) {
			$this->logger->warning('A generated document belongs to a user who no longer exists; it is not delivered', ['requestId' => $result->requestId]);
			return Outcome::Skipped;
		}

		return match ($result->state) {
			JobState::Completed => $this->actingUser->run($user, fn (): Outcome => $this->database->clean(fn (): Outcome => $this->deliver($api, $result, $user, $destination->folderId))),
			JobState::Failed => $this->reportFailure($user, $result),
			JobState::Cancelled => $this->reportCancellation($user, $result),
			default => $this->skipUnknown($result),
		};
	}

	private function deliver(EpistolaApi $api, CollectedResult $result, IUser $user, int $folderId): Outcome {
		if ($result->documentId === null) {
			$this->logger->warning('A completed generation result names no document', ['requestId' => $result->requestId]);
			return Outcome::Skipped;
		}

		$folder = $this->writer->targetFolder($user, $folderId);
		$name = FilenameBuilder::forResult($result->filename, $result->requestId, $result->templateKey);
		$existing = $this->writer->find($folder, $name);
		if ($existing !== null && $this->tagger->isTagged($existing)) {
			return Outcome::AlreadyDelivered;
		}
		// There without its tag: a process that died left it, perhaps not whole.

		try {
			$content = $api->download($result->documentId);
		} catch (EpistolaUnavailable $e) {
			throw new TransientFailure('Could not download a generated document', 0, $e);
		} catch (EpistolaException $e) {
			if ($e->isTransient()) {
				throw new TransientFailure('Could not download a generated document', 0, $e);
			}
			$this->logger->error('Epistola refused the download of a generated document', ['requestId' => $result->requestId, 'error' => Failure::describe($e)]);
			$this->notifications->documentFailed($user, $result->templateKey, $result->requestId);
			return Outcome::Reported;
		}

		try {
			$file = $existing !== null ? $this->writer->complete($existing, $content) : $this->writer->write($folder, $name, $content);
		} catch (NotEnoughSpaceException) {
			// Retrying would block every result behind this one until someone
			// frees space. The user is told instead.
			$this->logger->warning('A generated document did not fit in the user\'s quota', ['requestId' => $result->requestId]);
			$this->notifications->documentDidNotFit($user, $result->templateKey, $result->requestId);
			return Outcome::Reported;
		} catch (\Throwable $e) {
			throw new TransientFailure('Could not write a generated document', 0, $e);
		} finally {
			if (is_resource($content)) {
				fclose($content);
			}
		}

		try {
			if ($existing === null || $this->notifications->outcomeOf($user, $result->requestId) === null) {
				$this->notifications->documentReady($user, $file, $this->writer->displayPath($user, $folder), $result->requestId);
			}
		} catch (\Throwable $e) {
			$this->logger->warning('Could not announce a delivered document', ['requestId' => $result->requestId, 'error' => Failure::describe($e)]);
		}
		// Last, because it says that all of the above was done.
		try {
			$this->tagger->tag($file, $result->catalog->catalogKey, $result->templateKey);
		} catch (\Throwable $e) {
			// The document is delivered; a missing tag is not worth a second copy.
			$this->logger->warning('Could not tag a generated document', ['requestId' => $result->requestId, 'error' => Failure::describe($e)]);
		}

		return Outcome::Delivered;
	}

	/**
	 * Deletes Epistola's copies of delivered documents, one by one. One that stays
	 * is not worth failing for: Epistola's own retention removes it in the end.
	 *
	 * @param list<string> $documentIds
	 */
	public function deleteDelivered(EpistolaApi $api, array $documentIds): void {
		foreach ($documentIds as $documentId) {
			try {
				$api->delete($documentId);
			} catch (EpistolaException $e) {
				if ($e->status !== 404) {
					$this->logger->warning('Could not delete a delivered document from Epistola', ['documentId' => $documentId, 'error' => Failure::describe($e)]);
				}
			} catch (EpistolaUnavailable $e) {
				$this->logger->warning('Could not delete delivered documents from Epistola', ['error' => Failure::describe($e)]);
				return;
			}
		}
	}

	/**
	 * Gives up on a result that kept failing, so it no longer blocks the ones
	 * behind it, and tells its user it was not delivered.
	 */
	public function giveUp(Connection $connection, CollectedResult $result): Outcome {
		$this->logger->error('A generated document could not be delivered after repeated attempts; it is given up', ['requestId' => $result->requestId]);
		try {
			$destination = $this->sealer->unseal($result->correlationId);
			$user = $destination !== null && $destination->connectionId === $connection->id ? $this->users->get($destination->userId) : null;
			if ($user instanceof IUser) {
				$this->notifications->documentFailed($user, $result->templateKey, $result->requestId);
			}
		} catch (\Throwable $e) {
			// Giving up must always succeed, or this result blocks the rest after all.
			$this->logger->error('Could not tell a user their document was given up', ['requestId' => $result->requestId, 'error' => Failure::describe($e)]);
		}
		return Outcome::Reported;
	}

	private function reportFailure(IUser $user, CollectedResult $result): Outcome {
		$this->logger->info('Epistola could not generate a document', ['requestId' => $result->requestId, 'error' => $result->error]);
		$this->notifications->documentFailed($user, $result->templateKey, $result->requestId);
		return Outcome::Reported;
	}

	private function reportCancellation(IUser $user, CollectedResult $result): Outcome {
		// A person who cancelled the form knows; an expired form is worth telling.
		if ($result->cancelReason === 'expired') {
			$this->notifications->formExpired($user, $result->templateKey, $result->requestId);
			return Outcome::Reported;
		}
		return Outcome::Skipped;
	}

	private function skipUnknown(CollectedResult $result): Outcome {
		$this->logger->warning('A generation result has a status this version does not know; it is skipped', ['requestId' => $result->requestId]);
		return Outcome::Skipped;
	}
}
