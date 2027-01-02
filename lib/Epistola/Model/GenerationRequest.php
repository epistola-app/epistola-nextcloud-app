<?php

declare(strict_types=1);

namespace OCA\Epistola\Epistola\Model;

final readonly class GenerationRequest {
	/** @param array<string, mixed> $data */
	public function __construct(
		public CatalogRef $catalog,
		public string $templateKey,
		public ?string $environment,
		public array $data,
		public string $filename,
		/** Sealed: it carries the destination (ADR 0004). */
		public string $correlationId,
		public ?Interaction $interaction = null,
		/** Decides which node gets the result; null leaves it to Epistola. */
		public ?string $routingKey = null,
	) {
	}
}
