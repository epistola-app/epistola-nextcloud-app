<?php

declare(strict_types=1);

namespace OCA\Epistola\Listener;

use OCA\Epistola\AppInfo\Application;
use OCA\Files\Event\LoadAdditionalScriptsEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Util;

/**
 * Adds "New document from template" to the Files app's New menu: the place a
 * person already is when they need a letter in a folder.
 *
 * @template-implements IEventListener<Event>
 */
final class LoadFilesIntegration implements IEventListener {
	public function handle(Event $event): void {
		if (!$event instanceof LoadAdditionalScriptsEvent) {
			return;
		}
		Util::addInitScript(Application::APP_ID, 'epistola-files');
	}
}
