<?php

declare(strict_types=1);

namespace OCA\Epistola\Collector;

/** Waits between polls; a seam so tests do not. */
class Pause {
	public function for(float $seconds): void {
		if ($seconds > 0.0) {
			usleep((int)round($seconds * 1_000_000.0));
		}
	}
}
