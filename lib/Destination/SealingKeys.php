<?php

declare(strict_types=1);

namespace OCA\Epistola\Destination;

use OCA\Epistola\AppInfo\Application;
use OCP\IAppConfig;
use OCP\Security\ISecureRandom;

/**
 * The keys destinations are sealed with, kept in the app configuration as
 * sensitive values (ADR 0004).
 *
 * Old keys are kept after a rotation, so results submitted before it can still be
 * unsealed. The first key is created when the app is installed, by a repair step,
 * never lazily: two processes creating it at once would seal with a key one of
 * them then overwrites.
 */
class SealingKeys {
	private const KEY_ACTIVE = 'sealing.active';
	private const KEY_PREFIX = 'sealing.key.';

	public function __construct(
		private readonly IAppConfig $appConfig,
		private readonly ISecureRandom $random,
	) {
	}

	/** @return array{0: string, 1: string} the active key id and key */
	public function active(): array {
		$id = $this->appConfig->getValueString(Application::APP_ID, self::KEY_ACTIVE);
		$key = $id === '' ? null : $this->get($id);
		if ($key === null) {
			throw new CannotSeal('No sealing key exists. Disable and enable the app to create one.');
		}
		return [$id, $key];
	}

	public function get(string $id): ?string {
		$encoded = $this->appConfig->getValueString(Application::APP_ID, self::KEY_PREFIX . $id);
		if ($encoded === '') {
			return null;
		}
		$key = base64_decode($encoded, true);
		return $key !== false && strlen($key) === SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES ? $key : null;
	}

	/** Creates the first key, and does nothing when one exists. */
	public function ensureActive(): void {
		if ($this->appConfig->getValueString(Application::APP_ID, self::KEY_ACTIVE) !== '') {
			return;
		}
		$this->rotate();
	}

	/** Makes a new key active, keeping the old ones for results still in flight. */
	public function rotate(): string {
		$id = 'k' . $this->random->generate(6, ISecureRandom::CHAR_LOWER . ISecureRandom::CHAR_DIGITS);
		$this->appConfig->setValueString(
			Application::APP_ID,
			self::KEY_PREFIX . $id,
			base64_encode(sodium_crypto_aead_xchacha20poly1305_ietf_keygen()),
			sensitive: true,
		);
		$this->appConfig->setValueString(Application::APP_ID, self::KEY_ACTIVE, $id);
		return $id;
	}
}
