<?php

declare(strict_types=1);

namespace OCA\Epistola\Collector;

/** What became of one collected result. Every outcome is acknowledged. */
enum Outcome: string {
	/** The document was written to the user's folder. */
	case Delivered = 'delivered';

	/** The document was already there: the result came a second time. */
	case AlreadyDelivered = 'already-delivered';

	/** A failure or an expired form, reported to the user. */
	case Reported = 'reported';

	/** Cannot be delivered and never will be, such as for a deleted user. */
	case Skipped = 'skipped';

	/** Not sealed by this Nextcloud, or sealed for another connection (ADR 0004). */
	case NotOurs = 'not-ours';
}
