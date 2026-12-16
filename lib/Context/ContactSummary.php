<?php

declare(strict_types=1);

namespace OCA\Epistola\Context;

/** A contact as the recipient picker shows it. */
final readonly class ContactSummary implements \JsonSerializable {
	public function __construct(
		/** Opaque to the browser: the address book and the contact's UID. */
		public string $id,
		public string $name,
		public string $email,
		public string $organisation,
		public string $city,
	) {
	}

	/** @return array<string, string> */
	public function jsonSerialize(): array {
		return get_object_vars($this);
	}
}
