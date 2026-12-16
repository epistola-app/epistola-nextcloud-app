<?php

declare(strict_types=1);

namespace OCA\Epistola\Epistola\Model;

/** Where a catalog lives: registry, namespace and key together name it. */
final readonly class CatalogRef {
	public function __construct(
		public string $registry,
		public string $namespace,
		public string $catalogKey,
	) {
	}

	/** A stable string form, for identifiers in the browser: `registry/namespace/catalogKey`. */
	public function toString(): string {
		return $this->registry . '/' . $this->namespace . '/' . $this->catalogKey;
	}

	public static function fromString(string $value): self {
		$parts = explode('/', $value);
		if (count($parts) !== 3 || in_array('', $parts, true)) {
			throw new \InvalidArgumentException('A catalog is written registry/namespace/catalogKey.');
		}
		return new self($parts[0], $parts[1], $parts[2]);
	}
}
