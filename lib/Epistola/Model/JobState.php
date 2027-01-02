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

	/** From the client, which gives a status it does not know as text. */
	public static function of(\BackedEnum|string $status): self {
		return self::tryFrom((string)($status instanceof \BackedEnum ? $status->value : $status)) ?? self::Unknown;
	}

	public function isFinal(): bool {
		return $this === self::Completed || $this === self::Failed || $this === self::Cancelled;
	}
}
