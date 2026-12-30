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

	/** @return array<string, mixed> */
	public function toArray(): array {
		$body = [
			'registry' => $this->catalog->registry,
			'namespace' => $this->catalog->namespace,
			'catalogKey' => $this->catalog->catalogKey,
			'templateKey' => $this->templateKey,
			'environmentKey' => $this->environment,
			// An empty PHP array encodes as a JSON list; the contract wants an object.
			'data' => $this->data === [] ? new \stdClass() : $this->data,
			'filename' => $this->filename,
			'correlationId' => $this->correlationId,
		];
		if ($this->interaction !== null) {
			$body['interactive'] = $this->interaction->toArray();
		}
		if ($this->routingKey !== null) {
			$body['routingKey'] = $this->routingKey;
		}
		return $body;
	}
}
