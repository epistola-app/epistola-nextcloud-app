<?php

declare(strict_types=1);

namespace OCA\Epistola\Generation;

use OCA\Epistola\Epistola\Model\JobState;

/** A job as its own user may see it: where it is, and the file once it is there. */
final readonly class JobView implements \JsonSerializable {
	public function __construct(
		public JobState $state,
		public ?string $formUrl,
		public ?int $fileId,
		public ?string $fileName,
		public ?string $folderPath,
	) {
	}

	/** @return array<string, mixed> */
	public function jsonSerialize(): array {
		return [
			'state' => $this->state->value,
			'formUrl' => $this->formUrl,
			'delivered' => $this->fileId !== null,
			'fileId' => $this->fileId,
			'fileName' => $this->fileName,
			'folderPath' => $this->folderPath,
		];
	}
}
