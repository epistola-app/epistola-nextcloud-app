<?php

declare(strict_types=1);

namespace OCA\Epistola\Context;

/**
 * Keeps only the prefilled data a template's data contract declares (ADR 0008).
 *
 * A contact's details are a third party's personal data, so a field the template
 * does not ask for is not sent. A value of the wrong type is dropped too: the
 * form then asks for it, rather than refusing the whole request.
 *
 * This is not a validator. Lengths, patterns and formats are left to Epistola's
 * form, which shows the person what to correct.
 */
final class DataContractFilter {
	/** Marks a value to leave out: an object, so no data can be mistaken for it. */
	private readonly object $drop;

	public function __construct() {
		$this->drop = new \stdClass();
	}

	/**
	 * @param array<string, mixed> $data
	 * @param array<string, mixed> $schema the template's data contract, `[]` for none
	 * @return array<string, mixed>
	 */
	public function filter(array $data, array $schema): array {
		$kept = $this->apply($data, $schema, $schema, 0);
		return is_array($kept) ? $kept : [];
	}

	/** @param array<array-key, mixed>|bool $schema */
	private function apply(mixed $value, array|bool $schema, array $root, int $depth): mixed {
		if ($depth > 32 || $schema === false) {
			return $this->drop;
		}
		if ($schema === true || $schema === []) {
			return $value;
		}

		if (is_string($schema['$ref'] ?? null)) {
			$target = $this->resolve($schema['$ref'], $root);
			if ($target === null) {
				return $this->drop;
			}
			$value = $this->apply($value, $target, $root, $depth + 1);
			if ($value === $this->drop) {
				return $this->drop;
			}
		}

		foreach (['anyOf', 'oneOf'] as $keyword) {
			if (is_array($schema[$keyword] ?? null)) {
				$matched = $this->drop;
				foreach ($schema[$keyword] as $option) {
					if (is_array($option) || is_bool($option)) {
						$matched = $this->apply($value, $option, $root, $depth + 1);
						if ($matched !== $this->drop) {
							break;
						}
					}
				}
				if ($matched === $this->drop) {
					return $this->drop;
				}
				$value = $matched;
			}
		}

		if (is_array($schema['allOf'] ?? null)) {
			foreach ($schema['allOf'] as $part) {
				if (is_array($part) || is_bool($part)) {
					$value = $this->apply($value, $part, $root, $depth + 1);
					if ($value === $this->drop) {
						return $this->drop;
					}
				}
			}
		}

		if (array_key_exists('const', $schema) && $value !== $schema['const']) {
			return $this->drop;
		}
		if (is_array($schema['enum'] ?? null) && !in_array($value, $schema['enum'], true)) {
			return $this->drop;
		}
		if (isset($schema['type']) && !$this->hasType($value, $schema['type'])) {
			return $this->drop;
		}

		if (is_array($value) && self::isObject($value) && (isset($schema['properties']) || isset($schema['additionalProperties']) || ($schema['type'] ?? null) === 'object')) {
			return $this->object($value, $schema, $root, $depth);
		}
		if (is_array($value) && array_is_list($value) && isset($schema['items']) && (is_array($schema['items']) || is_bool($schema['items']))) {
			$items = [];
			foreach ($value as $item) {
				$kept = $this->apply($item, $schema['items'], $root, $depth + 1);
				if ($kept !== $this->drop) {
					$items[] = $kept;
				}
			}
			return $items;
		}
		return $value;
	}

	/**
	 * @param array<array-key, mixed> $value
	 * @param array<array-key, mixed> $schema
	 */
	private function object(array $value, array $schema, array $root, int $depth): mixed {
		$properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : null;
		$additional = $schema['additionalProperties'] ?? null;

		// An object that declares nothing about its fields accepts any of them.
		if ($properties === null && ($additional === null || $additional === true)) {
			return $value;
		}

		$kept = [];
		foreach ($value as $name => $fieldValue) {
			$fieldSchema = $properties[$name] ?? (is_array($additional) ? $additional : null);
			if (!is_array($fieldSchema) && !is_bool($fieldSchema)) {
				continue;
			}
			$result = $this->apply($fieldValue, $fieldSchema, $root, $depth + 1);
			if ($result !== $this->drop) {
				$kept[$name] = $result;
			}
		}
		return $kept;
	}

	/** @return array<array-key, mixed>|bool|null */
	private function resolve(string $ref, array $root): array|bool|null {
		// Only references inside the document: the contract's schema is self-contained.
		if (!str_starts_with($ref, '#')) {
			return null;
		}
		$node = $root;
		foreach (array_filter(explode('/', substr($ref, 1)), static fn (string $p): bool => $p !== '') as $part) {
			$part = str_replace(['~1', '~0'], ['/', '~'], rawurldecode($part));
			if (!is_array($node) || !array_key_exists($part, $node)) {
				return null;
			}
			$node = $node[$part];
		}
		return is_array($node) || is_bool($node) ? $node : null;
	}

	private function hasType(mixed $value, mixed $type): bool {
		foreach ((array)$type as $candidate) {
			$matches = match ($candidate) {
				'string' => is_string($value),
				'integer' => is_int($value),
				'number' => is_int($value) || is_float($value),
				'boolean' => is_bool($value),
				'null' => $value === null,
				'array' => is_array($value) && array_is_list($value),
				'object' => self::isObject($value),
				default => false,
			};
			if ($matches) {
				return true;
			}
		}
		return false;
	}

	/** An associative array; an empty array counts, as PHP cannot tell `{}` from `[]`. */
	private static function isObject(mixed $value): bool {
		return is_array($value) && ($value === [] || !array_is_list($value));
	}
}
