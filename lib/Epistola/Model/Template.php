<?php

declare(strict_types=1);

namespace OCA\Epistola\Epistola\Model;

final readonly class Template {
	/** @param list<TemplateRelease> $releases newest first, as Epistola lists them */
	public function __construct(
		public string $key,
		public string $name,
		public array $releases,
		public ?string $description = null,
	) {
	}
}
