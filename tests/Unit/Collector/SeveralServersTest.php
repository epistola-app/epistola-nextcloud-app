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
use OCA\Epistola\Epistola\EpistolaApi;
use OCA\Epistola\Epistola\EpistolaApiFactory;
use OCA\Epistola\Epistola\Model\CollectedResult;
use OCA\Epistola\Tests\Support\FakeCluster;
use OCA\Epistola\Tests\Support\InMemoryAppConfig;
use OCA\Epistola\Tests\Support\InMemoryLease;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/** The servers of one Nextcloud as nodes of Epistola (ADR 0013). */
final class SeveralServersTest extends TestCase {
	private int $now = 1_000_000;
	private FakeCluster $epistola;
	/** @var \ArrayObject<string, array<string, mixed>> */
	private \ArrayObject $rows;
	private Connection $connection;
	/** @var array<int, string> sequence => the server that delivered it */
	private array $delivered = [];
	/** @var array<int, true> being handled at this moment */
	private array $busy = [];
	/** @var list<int> handled by two at the same moment */
	private array $doubled = [];
	/** @var ?\Closure(CollectedResult, string, InMemoryLease): void what happens while a result is handled */
	private ?\Closure $meanwhile = null;

	protected function setUp(): void {
		$this->epistola = new FakeCluster(fn (): int => $this->now);
		$this->rows = new \ArrayObject();
		$this->connection = new Connection('default', 'Demo', 'https://epistola.example/api', 'demo', 'epk', null, new OrganisationDetails(), false);
	}

	/** A process on a server: a request, or a run of the background job. */
	private function process(string $server): ResultCollector {
		static $number = 0;
		$lease = new InMemoryLease(fn (): int => $this->now, $this->rows, 'process-' . ++$number);
		$factory = $this->createStub(EpistolaApiFactory::class);
		$factory->method('forConnection')->willReturnCallback(fn (Connection $c, ?string $node = null): EpistolaApi => $this->epistola->api($this, $node ?? $server, $this->createStub(...)));
		$handler = $this->createStub(ResultHandler::class);
		$handler->method('handle')->willReturnCallback(function (Connection $c, EpistolaApi $api, CollectedResult $result) use ($server, $lease): Outcome {
			if (isset($this->busy[$result->sequence])) {
				$this->doubled[] = $result->sequence;
			}
			$this->busy[$result->sequence] = true;
			try {
				if ($this->meanwhile !== null) {
					($this->meanwhile)($result, $server, $lease);
				}
			} finally {
				unset($this->busy[$result->sequence]);
			}
			if (isset($this->delivered[$result->sequence])) {
				return Outcome::AlreadyDelivered;
			}
			$this->delivered[$result->sequence] = $server;
			return Outcome::Delivered;
		});
		$identity = $this->createStub(ClientIdentity::class);
		$identity->method('nodeId')->willReturn($server);
		$time = $this->createStub(ITimeFactory::class);
		$time->method('getTime')->willReturnCallback(fn (): int => $this->now);
		[$config] = InMemoryAppConfig::create($this);
		return new ResultCollector(new Servers($lease, $factory, $identity, $time), $handler, $lease, new CollectorStatus($config, $time), $time, $this->createStub(Pause::class), new NullLogger());
	}

	private function turn(string $server): void {
		$this->process($server)->turn($this->connection);
	}

	/** A document started on a server comes with the routing key that server chose. */
	private function finish(int $sequence, string $server): void {
		$partitions = (new InMemoryLease(fn (): int => $this->now, $this->rows))->partitions('default', $server);
		$this->epistola->finish($sequence, $partitions?->routingKey() ?? "request-$sequence");
	}

	private function bothServersTakePart(): void {
		foreach (['a', 'b', 'a', 'b'] as $server) {
			$this->turn($server);
			$this->now += 2;
		}
	}

	public function testEachServerDeliversWhatWasStartedOnIt(): void {
		$this->bothServersTakePart();
		foreach (range(1, 40) as $sequence) {
			$this->finish($sequence, $sequence % 2 === 0 ? 'a' : 'b');
		}
		$this->turn('a');
		$this->turn('b');
		ksort($this->delivered);
		$this->assertSame(array_map(static fn (int $s): string => $s % 2 === 0 ? 'a' : 'b', array_combine(range(1, 40), range(1, 40))), $this->delivered);
	}

	public function testOneServerAsksNoMoreThanBefore(): void {
		for ($second = 0; $second < 20; $second++) {
			$this->turn('a');
			$this->now++;
		}
		$this->assertSame(['a' => 10], $this->epistola->asked);
	}

