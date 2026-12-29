<?php

declare(strict_types=1);

namespace OCA\Epistola\Generation;

use OCA\Epistola\Epistola\Model\JobState;

/** A job as its own user may see it: where it is, and the file once it is there. */
final readonly class JobView implements \JsonSerializable {
	public const PROBLEM_NO_ROOM = 'no-room';
	public const PROBLEM_EXPIRED = 'expired';

	public function __construct(
		public JobState $state,
		public ?string $folderPath,
		public ?string $formUrl = null,
		public bool $delivered = false,
		public ?int $fileId = null,
		public ?string $fileName = null,
		/** Why it ended without a document, where that says more than the state. */
		public ?string $problem = null,
		/** For the page's next checks; only when it asked Epistola. */
		public ?string $proof = null,
	) {
	}

	/** @return array<string, mixed> */
	public function jsonSerialize(): array {
		return [
			'state' => $this->state->value,
			'formUrl' => $this->formUrl,
			'delivered' => $this->delivered,
			'fileId' => $this->fileId,
			'fileName' => $this->fileName,
			'folderPath' => $this->folderPath,
			'problem' => $this->problem,
			'proof' => $this->proof,
		];
	}
}
