<?php

declare(strict_types=1);

namespace OCA\Epistola\Context;

use OCA\Epistola\Connection\Connection;
use OCP\Accounts\IAccountManager;
use OCP\Accounts\PropertyDoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IUser;

/**
 * Builds the published "Nextcloud context" a document is prefilled with
 * (ADR 0008):
 *
 *     sender        the user, from their profile
 *     recipient     the contact the user picked, if any
 *     organisation  the connection's organisation details
 *     file          the folder the document goes to
 *     date          today, which the person can change on the form
 *
 * Every field is optional. The template's data contract decides which are sent.
 */
class NextcloudContextBuilder {
	/** What a template without a data contract receives: nothing about a third party. */
	private const WITHOUT_CONTRACT = ['sender', 'organisation', 'file', 'date'];

	public function __construct(
		private readonly IAccountManager $accounts,
		private readonly ITimeFactory $time,
		private readonly DataContractFilter $filter,
	) {
	}

	/**
	 * @param array<string, mixed> $dataContract the template's contract; `[]` for none
	 * @return array<string, mixed>
	 */
	public function build(IUser $user, Connection $connection, ?PostalAddress $recipient, string $folderName, array $dataContract): array {
		$context = array_filter([
			'sender' => $this->sender($user)->toArray(),
			'recipient' => $recipient?->toArray() ?? [],
			'organisation' => array_filter($connection->organisation->toArray(), static fn (string $v): bool => $v !== ''),
			'file' => ['folder' => $folderName],
			'date' => $this->time->getDateTime()->format('Y-m-d'),
		], static fn (mixed $value): bool => $value !== [] && $value !== '');

		if ($dataContract === []) {
			return array_intersect_key($context, array_flip(self::WITHOUT_CONTRACT));
		}
		return $this->filter->filter($context, $dataContract);
	}

	private function sender(IUser $user): PostalAddress {
		$account = $this->accounts->getAccount($user);
		$property = static function (string $name) use ($account): string {
			try {
				return trim($account->getProperty($name)->getValue());
			} catch (PropertyDoesNotExistException) {
				return '';
			}
		};
		return new PostalAddress(
			name: $property(IAccountManager::PROPERTY_DISPLAYNAME) ?: $user->getDisplayName(),
			address: $property(IAccountManager::PROPERTY_ADDRESS),
			email: $property(IAccountManager::PROPERTY_EMAIL),
			phone: $property(IAccountManager::PROPERTY_PHONE),
			organisation: $property(IAccountManager::PROPERTY_ORGANISATION),
			role: $property(IAccountManager::PROPERTY_ROLE),
		);
	}
}
