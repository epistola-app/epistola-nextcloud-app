<?php

declare(strict_types=1);

namespace OCA\Epistola\Context;

use OCP\Contacts\IManager;
use OCP\Share\IManager as ShareManager;

/**
 * The user's contacts, as recipients (ADR 0008). Reads through Nextcloud's
 * contacts manager, which searches every address book the user can see.
 *
 * The browser only ever sends a contact's id back. Its details are read here, so
 * what goes to Epistola is what the address book holds.
 */
class ContactDirectory {
	private const ID_SEPARATOR = ':';

	public function __construct(
		private readonly IManager $contacts,
		private readonly ShareManager $sharing,
	) {
	}

	/**
	 * Colleagues in the system address book are found by an exact match only, and
	 * not at all when the administrator turned that off for sharing.
	 *
	 * @return array{enumeration: false, fullmatch: bool}
	 */
	private function privacy(): array {
		return ['enumeration' => false, 'fullmatch' => $this->sharing->allowEnumerationFullMatch()];
	}

	/** @return list<ContactSummary> */
	public function search(string $pattern, int $limit = 10): array {
		if (!$this->contacts->isEnabled() || trim($pattern) === '') {
			return [];
		}
		$found = [];
		foreach ($this->contacts->search($pattern, ['FN', 'EMAIL', 'ORG'], ['limit' => $limit] + $this->privacy()) as $entry) {
			if (!is_array($entry) || !is_string($entry['UID'] ?? null)) {
				continue;
			}
			$address = self::address($entry);
			$found[] = new ContactSummary(
				self::idOf($entry),
				$address->name,
				$address->email,
				$address->organisation,
				$address->city,
			);
		}
		return $found;
	}

	public function find(string $id): ?PostalAddress {
		[$addressBook, $uid] = array_pad(explode(self::ID_SEPARATOR, $id, 2), 2, '');
		if ($uid === '' || !$this->contacts->isEnabled()) {
			return null;
		}
		foreach ($this->contacts->search($uid, ['UID'], ['strict_search' => true, 'limit' => 5] + $this->privacy()) as $entry) {
			if (is_array($entry) && ($entry['UID'] ?? null) === $uid && (string)($entry['addressbook-key'] ?? '') === $addressBook) {
				return self::address($entry);
			}
		}
		return null;
	}

	/** @param array<array-key, mixed> $entry */
	private static function idOf(array $entry): string {
		return (string)($entry['addressbook-key'] ?? '') . self::ID_SEPARATOR . (string)$entry['UID'];
	}

	/** @param array<array-key, mixed> $entry a contact as the contacts manager returns it */
	public static function address(array $entry): PostalAddress {
		// ADR: post office box; extended address; street; locality; region; postal code; country.
		$adr = explode(';', self::first($entry['ADR'] ?? null));
		$part = static fn (int $index): string => trim(str_replace('\\,', ',', $adr[$index] ?? ''));
		$street = trim($part(1) !== '' ? $part(2) . ' ' . $part(1) : $part(2));

		return new PostalAddress(
			name: trim(self::first($entry['FN'] ?? null)),
			address: $street,
			postalCode: $part(5),
			city: $part(3),
			country: $part(6),
			email: trim(self::first($entry['EMAIL'] ?? null)),
			phone: trim(self::first($entry['TEL'] ?? null)),
			// ORG is "organisation;unit;…"; the letter wants the organisation.
			organisation: trim(explode(';', self::first($entry['ORG'] ?? null))[0]),
		);
	}

	private static function first(mixed $value): string {
		if (is_array($value)) {
			$value = $value[0] ?? '';
			if (is_array($value)) {
				$value = $value['value'] ?? '';
			}
		}
		return is_string($value) ? $value : '';
	}
}
