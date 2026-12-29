<?php

declare(strict_types=1);

namespace OCA\Epistola\Tests\Unit\BackgroundJob;

use OCA\Epistola\BackgroundJob\CollectDocuments;
use OCA\Epistola\Collector\CollectorReport;
use OCA\Epistola\Collector\ResultCollector;
use OCA\Epistola\Connection\Connection;
use OCA\Epistola\Connection\ConnectionRepository;
use OCA\Epistola\Connection\OrganisationDetails;
use OCA\Epistola\Tests\Support\InMemoryAppConfig;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\TestCase;

final class CollectDocumentsTest extends TestCase {
	/** @var list<array{list<string>, int}> the connections and runtime of every collector run */
	private array $runs = [];
	private ConnectionRepository $connections;
	private CollectDocuments $job;

	protected function setUp(): void {
		[$config] = InMemoryAppConfig::create($this);
		$this->connections = new ConnectionRepository($config);
		$collector = $this->createStub(ResultCollector::class);
		$collector->method('run')->willReturnCallback(function (array $connections, int $maxRuntime): CollectorReport {
			$this->runs[] = [array_map(static fn (Connection $c): string => $c->id, $connections), $maxRuntime];
			return new CollectorReport();
		});
		$this->job = new CollectDocuments($this->createStub(ITimeFactory::class), $this->connections, $collector);
	}

	private function configure(string $key): void {
		$this->connections->save(new Connection('default', 'Demo', 'https://epistola.example/api', 'demo', $key, null, new OrganisationDetails()));
	}

	/** @return list<array{list<string>, int}> */
	private function runJob(): array {
		(new \ReflectionMethod($this->job, 'run'))->invoke($this->job, null);
		return $this->runs;
	}

	public function testItDoesNothingUntilAConnectionIsComplete(): void {
		$this->assertSame([], $this->runJob());
		$this->configure('');
		$this->assertSame([], $this->runJob());
	}

	public function testItDeliversWhatIsWaitingAndNeverKeepsCronBusyListening(): void {
		$this->configure('epk');
		$this->assertSame([[['default'], 0]], $this->runJob());
	}

	public function testItRunsOnEveryCronAndNeverTwiceAtOnce(): void {
		$this->assertLessThan(5 * 60, $this->job->getInterval() + 30);
		$this->assertFalse($this->job->getAllowParallelRuns());
	}
}
