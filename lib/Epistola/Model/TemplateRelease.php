<?php

declare(strict_types=1);

namespace OCA\Epistola\Epistola\Model;

final readonly class TemplateRelease {
	public function __construct(
		public string $releaseId,
		public ?string $version,
		public bool $draft,
	) {
	}
}
