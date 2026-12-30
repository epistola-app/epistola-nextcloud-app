<?php

declare(strict_types=1);

namespace OCA\Epistola\Epistola\Model;

/**
 * Which part of a connection's results one node gets: Epistola divides them over
 * its nodes by the hash of each document's routing key.
 */
final readonly class Partitions {
	private const ATTEMPTS = 2000;

	/** @param list<int> $mine */
	public function __construct(
		public int $total,
		public array $mine,
		public string $hash,
	) {
	}

	public static function parse(mixed $node): ?self {
		if (!is_array($node) || !is_int($node['total'] ?? null) || !is_array($node['mine'] ?? null) || !is_string($node['hash'] ?? null)) {
			return null;
		}
		return new self($node['total'], array_values(array_filter($node['mine'], is_int(...))), $node['hash']);
	}

	/**
	 * A random routing key whose result comes back to this node. Null when any key
	 * would do, or when this cannot tell: Epistola then spreads by request id.
	 */
	public function routingKey(): ?string {
		if ($this->hash !== 'murmur3' || $this->total < 1 || $this->mine === [] || count($this->mine) >= $this->total) {
			return null;
		}
		$prefix = bin2hex(random_bytes(8));
		for ($i = 0; $i < self::ATTEMPTS; $i++) {
			if (in_array(self::partitionOf("$prefix-$i", $this->total), $this->mine, true)) {
				return "$prefix-$i";
			}
		}
		return null;
	}

	/** As the contract prescribes it: MurmurHash3 x86 32-bit with seed 0. */
	public static function partitionOf(string $routingKey, int $total): int {
		return ((int)hexdec(hash('murmur3a', $routingKey)) & 0x7FFFFFFF) % $total;
	}
}
