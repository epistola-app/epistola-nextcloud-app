<?php

declare(strict_types=1);

namespace OCA\Epistola\Migration;

use OCA\Epistola\Destination\SealingKeys;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

/**
 * Creates the key destinations are sealed with, on install and upgrade, before
 * any request can need it. Never lazily: two requests racing to create it would
 * each seal with a key the other overwrote (ADR 0004).
 */
final class CreateSealingKey implements IRepairStep {
	public function __construct(
		private readonly SealingKeys $keys,
	) {
	}

	public function getName(): string {
		return 'Create the key Epistola destinations are sealed with';
	}

	public function run(IOutput $output): void {
		$this->keys->ensureActive();
	}
}
