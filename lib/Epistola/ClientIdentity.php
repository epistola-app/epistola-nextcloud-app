<?php

declare(strict_types=1);

namespace OCA\Epistola\Epistola;

use OCP\App\IAppManager;
use OCP\IConfig;
use OCP\ServerVersion;

/**
 * The identity headers every Epistola client sends: a `User-Agent` that starts
 * with the contract version, and `X-EP-Node-Id`, which makes a collector a node
 * of its application's consumer.
 */
class ClientIdentity {
	/** The contract version this client was written against. */
	public const CONTRACT_VERSION = '2.2.0';

	public function __construct(
		private readonly IAppManager $appManager,
		private readonly IConfig $config,
		private readonly ServerVersion $serverVersion,
	) {
	}

	public function userAgent(): string {
		return sprintf(
			'epistola-contract/%s epistola-nextcloud/%s nextcloud/%s',
			self::CONTRACT_VERSION,
			$this->appManager->getAppVersion('epistola'),
			$this->serverVersion->getVersionString(),
		);
	}

	/**
	 * This Nextcloud, whichever of its servers calls: one of them collects at a time
	 * (ADR 0012), so Epistola never has to move partitions between them.
	 */
	public function nodeId(): string {
		return substr($this->config->getSystemValueString('instanceid', 'nextcloud'), 0, 100);
	}
}
