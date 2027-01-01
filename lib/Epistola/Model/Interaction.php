<?php

declare(strict_types=1);

namespace OCA\Epistola\Epistola\Model;

/**
 * Asks Epistola to let a person complete the data on its form before the
 * document renders (contract ADR 0011, app ADR 0007).
 */
final readonly class Interaction {
	public function __construct(
		public InteractionTrigger $trigger,
		/** Where the browser goes afterwards. Never carries a destination (ADR 0004). */
		public string $returnUrl,
		public ?string $title = null,
		public ?string $locale = null,
	) {
	}
}
