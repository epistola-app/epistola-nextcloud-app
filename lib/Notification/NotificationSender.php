<?php

declare(strict_types=1);

namespace OCA\Epistola\Notification;

use OCA\Epistola\AppInfo\Application;
use OCA\Epistola\Support\BusyDatabase;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\File;
use OCP\IUser;
use OCP\Notification\IManager;

/**
 * Tells a user what became of a document they started. The texts are composed by
 * [Notifier], in the user's language, when the notification is shown.
 */
class NotificationSender {
	public const DOCUMENT_READY = 'document_ready';
	public const DOCUMENT_FAILED = 'document_failed';
	public const DOCUMENT_DID_NOT_FIT = 'document_did_not_fit';
	public const FORM_EXPIRED = 'form_expired';

	public function __construct(
		private readonly IManager $notifications,
		private readonly ITimeFactory $time,
		private readonly BusyDatabase $database,
	) {
	}

	public function documentReady(IUser $user, File $file, string $folderPath, string $requestId): void {
		$this->send($user, $requestId, self::DOCUMENT_READY, [
			'fileId' => $file->getId(),
			'name' => $file->getName(),
			'path' => rtrim($folderPath, '/') . '/' . $file->getName(),
		]);
	}

	public function documentFailed(IUser $user, string $templateKey, string $requestId): void {
		$this->send($user, $requestId, self::DOCUMENT_FAILED, ['template' => $templateKey]);
	}

	public function documentDidNotFit(IUser $user, string $templateKey, string $requestId): void {
		$this->send($user, $requestId, self::DOCUMENT_DID_NOT_FIT, ['template' => $templateKey]);
	}

	public function formExpired(IUser $user, string $templateKey, string $requestId): void {
		$this->send($user, $requestId, self::FORM_EXPIRED, ['template' => $templateKey]);
	}

	/**
	 * Which of the outcomes above the user was told about a request, or null: also
	 * when they dismissed the notification, or the notifications app is off.
	 */
	public function outcomeOf(IUser $user, string $requestId): ?string {
		$about = $this->notifications->createNotification()
			->setApp(Application::APP_ID)
			->setUser($user->getUID())
			->setObject('generation', $requestId);
		if ($this->notifications->getCount($about) === 0) {
			return null;
		}
		foreach ([self::DOCUMENT_READY, self::DOCUMENT_FAILED, self::DOCUMENT_DID_NOT_FIT, self::FORM_EXPIRED] as $subject) {
			if ($this->notifications->getCount($about->setSubject($subject)) > 0) {
				return $subject;
			}
		}
		return null;
	}

	/** @param array<string, mixed> $parameters */
	private function send(IUser $user, string $requestId, string $subject, array $parameters): void {
		$notification = $this->notifications->createNotification();
		$notification->setApp(Application::APP_ID)
			->setUser($user->getUID())
			->setDateTime($this->time->getDateTime())
			->setObject('generation', $requestId)
			->setSubject($subject, $parameters);
		$this->database->retry(function () use ($notification): void {
			$this->notifications->notify($notification);
		});
	}
}
