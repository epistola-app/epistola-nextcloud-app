<?php

declare(strict_types=1);

namespace OCA\Epistola\Epistola\Model;

/** What Epistola answered to a generation request. */
final readonly class Submission {
	public function __construct(
		public string $requestId,
		public JobState $state,
		/** Where to send the person; null when nothing has to be asked. */
		public ?string $formUrl,
	) {
	}
}
