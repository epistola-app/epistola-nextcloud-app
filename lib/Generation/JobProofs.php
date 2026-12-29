<?php

declare(strict_types=1);

namespace OCA\Epistola\Generation;

use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IUser;
use OCP\Security\ICrypto;

/**
 * Hands a person's browser the proof that a job is theirs, so their waiting page
 * needs no request to Epistola to show it, and Nextcloud nothing to remember
 * (ADR 0012).
 *
 * Encrypted and authenticated with this Nextcloud's secret. It names its user,
 * so it is worth nothing to anyone else, and it is not the correlationId.
 */
class JobProofs {
	private const PURPOSE = 'epistola.job.1';
	private const VALID_SECONDS = 24 * 3600;

	public function __construct(
		private readonly ICrypto $crypto,
		private readonly ITimeFactory $time,
	) {
	}

	public function issue(IUser $user, JobProof $proof): string {
		return $this->crypto->encrypt(json_encode(
			[self::PURPOSE, $user->getUID(), $this->time->getTime() + self::VALID_SECONDS, $proof->connectionId, $proof->requestId, $proof->folderId, $proof->fileName],
			JSON_THROW_ON_ERROR,
		));
	}

	/** The proof, or null when it is not one, has expired, or is somebody else's. */
	public function read(IUser $user, #[\SensitiveParameter] string $sealed): ?JobProof {
		try {
			$fields = json_decode($this->crypto->decrypt($sealed), true);
		} catch (\Exception) {
			return null;
		}
		if (!is_array($fields) || count($fields) !== 7) {
			return null;
		}
		[$purpose, $userId, $expires, $connectionId, $requestId, $folderId, $fileName] = array_values($fields);
		if ($purpose !== self::PURPOSE || $userId !== $user->getUID() || !is_int($expires) || $expires < $this->time->getTime()
			|| !is_string($connectionId) || !is_string($requestId) || !is_int($folderId) || !(is_string($fileName) || $fileName === null)) {
			return null;
		}
		return new JobProof($connectionId, $requestId, $folderId, $fileName);
	}
}
