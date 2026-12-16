<?php

declare(strict_types=1);

namespace OCA\Epistola\Connection;

/**
 * The organisation a connection's documents are sent on behalf of: the letterhead
 * fields every document receives as `organisation` (ADR 0008).
 */
final readonly class OrganisationDetails {
	public function __construct(
		public string $name = '',
		public string $address = '',
		public string $postalCode = '',
		public string $city = '',
		public string $country = '',
		public string $signatory = '',
	) {
	}

	/** @param array<string, mixed> $values */
	public static function fromArray(array $values): self {
		$text = static fn (string $key): string => is_string($values[$key] ?? null) ? trim($values[$key]) : '';
		return new self($text('name'), $text('address'), $text('postalCode'), $text('city'), $text('country'), $text('signatory'));
	}

	/** @return array<string, string> */
	public function toArray(): array {
		return [
			'name' => $this->name,
			'address' => $this->address,
			'postalCode' => $this->postalCode,
			'city' => $this->city,
			'country' => $this->country,
			'signatory' => $this->signatory,
		];
	}
}
