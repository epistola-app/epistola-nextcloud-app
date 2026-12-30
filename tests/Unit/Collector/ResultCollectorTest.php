<?php

declare(strict_types=1);

namespace OCA\Epistola\Tests\Unit\Collector;

use OCA\Epistola\Collector\CollectorStatus;
use OCA\Epistola\Collector\Outcome;
use OCA\Epistola\Collector\Pause;
use OCA\Epistola\Collector\ResultCollector;
use OCA\Epistola\Collector\ResultHandler;
use OCA\Epistola\Collector\Servers;
use OCA\Epistola\Collector\TransientFailure;
use OCA\Epistola\Connection\Connection;
use OCA\Epistola\Connection\OrganisationDetails;
use OCA\Epistola\Epistola\ClientIdentity;
use OCA\Epistola\Epistola\EpistolaApiFactory;
use OCA\Epistola\Epistola\Model\CollectedResult;
use OCA\Epistola\Tests\Support\FakeEpistola;
use OCA\Epistola\Tests\Support\InMemoryAppConfig;
use OCA\Epistola\Tests\Support\InMemoryLease;
use OCP\AppFramework\Utility\ITimeFactory;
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
	private InMemoryLease $lease;
	/** Seconds that handling one result takes. */
	private int $handlingTakes = 0;
	private ?int $loseLeaseAfter = null;
	/** @var list<array{ids: list<string>, cursor: int, held: bool}> */
	private array $deletions = [];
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
			$this->now += $this->handlingTakes;
			$this->lease->lost = $result->sequence === $this->loseLeaseAfter;
			$this->script[$result->sequence] ??= [];
			$next = array_shift($this->script[$result->sequence]) ?? Outcome::Delivered;
			if ($next instanceof \Throwable) {
				throw $next;
			}
			return $next;
		});
		$handler->method('giveUp')->willReturn(Outcome::Reported);
		$handler->method('deleteDelivered')->willReturnCallback(function ($api, array $ids): void {
			if ($ids !== []) {
				$this->deletions[] = ['ids' => $ids, 'cursor' => $this->epistola->cursor, 'held' => ($this->lease->rows['default server-1']['holder'] ?? null) !== null];
			}
		});

		$time = $this->createStub(ITimeFactory::class);
		$time->method('getTime')->willReturnCallback(fn (): int => $this->now);
		$pause = $this->createStub(Pause::class);
		$pause->method('for')->willReturnCallback(function (float $seconds): void {
			$this->now += (int)ceil($seconds);
		});
		$this->lease = new InMemoryLease(fn (): int => $this->now);

		$identity = $this->createStub(ClientIdentity::class);
		$identity->method('nodeId')->willReturn('server-1');
		[$config] = InMemoryAppConfig::create($this);
		$this->status = new CollectorStatus($config, $time);
		$this->build = fn (Pause $pause): ResultCollector => new ResultCollector(new Servers($this->lease, $factory, $identity, $time), $handler, $this->lease, $this->status, $time, $pause, new NullLogger());
		$this->collector = ($this->build)($pause);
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

	public function testAFailingResultHoldsUpItsOwnAcknowledgementAndNobodyElsesDocument(): void {
		$this->feed(1, 2, 3, 4);
		$this->script[2] = [new TransientFailure('storage down')];
		$report = $this->collector->run([$this->connection], 0);

		$this->assertSame([1, 2, 3, 4], $this->handled);
		$this->assertSame(1, $this->epistola->cursor);
		$this->assertArrayHasKey('default', $report->errors);
		$this->assertSame(['document-1'], $this->deletions[0]['ids'], 'the other copies stay until they are acknowledged');

		$this->now += 10;
		$this->feed(5);
		$this->collector->run([$this->connection], 0);
		$this->assertSame([1, 2, 3, 4, 5], $this->handled, 'nothing twice, and the failed one rests');

		$this->now += 30;
		$this->collector->run([$this->connection], 0);
		$this->assertSame([1, 2, 3, 4, 5, 2], $this->handled);
		$this->assertSame(5, $this->epistola->cursor);
		$this->assertSame(['document-2', 'document-3', 'document-4', 'document-5'], $this->deletions[1]['ids']);
		$this->assertTrue($this->lease->backlog('default', 'server-1')->isEmpty());
	}

	public function testAResultThatKeepsFailingIsGivenUpInTheEnd(): void {
		$this->feed(1, 2);
		$this->script[1] = array_fill(0, 500, new TransientFailure('corrupt'));
		$start = $this->now;
		while ($this->epistola->cursor === 0 && $this->now - $start < 5 * 60 * 60) {
			$this->collector->run([$this->connection], 0);
			$this->now += 60;
		}
		$this->assertSame(2, $this->epistola->cursor);
		$this->assertEqualsWithDelta(ResultCollector::GIVE_UP_SECONDS, $this->now - $start, 6 * 60);
		$this->assertSame(1, count(array_keys($this->handled, 2)), 'the one behind it was not held up');
	}

	public function testManyFailuresInARowEndTheTurn(): void {
		$this->feed(...range(1, 20));
		foreach (range(1, 20) as $sequence) {
			$this->script[$sequence] = [new TransientFailure('Epistola does not serve documents')];
		}
		$this->collector->turn($this->connection);
		$this->assertCount(ResultCollector::MAX_FAILURES_IN_A_ROW, $this->handled);
		$this->now += ResultCollector::PAUSE_AFTER_FAILURE_SECONDS - 1;
		$this->assertArrayHasKey('default', $this->collector->turn($this->connection)->skipped);
	}

	public function testMoreThanABatchPassesAFailingResult(): void {
		$count = 3 * ResultCollector::BATCH_SIZE;
		$this->feed(...range(1, $count));
		$this->script[1] = [new TransientFailure('locked')];
		$this->collector->run([$this->connection], 0);
		$this->assertSame(range(1, $count), $this->handled);
		$this->assertSame(0, $this->epistola->cursor);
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
		$this->lease->rows['default server-1'] = ['holder' => 'someone else', 'until' => $this->now + 60, 'seen' => 0, 'partitions' => null, 'backlog' => null];
		$this->feed(1);
		$this->assertArrayHasKey('default', $this->collector->run([$this->connection], 0)->skipped);
		$this->assertArrayHasKey('default', $this->collector->turn($this->connection)->skipped);
		$this->assertSame([], $this->handled);
		$this->assertSame([], $this->epistola->acknowledgements, 'Epistola is not asked');
	}

	public function testAnUnexpectedErrorDoesNotStopTheRestEither(): void {
		$this->feed(1, 2);
		$this->script[1] = [new \TypeError('a bug in a storage app')];
		$this->collector->run([$this->connection], 0);
		$this->assertSame([1, 2], $this->handled);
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

	public function testAShortOutageLosesNothingHoweverOftenPagesTry(): void {
		$this->feed(1);
		$this->script[1] = array_fill(0, 30, new TransientFailure('Epistola is restarting'));
		for ($second = 0; $second < 10 * 60; $second += 2) {
			$this->collector->turn($this->connection);
			$this->now += 2;
		}
		$this->assertSame(0, $this->epistola->cursor, 'not given up');
		$this->assertLessThanOrEqual(20, count($this->handled), 'and not tried every two seconds');

		$this->script[1] = [];
		$this->now += 60;
		$this->assertSame(1, $this->collector->turn($this->connection)->total('default', Outcome::Delivered));
	}

	public function testManyPagesMakeOneCheckEveryTwoSeconds(): void {
		for ($second = 0; $second < 20; $second++) {
			for ($page = 0; $page < 100; $page++) {
				$this->collector->turn($this->connection);
			}
			$this->now++;
		}
		$this->assertCount(10, $this->epistola->acknowledgements);
	}

	public function testATurnStopsInTimeAndTheNextOneGoesOn(): void {
		$this->feed(...range(1, 20));
		$this->handlingTakes = 1;
		$this->collector->turn($this->connection);
		$this->assertSame(range(1, ResultCollector::TURN_SECONDS), $this->handled);
		$this->assertSame(ResultCollector::TURN_SECONDS, $this->epistola->cursor);

		$this->now += ResultCollector::PAUSE_SECONDS;
		$this->collector->turn($this->connection);
		$this->assertSame(range(1, 20), $this->handled, 'each once');
	}

	public function testTheBackgroundJobNeedNotWaitForThePauseBetweenPages(): void {
		$this->collector->turn($this->connection);
		$this->feed(1);
		$this->assertArrayHasKey('default', $this->collector->turn($this->connection)->skipped);
		$this->assertSame(1, $this->collector->run([$this->connection], 0)->total('default', Outcome::Delivered));
	}

	public function testWhoLostTheLeaseStopsAndAcknowledgesNothing(): void {
		$this->feed(1, 2, 3);
		$this->loseLeaseAfter = 2;
		$this->collector->run([$this->connection], 0);

		$this->assertSame([1, 2], $this->handled);
		$this->assertSame(0, $this->epistola->cursor, 'the process that took over acknowledges');
	}

	public function testCopiesAreDeletedOnceAcknowledgedAndTheLeaseIsFree(): void {
		$this->feed(1, 2, 3, 4);
		$this->script[2] = [Outcome::Reported];
		$this->script[3] = [Outcome::AlreadyDelivered];
		$this->collector->turn($this->connection);

		$this->assertSame([['ids' => ['document-1', 'document-3', 'document-4'], 'cursor' => 4, 'held' => false]], $this->deletions, 'not the one its user did not get');
	}

	public function testACopyStaysUntilItsResultIsAcknowledged(): void {
		$this->feed(1, 2);
		$this->loseLeaseAfter = 1;
		$this->collector->turn($this->connection);
		$this->assertSame([], $this->deletions);
	}

	public function testListeningDeletesWhenNothingWaits(): void {
		$this->feed(1);
		$this->collector->run([$this->connection], 30);
		$this->assertSame([['ids' => ['document-1'], 'cursor' => 1, 'held' => true]], $this->deletions, 'once, and not only when it stops');
	}

	public function testAConnectionThatKeepsDocumentsDeletesNone(): void {
		$this->connection = new Connection('default', 'Demo', 'https://epistola.example/api', 'demo', 'epk', null, new OrganisationDetails(), false);
		$this->feed(1);
		$this->collector->turn($this->connection);
		$this->assertSame([], $this->deletions);
	}
}
