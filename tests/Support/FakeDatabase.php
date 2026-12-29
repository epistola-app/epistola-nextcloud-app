<?php

declare(strict_types=1);

namespace OCA\Epistola\Tests\Support;

use OCA\Epistola\Collector\Pause;
use OCA\Epistola\Support\BusyDatabase;

/** Counts open transactions; the real interface needs Doctrine to load. */
final class FakeDatabase extends BusyDatabase {
	public int $open = 0;

	public function __construct(Pause $pause = new Pause()) {
		$this->pause = $pause;
	}

	#[\Override]
	protected function inTransaction(): bool {
		return $this->open > 0;
	}

	#[\Override]
	protected function rollBack(): void {
		$this->open--;
	}
}
