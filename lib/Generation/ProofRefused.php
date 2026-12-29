<?php

declare(strict_types=1);

namespace OCA\Epistola\Generation;

/** The page's proof has expired or is not its user's; it has to ask again. */
final class ProofRefused extends \RuntimeException {
}
