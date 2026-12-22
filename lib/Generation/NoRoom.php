<?php

declare(strict_types=1);

namespace OCA\Epistola\Generation;

/** The folder's storage is full, so a finished document could not be saved there. */
final class NoRoom extends \RuntimeException {
}
