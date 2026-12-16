<?php

declare(strict_types=1);

namespace OCA\Epistola\Context;

/**
 * A person or organisation on a letter, in the shape of Epistola's common
 * `postal-address` data type, extended (ADR 0008): `address` is the street line,
 * as that type has it, and the rest are fields of their own.
 */
final readonly class PostalAddress {
	public function __construct(
		public string $name = '',
		public string $address = '',
		public string $postalCode = '',
		public string $city = '',
		public string $country = '',
		public string $email = '',
		public string $phone = '',
		public string $organisation = '',
		public string $role = '',
	) {
	}

	/** @return array<string, string> the non-empty fields only, so the form shows what is missing */
	public function toArray(): array {
		return array_filter(get_object_vars($this), static fn (string $value): bool => $value !== '');
	}
}