	public function testBusyServersDoNotAskForEachOther(): void {
		$this->bothServersTakePart();
		$this->epistola->asked = [];
		for ($second = 0; $second < 20; $second++) {
			$this->turn('a');
			$this->turn('b');
			$this->now++;
		}
		$this->assertSame(['a' => 10, 'b' => 10], $this->epistola->asked);
	}

	public function testNobodyWaitsForAServerThatWentQuiet(): void {
		$this->bothServersTakePart();
		$this->finish(1, 'b');
		$since = $this->now;
		while ($this->delivered === [] && $this->now - $since < 100) {
			$this->now += 2;
			$this->turn('a');
		}
		$this->assertLessThanOrEqual(Servers::QUIET_SECONDS + 2, $this->now - $since);
	}

	public function testASlowDocumentLosesNoResultOfAQuietServer(): void {
		$this->bothServersTakePart();
		$this->finish(1, 'a');
		$this->meanwhile = function (): void {
			// Longer than Epistola waits for the other server, whose result comes in meanwhile.
			$this->finish(2, 'b');
			$this->finish(3, 'a');
			$this->meanwhile = null;
			$this->now += 100;
		};
		for ($turn = 0; $turn < 5; $turn++) {
			$this->turn('a');
			$this->now += 2;
		}
		$this->assertEqualsCanonicalizing([1, 2, 3], array_keys($this->delivered));
	}

	public function testAServerThatComesBackDoesNotGetWhatAnotherIsHandling(): void {
		$this->turn('a');
		foreach (range(1, 20) as $sequence) {
			$this->epistola->finish($sequence, "request-$sequence");
		}
		$this->now += 2;
		$this->meanwhile = function (CollectedResult $result, string $server): void {
			if ($server === 'a') {
				$this->turn('b');
			}
		};
		$this->turn('a');
		$this->assertSame([], $this->doubled);
		$this->assertSame(array_fill(1, 20, 'a'), $this->delivered);

		$this->now += 2;
		$this->turn('b');
		$this->assertArrayHasKey('b', $this->epistola->seen, 'and takes part once it is done');
	}

	/** @return iterable<string, array{int}> */
	public static function seeds(): iterable {
		foreach (range(1, 60) as $seed) {
			yield "seed $seed" => [$seed];
		}
	}

	/**
	 * Servers that ask whenever, at the same time, fall silent, get stuck and are
	 * killed: whatever Epistola counts as acknowledged was delivered.
	 */
	#[DataProvider('seeds')]
	public function testWhateverServersDoNothingIsLost(int $seed): void {
		$random = new \Random\Randomizer(new \Random\Engine\Mt19937($seed));
		$servers = ['a', 'b', 'c'];
		$sequence = 0;
		$depth = 0;
		$this->meanwhile = function (CollectedResult $result, string $server, InMemoryLease $lease) use ($random, $servers, &$sequence, &$depth): void {
			$this->now += $random->getInt(0, 9) === 0 ? $random->getInt(20, 110) : $random->getInt(0, 2);
			if ($sequence < 150 && $random->getInt(0, 2) === 0) {
				$this->finish(++$sequence, $servers[$random->getInt(0, 2)]);
			}
			if ($depth < 2 && $random->getInt(0, 1) === 0) {
				$depth++;
				$this->turn($servers[$random->getInt(0, 2)]);
				$depth--;
			}
			switch ($random->getInt(0, 24)) {
				case 0:
					$lease->dead = true;
					throw new \Error('killed');
				case 1:
					throw new TransientFailure('locked');
			}
		};
		for ($step = 0; $step < 150; $step++) {
			if ($random->getInt(0, 1) === 0) {
				$this->finish(++$sequence, $servers[$random->getInt(0, 2)]);
			}
			$this->turn($servers[$random->getInt(0, 9) < 7 ? 0 : $random->getInt(1, 2)]);
			$this->now += $random->getInt(0, 9) === 0 ? $random->getInt(20, 200) : $random->getInt(1, 5);
			$this->assertSame([], array_diff($this->epistola->acknowledged(), array_keys($this->delivered)), 'acknowledged, and nobody has it');
		}
		$this->assertSame([], $this->doubled, 'handled by two at once');

		$this->meanwhile = null;
		for ($step = 0; $step < 300 && count($this->delivered) < $sequence; $step++) {
			$this->turn('a');
			$this->now += 2;
		}
		$this->assertCount($sequence, $this->delivered);
	}
}
