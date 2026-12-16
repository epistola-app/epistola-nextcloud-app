<?php

declare(strict_types=1);

namespace OCA\Epistola\Connection;

final class ConnectionNotFound extends \RuntimeException {
	public function __construct(
		public readonly string $connectionId,
	) {
		parent::__construct('No Epistola connection named ' . $connectionId);
	}
}
