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

	/**
	 * How to address this release in a path: its version once released, else its id.
	 *
	 * The contract allows either for a released release. The version is used
	 * because Suite 2.2.0-rc.1 lists templates with a `releaseId` that is not the
	 * release's id (a UUID where listCatalogReleases gives `z5fejasv`), and
	 * addressing a release by it answers 404. A draft has no version, so it can
	 * only be addressed by that id, and is exposed to the defect.
	 */
	public function ref(): string {
		return $this->version ?? $this->releaseId;
	}
}
