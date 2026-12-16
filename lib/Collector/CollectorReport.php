<?php

declare(strict_types=1);

namespace OCA\Epistola\Collector;

/** What one collector run did, for the command's output and for tests. */
final class CollectorReport {
	/** @var array<string, array<string, int>> outcome counts per connection */
	public array $outcomes = [];
	/** @var array<string, string> connection id => why it was not collected */
	public array $skipped = [];
	/** @var array<string, string> connection id => the last error */
	public array $errors = [];

	public function count(string $connectionId, Outcome $outcome): void {
		$this->outcomes[$connectionId][$outcome->value] = ($this->outcomes[$connectionId][$outcome->value] ?? 0) + 1;
	}

	public function total(string $connectionId, Outcome $outcome): int {
		return $this->outcomes[$connectionId][$outcome->value] ?? 0;
	}
}
