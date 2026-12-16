<?php

declare(strict_types=1);

namespace OCA\Epistola\Tests\Support;

use Psr\Log\AbstractLogger;

final class RecordingLogger extends AbstractLogger {
	/** @var list<array{level: mixed, message: string, context: array<mixed>}> */
	public array $records = [];

	public function log($level, \Stringable|string $message, array $context = []): void {
		$this->records[] = ['level' => $level, 'message' => (string)$message, 'context' => $context];
	}

	/** Everything logged, context included, as one string to search. */
	public function text(): string {
		return implode("\n", array_map(static fn (array $r): string => $r['message'] . ' ' . json_encode(array_map(
			static fn (mixed $v): mixed => $v instanceof \Throwable ? $v->getMessage() : $v,
			$r['context'],
		)), $this->records));
	}
}
