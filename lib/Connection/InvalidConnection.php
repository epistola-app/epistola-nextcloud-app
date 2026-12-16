<?php

declare(strict_types=1);

namespace OCA\Epistola\Connection;

/** A connection's settings cannot be used. The message is safe to show an admin. */
final class InvalidConnection extends \InvalidArgumentException {
}
