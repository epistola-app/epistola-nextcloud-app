<?php

declare(strict_types=1);

namespace OCA\Epistola\Destination;

/** The destination does not fit in a correlationId, or no sealing key exists. */
final class CannotSeal extends \RuntimeException {
}
