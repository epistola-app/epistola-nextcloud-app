<?php

declare(strict_types=1);

namespace OCA\Epistola\Tests\Unit\Support;

use OCA\Epistola\Collector\Pause;
use OCA\Epistola\Storage\DocumentTagger;
use OCA\Epistola\Tests\Support\FakeDatabase;
use OCP\DB\Exception;
use OCP\Files\File;
use OCP\SystemTag\ISystemTag;
use OCP\SystemTag\ISystemTagManager;
use OCP\SystemTag\ISystemTagObjectMapper;
use PHPUnit\Framework\TestCase;

final class BusyDatabaseTest extends TestCase {
	private int $pauses = 0;
	private int $calls = 0;
	private FakeDatabase $database;

	protected function setUp(): void {
		$pause = $this->createStub(Pause::class);
		$pause->method('for')->willReturnCallback(function (): void {
			$this->pauses++;
		});
		$this->database = new FakeDatabase($pause);
	}

	private static function failure(int $reason): Exception {
		return new class($reason) extends Exception {
			public function __construct(
				private readonly int $reason,
			) {
				parent::__construct('database');
			}

			#[\Override]
			public function getReason(): int {
				return $this->reason;
			}
		};
	}

	public function testTaggingThatMetABusyDatabaseIsDoneAgainWithNothingLeftOpen(): void {
		$tag = $this->createStub(ISystemTag::class);
		$tag->method('getId')->willReturn('7');
		$tags = $this->createStub(ISystemTagManager::class);
		$tags->method('getTag')->willReturn($tag);
		$openAtStart = [];
		$mapper = $this->createStub(ISystemTagObjectMapper::class);
		$mapper->method('assignTags')->willReturnCallback(function () use (&$openAtStart): void {
			// As Nextcloud does it: begin, and no roll back when a statement fails.
			$openAtStart[] = $this->database->open++;
			if (count($openAtStart) < 3) {
				throw self::failure(Exception::REASON_LOCK_WAIT_TIMEOUT);
			}
			$this->database->open--;
		});
		(new DocumentTagger($tags, $mapper, $this->database))->tag($this->createStub(File::class), 'demo', 'letter');

		$this->assertSame([0, 0, 0], $openAtStart);
		$this->assertSame(0, $this->database->open);
		$this->assertSame(2, $this->pauses);
	}

	public function testADatabaseThatStaysBusyIsGivenUpAndLeftClean(): void {
		try {
			$this->database->retry(function (): void {
				$this->calls++;
				$this->database->open += 2;
				throw new \RuntimeException('wrapped', 0, self::failure(Exception::REASON_DEADLOCK));
			});
			$this->fail('it should have thrown');
		} catch (\RuntimeException) {
		}
		$this->assertSame(6, $this->calls);
		$this->assertSame(0, $this->database->open);
	}

	public function testAnotherFailureIsNotRepeated(): void {
		$this->expectException(Exception::class);
		try {
			$this->database->retry(function (): void {
				$this->calls++;
				throw self::failure(Exception::REASON_SYNTAX_ERROR);
			});
		} finally {
			$this->assertSame(1, $this->calls);
		}
	}

	public function testATransactionOfTheCallerIsLeftAloneAndNothingRepeatedInIt(): void {
		$this->database->open = 1;
		try {
			$this->database->retry(function (): void {
				$this->calls++;
				throw self::failure(Exception::REASON_LOCK_WAIT_TIMEOUT);
			});
			$this->fail('it should have thrown');
		} catch (Exception) {
		}
		$this->assertSame(1, $this->database->open);
		$this->assertSame(1, $this->calls);
	}
}
