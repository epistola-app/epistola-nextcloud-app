<?php

declare(strict_types=1);

namespace OCA\Epistola\Generation;

final readonly class StartedDocument {
	public function __construct(
		public string $connectionId,
		public string $requestId,
		/** Where to send the person: the form, in our page or Epistola's, or the return page when nothing is asked. */
		public ?string $nextUrl,
		/** For the browser: that this job is its user's (JobProofs). */
		public string $proof,
	) {
	}
}
