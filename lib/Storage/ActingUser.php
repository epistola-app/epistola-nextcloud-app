<?php

declare(strict_types=1);

namespace OCA\Epistola\Storage;

use OCP\Files\ISetupManager;
use OCP\IUser;
use OCP\IUserSession;

/**
 * Does something in a user's files as that user, whoever's request or job it is
 * (ADR 0012): Nextcloud then names the owner in the activity log, and applies the
 * owner's rules, not those of the person whose page happened to deliver.
 */
class ActingUser {
	public function __construct(
		private readonly IUserSession $session,
		private readonly ISetupManager $setup,
	) {
	}

	/**
	 * @template T
	 * @param \Closure(): T $do
	 * @return T
	 */
	public function run(IUser $user, \Closure $do): mixed {
		$before = $this->session->getUser();
		// Nextcloud reports file changes only within the files it was set up for first.
		$this->setup->tearDown();
		$this->session->setVolatileActiveUser($user);
		try {
			$this->setup->setupForUser($user);
			return $do();
		} finally {
			$this->setup->tearDown();
			$this->session->setVolatileActiveUser($before);
		}
	}
}
