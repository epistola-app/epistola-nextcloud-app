<?php

declare(strict_types=1);

namespace OCA\Epistola\Notification;

use OCA\Epistola\AppInfo\Application;
use OCP\IURLGenerator;
use OCP\L10N\IFactory;
use OCP\Notification\INotification;
use OCP\Notification\INotifier;
use OCP\Notification\UnknownNotificationException;

final class Notifier implements INotifier {
	public function __construct(
		private readonly IFactory $l10nFactory,
		private readonly IURLGenerator $urlGenerator,
	) {
	}

	public function getID(): string {
		return Application::APP_ID;
	}

	public function getName(): string {
		return $this->l10nFactory->get(Application::APP_ID)->t('Epistola');
	}

	public function prepare(INotification $notification, string $languageCode): INotification {
		if ($notification->getApp() !== Application::APP_ID) {
			throw new UnknownNotificationException();
		}
		$l = $this->l10nFactory->get(Application::APP_ID, $languageCode);
		$parameters = $notification->getSubjectParameters();
		$notification->setIcon($this->urlGenerator->getAbsoluteURL($this->urlGenerator->imagePath(Application::APP_ID, 'app-dark.svg')));

		switch ($notification->getSubject()) {
			case NotificationSender::DOCUMENT_READY:
				$fileId = (int)($parameters['fileId'] ?? 0);
				$link = $this->urlGenerator->linkToRouteAbsolute('files.viewcontroller.showFile', ['fileid' => $fileId]);
				self::subject($notification, $l->t('Your document {file} is ready'), [
					'file' => [
						'type' => 'file',
						'id' => (string)$fileId,
						'name' => (string)($parameters['name'] ?? ''),
						'path' => ltrim((string)($parameters['path'] ?? ''), '/'),
						'link' => $link,
					],
				]);
				$notification->setLink($link);
				return $notification;
			case NotificationSender::DOCUMENT_FAILED:
				self::subject($notification, $l->t('A document from template {template} could not be created'), [
					'template' => ['type' => 'highlight', 'id' => 'template', 'name' => (string)($parameters['template'] ?? '')],
				]);
				$notification->setRichMessage($l->t('Try again. If it fails again, give your administrator this reference: {reference}'), [
					'reference' => ['type' => 'highlight', 'id' => 'reference', 'name' => $notification->getObjectId()],
				]);
				return $notification;
			case NotificationSender::DOCUMENT_DID_NOT_FIT:
				self::subject($notification, $l->t('A document from template {template} could not be saved: your storage is full'), [
					'template' => ['type' => 'highlight', 'id' => 'template', 'name' => (string)($parameters['template'] ?? '')],
				]);
				$notification->setRichMessage($l->t('Free up space and create the document again. Your administrator can find it in Epistola by this reference: {reference}'), [
					'reference' => ['type' => 'highlight', 'id' => 'reference', 'name' => $notification->getObjectId()],
				]);
				return $notification;
			case NotificationSender::FORM_EXPIRED:
				self::subject($notification, $l->t('The form for a document from template {template} expired before it was submitted'), [
					'template' => ['type' => 'highlight', 'id' => 'template', 'name' => (string)($parameters['template'] ?? '')],
				]);
				return $notification;
			default:
				throw new UnknownNotificationException();
		}
	}

	/**
	 * Sets the rich subject, and the plain one clients without rich text show.
	 *
	 * @param array<string, array<string, string>> $parameters
	 */
	private static function subject(INotification $notification, string $subject, array $parameters): void {
		$plain = $subject;
		foreach ($parameters as $key => $parameter) {
			$plain = str_replace('{' . $key . '}', $parameter['name'] ?? '', $plain);
		}
		$notification->setParsedSubject($plain);
		$notification->setRichSubject($subject, $parameters);
	}
}
