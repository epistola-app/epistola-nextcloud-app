<?php

declare(strict_types=1);

namespace OCA\Epistola\Tests\Unit\Collector;

use OCA\Epistola\Collector\CollectorLock;
use OCA\Epistola\Collector\CollectorStatus;
use OCA\Epistola\Collector\Outcome;
use OCA\Epistola\Collector\Pause;
use OCA\Epistola\Collector\ResultCollector;
use OCA\Epistola\Collector\ResultHandler;
use OCA\Epistola\Collector\TransientFailure;
use OCA\Epistola\Connection\Connection;
use OCA\Epistola\Connection\OrganisationDetails;
use OCA\Epistola\Epistola\EpistolaApiFactory;
use OCA\Epistola\Epistola\Model\CollectedResult;
use OCA\Epistola\Tests\Support\FakeEpistola;
use OCA\Epistola\Tests\Support\InMemoryAppConfig;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IConfig;
use OCP\ITempManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class ResultCollectorTest extends TestCase {
	private FakeEpistola $epistola;
	private Connection $connection;
	/** @var array<int, list<Outcome|\Throwable>> what the handler does with each sequence, in turn */
	private array $script = [];
	/** @var list<int> */
	private array $handled = [];
	private int $now = 1_000_000;
	private CollectorStatus $status;
	private ResultCollector $collector;
	/** @var \Closure(Pause): ResultCollector */
	private \Closure $build;

	protected function setUp(): void {
		$this->epistola = new FakeEpistola();
		$this->connection = new Connection('default', 'Demo', 'https://epistola.example/api', 'demo', 'epk', null, new OrganisationDetails());

		$factory = $this->createStub(EpistolaApiFactory::class);
		$factory->method('forConnection')->willReturn($this->epistola);

		$handler = $this->createStub(ResultHandler::class);
		$handler->method('handle')->willReturnCallback(function (Connection $c, $api, CollectedResult $result): Outcome {
			$this->handled[] = $result->sequence;
			$this->script[$result->sequence] ??= [];
			$next = array_shift($this->script[$result->sequence]) ?? Outcome::Delivered;
			if ($next instanceof \Throwable) {
				throw $next;
			}
			return $next;
		});
		$handler->method('giveUp')->willReturn(Outcome::Reported);

		$time = $this->createStub(ITimeFactory::class);
		$time->method('getTime')->willReturnCallback(fn (): int => $this->now);
		$pause = $this->createStub(Pause::class);
		$pause->method('for')->willReturnCallback(function (float $seconds): void {
			$this->now += (int)ceil($seconds);
		});
		$temp = $this->createStub(ITempManager::class);
		$temp->method('getTempBaseDir')->willReturn(sys_get_temp_dir());

		[$config] = InMemoryAppConfig::create($this);
		$this->status = new CollectorStatus($config, $time);
		$this->build = fn (Pause $pause): ResultCollector => new ResultCollector($factory, $handler, new CollectorLock($temp, self::instance('a')), $this->status, $time, $pause, new NullLogger());
		$this->collector = ($this->build)($pause);
	}

	private static function instance(string $id): IConfig {
		$config = self::createStub(IConfig::class);
		$config->method('getSystemValueString')->willReturn($id);
		return $config;
	}

	private function feed(int ...$sequences): void {
		foreach ($sequences as $sequence) {
			$this->epistola->feed[] = FakeEpistola::result($sequence, 'nc1.k.x');
		}
	}

	public function testEveryHandledResultIsAcknowledgedBeforeTheRunEnds(): void {
		$this->feed(1, 2, 3);
		$report = $this->collector->run([$this->connection], 0);

		$this->assertSame([1, 2, 3], $this->handled);
		$this->assertSame(3, $this->epistola->cursor);
		$this->assertSame(3, $report->total('default', Outcome::Delivered));
	}

	public function testAResultThatIsNotOursIsAcknowledgedSoItDoesNotComeBack(): void {
		$this->feed(1);
		$this->script[1] = [Outcome::NotOurs];
		$this->collector->run([$this->connection], 0);
		$this->assertSame(1, $this->epistola->cursor);
	}

	public function testAFailingResultStopsTheAcknowledgementBeforeIt(): void {
		$this->feed(1, 2, 3);
		$this->script[2] = [new TransientFailure('storage down')];
		$report = $this->collector->run([$this->connection], 0);

		$this->assertSame([1, 2], $this->handled);
		$this->assertSame(1, $this->epistola->cursor);
		$this->assertArrayHasKey('default', $report->errors);
	}

	public function testTheFailingResultIsTriedAgainOnTheNextRun(): void {
		$this->feed(1, 2);
		$this->script[2] = [new TransientFailure('storage down'), Outcome::Delivered];
		$this->collector->run([$this->connection], 0);
		$this->collector->run([$this->connection], 0);

		$this->assertSame([1, 2, 2], $this->handled);
		$this->assertSame(2, $this->epistola->cursor);
		$this->assertNull($this->status->get('default')['failing']);
	}

	public function testAResultThatKeepsFailingIsGivenUpSoTheRestAreDelivered(): void {
		$this->feed(1, 2);
		$this->script[1] = array_fill(0, ResultCollector::MAX_ATTEMPTS, new TransientFailure('corrupt'));
		for ($run = 0; $run < ResultCollector::MAX_ATTEMPTS; $run++) {
			$this->collector->run([$this->connection], 0);
		}
		$this->assertSame(2, $this->epistola->cursor);
		$this->assertSame(array_merge(array_fill(0, ResultCollector::MAX_ATTEMPTS, 1), [2]), $this->handled);
	}

	public function testAFullBatchIsFollowedAtOnceByTheNext(): void {
		$this->feed(...range(1, ResultCollector::BATCH_SIZE + 5));
		$this->collector->run([$this->connection], 0);
		$this->assertSame(ResultCollector::BATCH_SIZE + 5, $this->epistola->cursor);
		$this->assertSame(1_000_000, $this->now, 'no pause while results are waiting');
	}

	public function testAResultArrivingWhileListeningIsDelivered(): void {
		$pausesBeforeArrival = 2;
		$pause = $this->createStub(Pause::class);
		$pause->method('for')->willReturnCallback(function (float $seconds) use (&$pausesBeforeArrival): void {
			$this->now += (int)ceil($seconds);
			if (--$pausesBeforeArrival === 0) {
				$this->feed(7);
			}
		});
		$collector = ($this->build)($pause);

		$collector->run([$this->connection], 60);
		$this->assertSame([7], $this->handled);
		$this->assertSame(7, $this->epistola->cursor);
	}

	public function testListeningStopsAtTheMaximumRuntime(): void {
		$this->collector->run([$this->connection], 30);
		$this->assertGreaterThanOrEqual(1_000_030, $this->now);
		$this->assertLessThan(1_000_030 + 10, $this->now);
	}

	public function testAnUnreachableEpistolaIsReportedAndEndsTheRunForThatConnection(): void {
		$this->epistola->unavailable = true;
		$report = $this->collector->run([$this->connection], 60);

		$this->assertSame('Epistola could not be reached.', $report->errors['default']);
		$this->assertSame('Epistola could not be reached.', $this->status->get('default')['lastError']);
		$this->assertSame(1_000_000, $this->now);
	}

	public function testASecondCollectorForTheSameConnectionStandsAside(): void {
		$temp = $this->createStub(ITempManager::class);
		$temp->method('getTempBaseDir')->willReturn(sys_get_temp_dir());
		$first = new CollectorLock($temp, self::instance('a'));
		$this->assertTrue($first->acquire('default'));
		try {
			$this->feed(1);
			$report = $this->collector->run([$this->connection], 0);
			$this->assertArrayHasKey('default', $report->skipped);
			$this->assertSame([], $this->handled);
		} finally {
			$first->release('default');
		}
	}

	public function testAnUnexpectedErrorIsAlsoGivenUpSoItNeverBlocksTheRest(): void {
		$this->feed(1, 2);
		$this->script[1] = array_fill(0, ResultCollector::MAX_ATTEMPTS, new \TypeError('a bug in a storage app'));
		for ($run = 0; $run < ResultCollector::MAX_ATTEMPTS; $run++) {
			$this->collector->run([$this->connection], 0);
		}
		$this->assertSame(2, $this->epistola->cursor);
	}

	public function testAnAcknowledgementIsSentOnce(): void {
		$this->feed(1);
		$this->collector->run([$this->connection], 30);

		$this->assertGreaterThan(3, count($this->epistola->acknowledgements));
		$this->assertSame([1], array_values(array_filter($this->epistola->acknowledgements, is_int(...))));
	}

	public function testAResultOfAPartitionTakenOverIsDeliveredThoughItsSequenceIsLower(): void {
		$this->feed(100);
		$takenOver = false;
		$pause = $this->createStub(Pause::class);
		$pause->method('for')->willReturnCallback(function (float $seconds) use (&$takenOver): void {
			$this->now += (int)ceil($seconds);
			if (!$takenOver) {
				// Another node stopped: its partition, with its own cursor, comes here.
				$takenOver = true;
				$this->epistola->cursor = 0;
				$this->epistola->feed = [];
				$this->feed(50);
			}
		});
		(($this->build)($pause))->run([$this->connection], 30);

		$this->assertSame([100, 50], $this->handled);
		$this->assertSame(50, $this->epistola->cursor);
	}

	public function testTwoNextcloudsOnOneHostDoNotShareALock(): void {
		$temp = $this->createStub(ITempManager::class);
		$temp->method('getTempBaseDir')->willReturn(sys_get_temp_dir());
		$first = new CollectorLock($temp, self::instance('a'));
		$second = new CollectorLock($temp, self::instance('b'));
		try {
			$this->assertTrue($first->acquire('default'));
			$this->assertTrue($second->acquire('default'));
		} finally {
			$first->release('default');
			$second->release('default');
		}
	}
}
