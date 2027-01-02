<?php

declare(strict_types=1);

namespace OCA\Epistola\Epistola;

use OCA\Epistola\Vendor\Epistola\Client\Identity\ClientIdentity as Identity;
use OCP\App\IAppManager;
use OCP\IConfig;
use OCP\ServerVersion;

/** Who the app says it is to Epistola, and which node of its application's consumer. */
class ClientIdentity {
	public function __construct(
		private readonly IAppManager $appManager,
		private readonly IConfig $config,
		private readonly ServerVersion $serverVersion,
	) {
	}

	/** @param ?string $nodeId the node to speak for, when it is not this server */
	public function forNode(?string $nodeId = null): Identity {
		return new Identity($nodeId ?? $this->nodeId(), [
			'epistola-nextcloud' => $this->appManager->getAppVersion('epistola'),
			// "36.0.0 beta 1" before a release; a space would start another product.
			'nextcloud' => str_replace(' ', '-', $this->serverVersion->getVersionString()),
		]);
	}

	/**
	 * This server of this Nextcloud: Epistola divides the results over them (ADR
	 * 0013). The host name is hashed, as it is nobody else's business.
	 */
	public function nodeId(): string {
		return substr($this->config->getSystemValueString('instanceid', 'nextcloud'), 0, 80) . '-' . substr(hash('sha256', $this->hostName()), 0, 12);
	}

	protected function hostName(): string {
		return (string)gethostname();
	}
}
