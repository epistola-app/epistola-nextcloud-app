<?php

declare(strict_types=1);

namespace OCA\Epistola\Epistola\Model;

enum InteractionTrigger: string {
	/** Every time, so the person reviews what was filled in. */
	case Always = 'always';

	/** Only when the data lacks a required field or holds an invalid value. */
	case Incomplete = 'incomplete';
}
