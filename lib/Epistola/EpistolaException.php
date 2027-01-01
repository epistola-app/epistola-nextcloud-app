<?php

declare(strict_types=1);

namespace OCA\Epistola\Epistola;

/**
 * Epistola answered with a problem (RFC 9457). The message is Epistola's title
 * and detail, which name fields and rules, never a person's data.
 */
class EpistolaException extends \RuntimeException {
	public function __construct(
		public readonly int $status,
		public readonly ?string $type,
		public readonly ?string $title,
		public readonly ?string $detail,
	) {
		parent::__construct(trim(($title ?? 'Epistola refused the request') . ($detail !== null ? ': ' . $detail : '')) . " (HTTP $status)");
	}

	/** Worth trying again later: Epistola is overloaded or failing, not refusing. */
	public function isTransient(): bool {
		return $this->status === 429 || $this->status >= 500;
	}
}
