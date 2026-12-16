<?php

declare(strict_types=1);

namespace OCA\Epistola\Generation;

/**
 * No such job, or not this user's. One answer for both, so a request id cannot be
 * used to learn that someone else's job exists.
 */
final class JobNotFound extends \RuntimeException {
}
