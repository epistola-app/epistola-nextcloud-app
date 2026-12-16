<?php

declare(strict_types=1);

namespace OCA\Epistola\Template;

use OCA\Epistola\Epistola\Model\CatalogRef;

/**
 * A template a user may start a document from: which connection, catalog and
 * template, and the release the connection's environment would render, whose
 * data contract decides what is prefilled.
 */
final readonly class TemplateChoice implements \JsonSerializable {
	public function __construct(
		public string $connectionId,
		public string $connectionLabel,
		public CatalogRef $catalog,
		public string $catalogName,
		public string $templateKey,
		public string $templateName,
		public string $release,
		public bool $draft,
		public ?string $environment,
		public ?string $description = null,
	) {
	}

	/** @return array<string, mixed> */
	public function jsonSerialize(): array {
		return [
			'connectionId' => $this->connectionId,
			'connectionLabel' => $this->connectionLabel,
			'catalog' => $this->catalog->toString(),
			'catalogName' => $this->catalogName,
			'templateKey' => $this->templateKey,
			'templateName' => $this->templateName,
			'draft' => $this->draft,
			'environment' => $this->environment,
			'description' => $this->description,
		];
	}
}
