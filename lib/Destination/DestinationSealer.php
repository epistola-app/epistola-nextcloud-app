<?php

declare(strict_types=1);

namespace OCA\Epistola\Destination;

/**
 * Seals a destination into a correlationId, and unseals it again (ADR 0004).
 *
 *     nc1.<keyId>.<base64url(nonce ‖ ciphertext ‖ tag)>
 *
 * XChaCha20-Poly1305 keeps the user and folder from Epistola, and makes a forged
 * destination fail to unseal. The prefix is authenticated as associated data, so
 * a sealed value cannot be moved to another key id or format version.
 */
class DestinationSealer {
	private const VERSION = 'nc1';
	/** The contract's limit on correlationId. */
	public const MAX_LENGTH = 255;
	private const MAX_PLAINTEXT = 120;

	public function __construct(
		private readonly SealingKeys $keys,
	) {
	}

	public function seal(#[\SensitiveParameter] Destination $destination): string {
		$plaintext = json_encode(
			[$destination->connectionId, $destination->userId, $destination->folderId, $destination->row],
			JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
		);
		if (strlen($plaintext) > self::MAX_PLAINTEXT) {
			throw new CannotSeal('The destination is too long to seal into a correlationId.');
		}

		[$keyId, $key] = $this->keys->active();
		$prefix = self::VERSION . '.' . $keyId;
		$nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
		$sealed = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plaintext, $prefix, $nonce, $key);

		$correlationId = $prefix . '.' . sodium_bin2base64($nonce . $sealed, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
		if (strlen($correlationId) > self::MAX_LENGTH) {
			throw new CannotSeal('The sealed destination exceeds the correlationId limit.');
		}
		return $correlationId;
	}

	/**
	 * The destination a correlationId seals, or null when it was not sealed by
	 * this Nextcloud: another format, an unknown key, or a forgery.
	 */
	public function unseal(?string $correlationId): ?Destination {
		if ($correlationId === null || strlen($correlationId) > self::MAX_LENGTH) {
			return null;
		}
		$parts = explode('.', $correlationId);
		if (count($parts) !== 3 || $parts[0] !== self::VERSION) {
			return null;
		}
		[, $keyId, $payload] = $parts;
		$key = $this->keys->get($keyId);
		if ($key === null) {
			return null;
		}

		try {
			$raw = sodium_base642bin($payload, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
		} catch (\SodiumException) {
			return null;
		}
		if (strlen($raw) <= SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES) {
			return null;
		}
		$nonce = substr($raw, 0, SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
		$sealed = substr($raw, SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
		$plaintext = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt($sealed, self::VERSION . '.' . $keyId, $nonce, $key);
		if ($plaintext === false) {
			return null;
		}

		$fields = json_decode($plaintext, true);
		if (!is_array($fields) || count($fields) !== 4
			|| !is_string($fields[0]) || !is_string($fields[1]) || !is_int($fields[2])
			|| ($fields[3] !== null && !is_int($fields[3]))) {
			return null;
		}
		return new Destination($fields[0], $fields[1], $fields[2], $fields[3]);
	}
}
