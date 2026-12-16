<?php

declare(strict_types=1);

namespace OCA\Epistola\Epistola\Model;

final readonly class JobStatus {
	public function __construct(
		public string $requestId,
		public JobState $state,
		/** A fresh link to the form while the job awaits input; links expire within minutes. */
		public ?string $formUrl,
		public ?string $cancelReason,
	) {
	}
}
