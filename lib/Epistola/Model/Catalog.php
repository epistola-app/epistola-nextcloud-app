<?php

declare(strict_types=1);

namespace OCA\Epistola\Epistola\Model;

final readonly class Catalog {
	public function __construct(
		public CatalogRef $ref,
		public string $name,
	) {
	}
}
