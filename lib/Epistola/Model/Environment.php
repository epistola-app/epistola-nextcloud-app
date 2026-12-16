<?php

declare(strict_types=1);

namespace OCA\Epistola\Epistola\Model;

final readonly class Environment {
	public function __construct(
		public string $key,
		public string $name,
		public bool $production,
	) {
	}
}
