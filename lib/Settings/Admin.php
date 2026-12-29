<?php

declare(strict_types=1);

namespace OCA\Epistola\Settings;

use OCA\Epistola\AppInfo\Application;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\IAppConfig;
use OCP\Settings\ISettings;
use OCP\Util;

final class Admin implements ISettings {
	public function __construct(
		private readonly IInitialState $initialState,
		private readonly IAppConfig $appConfig,
	) {
	}

	public function getForm(): TemplateResponse {
		// Documents are delivered by background jobs, which only cron runs on time.
		$this->initialState->provideInitialState('admin', [
			'cron' => $this->appConfig->getValueString('core', 'backgroundjobs_mode', 'ajax') === 'cron',
		]);
		Util::addScript(Application::APP_ID, 'epistola-admin');
		return new TemplateResponse(Application::APP_ID, 'admin');
	}

	public function getSection(): string {
		return Application::APP_ID;
	}

	public function getPriority(): int {
		return 10;
	}
}
