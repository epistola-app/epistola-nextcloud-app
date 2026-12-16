<?php

declare(strict_types=1);

namespace OCA\Epistola\Epistola\Model;

/** Where a generation job stands. A status a newer server adds reads as [Unknown]. */
enum JobState: string {
	case AwaitingInput = 'awaiting-input';
	case Pending = 'pending';
	case InProgress = 'in-progress';
	case Completed = 'completed';
	case Failed = 'failed';
	case Cancelled = 'cancelled';
	case Unknown = 'unknown';

	public static function parse(mixed $value): self {
		return is_string($value) ? (self::tryFrom($value) ?? self::Unknown) : self::Unknown;
	}

	public function isFinal(): bool {
		return $this === self::Completed || $this === self::Failed || $this === self::Cancelled;
	}
}
