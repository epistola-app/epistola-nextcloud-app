<?php

declare(strict_types=1);

namespace OCA\Epistola\Generation;

/** Whether Epistola lets this Nextcloud show its form in a page (ADR 0007). */
enum FormEmbedding: string {
	case Allowed = 'allowed';

	/** An administrator of Epistola still has to allow this Nextcloud's address. */
	case NotAllowed = 'not-allowed';

	/** This version of Epistola cannot do it. */
	case NotSupported = 'not-supported';

	/** Epistola did not answer. */
	case Unknown = 'unknown';
}
