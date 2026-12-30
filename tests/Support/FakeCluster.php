<?php

declare(strict_types=1);

namespace OCA\Epistola\Tests\Support;

use OCA\Epistola\Epistola\EpistolaApi;
use OCA\Epistola\Epistola\Model\CollectedBatch;
use OCA\Epistola\Epistola\Model\CollectedResult;
use OCA\Epistola\Epistola\Model\Partitions;
use PHPUnit\Framework\TestCase;

/**
 * An Epistola that divides a feed over nodes as Suite 2.2.2 was seen to do: a node
 * is gone a minute after it last asked, its part goes to the others at once, and an
 * acknowledgement moves the cursor of every part the node has at that moment. So
 * it loses results, silently, for a client that is careless (epistola-suite#1610).
 */
final class FakeCluster {
	public const TOTAL = 64;
	private const IDLE_SECONDS = 60;

	/** @var array<int, array{result: CollectedResult, partition: int}> by sequence */
	public array $feed = [];
	/** @var array<int, int> by partition */
	private array $cursors = [];
	/** @var array<string, int> node => when it last asked */
	public array $seen = [];
	/** @var array<string, int> node => how often it asked */
	public array $asked = [];

	/** @param \Closure(): int $now */
	public function __construct(
		private readonly \Closure $now,
	) {
	}

	public function finish(int $sequence, string $routingKey): void {
		$this->feed[$sequence] = ['result' => FakeEpistola::result($sequence, 'nc1.k.x'), 'partition' => Partitions::partitionOf($routingKey, self::TOTAL)];
	}

	/** @return list<int> what no node will get any more */
	public function acknowledged(): array {
		return array_keys(array_filter($this->feed, fn (array $f, int $s): bool => $s <= ($this->cursors[$f['partition']] ?? 0), ARRAY_FILTER_USE_BOTH));
	}

	public function api(TestCase $test, string $node, \Closure $stub): EpistolaApi {
		$api = $stub(EpistolaApi::class);
		$api->method('collect')->willReturnCallback(fn (?int $ack, int $limit): CollectedBatch => $this->collect($node, $ack, $limit));
		return $api;
	}

	public function collect(string $node, ?int $acknowledgeUpTo, int $limit): CollectedBatch {
		$now = ($this->now)();
		$this->seen[$node] = $now;
		$this->asked[$node] = ($this->asked[$node] ?? 0) + 1;
		$mine = $this->partitions($node);
		foreach ($acknowledgeUpTo !== null ? $mine : [] as $partition) {
			$this->cursors[$partition] = max($this->cursors[$partition] ?? 0, $acknowledgeUpTo);
		}
		$waiting = [];
		foreach ($this->feed as $sequence => $f) {
			if (in_array($f['partition'], $mine, true) && $sequence > ($this->cursors[$f['partition']] ?? 0)) {
				$waiting[] = $f['result'];
			}
		}
		return new CollectedBatch(array_slice($waiting, 0, $limit), count($waiting) > $limit, new Partitions(self::TOTAL, $mine, 'murmur3'));
	}

	/** @return list<int> each partition belongs to the active node that scores highest on it, so one that leaves moves only its own */
	private function partitions(string $node): array {
		$active = array_keys(array_filter($this->seen, fn (int $at): bool => $at > ($this->now)() - self::IDLE_SECONDS));
		return array_values(array_filter(range(0, self::TOTAL - 1), static function (int $partition) use ($active, $node): bool {
			$scores = array_combine($active, array_map(static fn (string $n): string => hash('xxh32', "$n:$partition"), $active));
			arsort($scores);
			return array_key_first($scores) === $node;
		}));
	}
}
