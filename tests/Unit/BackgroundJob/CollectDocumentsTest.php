<?php

declare(strict_types=1);

namespace OCA\Epistola\Tests\Unit\BackgroundJob;

use OCA\Epistola\BackgroundJob\CollectDocuments;
use OCA\Epistola\Collector\CollectorReport;
use OCA\Epistola\Collector\CollectorStatus;
use OCA\Epistola\Collector\ResultCollector;
use OCA\Epistola\Connection\Connection;
use OCA\Epistola\Connection\ConnectionRepository;
use OCA\Epistola\Connection\OrganisationDetails;
use OCA\Epistola\Tests\Support\InMemoryAppConfig;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;

final class CollectDocumentsTest extends TestCase {
	private int $now = 1_000_000;
	/** @var list<array{list<string>, int}> the connections and runtime of every collector run */
	private array $runs = [];
	private IAppConfig $config;
	private CollectorStatus $status;
	private CollectDocuments $job;

	protected function setUp(): void {
		[$this->config] = InMemoryAppConfig::create($this);
		$time = $this->createStub(ITimeFactory::class);
		$time->method('getTime')->willReturnCallback(fn (): int => $this->now);
		$this->status = new CollectorStatus($this->config, $time);
		$collector = $this->createStub(ResultCollector::class);
		$collector->method('run')->willReturnCallback(function (array $connections, int $maxRuntime): CollectorReport {
			$this->runs[] = [array_map(static fn (Connection $c): string => $c->id, $connections), $maxRuntime];
			return new CollectorReport();
		});
		$this->job = new CollectDocuments($time, new ConnectionRepository($this->config), $collector, $this->status, $this->config);
	}

	private function configure(string $mode = 'cron', string $key = 'epk'): void {
		$this->config->setValueString('core', 'backgroundjobs_mode', $mode);
		(new ConnectionRepository($this->config))->save(new Connection('default', 'Demo', 'https://epistola.example/api', 'demo', $key, null, new OrganisationDetails()));
	}

	/** @return list<array{list<string>, int}> */
	private function runJob(): array {
		$this->runs = [];
		(new \ReflectionMethod($this->job, 'run'))->invoke($this->job, null);
		return $this->runs;
	}

	public function testItDoesNothingUntilAConnectionIsComplete(): void {
		$this->assertSame([], $this->runJob());
		$this->configure(key: '');
		$this->assertSame([], $this->runJob());
	}

	public function testItDeliversWhatIsWaitingAndStops(): void {
		$this->configure();
		$this->assertSame([[['default'], 0]], $this->runJob());
	}

	public function testItGoesOnListeningWhilePeopleAreCreatingDocuments(): void {
		$this->configure();
		$this->status->documentStarted('default');
		$this->now += CollectDocuments::ACTIVE_SECONDS;
		$this->assertSame([[['default'], CollectDocuments::LISTEN_SECONDS]], $this->runJob());
		$this->now++;
		$this->assertSame([[['default'], 0]], $this->runJob());
	}

	public function testItNeverListensInsideSomeonesPageRequest(): void {
		foreach (['ajax', 'webcron'] as $mode) {
			$this->configure($mode);
			$this->status->documentStarted('default');
			$this->assertSame([[['default'], 0]], $this->runJob());
		}
	}

	public function testItRunsOnEveryCronAndNeverTwiceAtOnce(): void {
		$this->assertLessThan(5 * 60, $this->job->getInterval() + 30);
		$this->assertFalse($this->job->getAllowParallelRuns());
		$this->assertLessThan(5 * 60, CollectDocuments::LISTEN_SECONDS);
	}
}
