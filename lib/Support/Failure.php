<?php

declare(strict_types=1);

namespace OCA\Epistola\Support;

use OCA\Epistola\Destination\CannotSeal;
use OCA\Epistola\Epistola\EpistolaException;
use OCA\Epistola\Epistola\EpistolaUnavailable;

/**
 * Describes an exception for the log.
 *
 * Never log the exception itself. Nextcloud writes the arguments of every call in
 * its trace, objects included, unless PHP is set to leave them out: that put the
 * API key, a sender's details and folder ids in nextcloud.log. A message is only
 * quoted when this app wrote it, because Nextcloud's own name paths, and so users.
 */
final class Failure {
	public static function describe(\Throwable $e): string {
		$parts = [];
		for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
			$ours = $cause instanceof EpistolaException || $cause instanceof EpistolaUnavailable || $cause instanceof CannotSeal;
			$parts[] = $cause::class . ' at ' . basename($cause->getFile()) . ':' . $cause->getLine() . ($ours ? ': ' . $cause->getMessage() : '');
		}
		return implode('; caused by ', $parts);
	}
}
