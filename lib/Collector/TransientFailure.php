<?php

declare(strict_types=1);

namespace OCA\Epistola\Collector;

/**
 * A result could not be handled now but may be later: Epistola or the storage
 * failed. The collector stops the batch there and does not acknowledge it, so the
 * result is delivered again (ADR 0003).
 */
final class TransientFailure extends \RuntimeException {
}
