<?php

declare(strict_types=1);

namespace OCA\Epistola\Generation;

enum GenerationMode {
	/** A person completes the document on Epistola's form (ADR 0007). */
	case Interactive;

	/** The data is complete; nobody is asked. Mail merge, automation, occ. */
	case Unattended;
}
