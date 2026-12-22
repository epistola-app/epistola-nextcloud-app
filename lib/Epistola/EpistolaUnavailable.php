<?php

declare(strict_types=1);

namespace OCA\Epistola\Epistola;

/** Epistola could not be reached, or answered with something that is not the API. */
final class EpistolaUnavailable extends \RuntimeException {
	/**
	 * Takes no previous exception: the HTTP client's carries the request, its API
	 * key included, in its trace.
	 */
	public function __construct(
		string $message,
		/** Nextcloud refused to connect, by its rule on local addresses. */
		public readonly bool $localAddress = false,
	) {
		parent::__construct($message);
	}
}
