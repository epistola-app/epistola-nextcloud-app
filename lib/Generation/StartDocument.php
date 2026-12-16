<?php

declare(strict_types=1);

namespace OCA\Epistola\Generation;

use OCA\Epistola\Epistola\Model\CatalogRef;

/** What a user asked for: a document from this template, into this folder. */
final readonly class StartDocument {
	/** @param array<string, mixed> $data fields of the user's own, such as a data file's; they win over the context */
	public function __construct(
		public string $connectionId,
		public CatalogRef $catalog,
		public string $templateKey,
		public int $folderId,
		public ?string $recipientId,
		public GenerationMode $mode,
		public array $data = [],
	) {
	}
}
