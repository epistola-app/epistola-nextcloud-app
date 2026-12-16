<?php

declare(strict_types=1);

namespace OCA\Epistola\Tests\Unit\Destination;

use OCA\Epistola\Destination\CannotSeal;
use OCA\Epistola\Destination\Destination;
use OCA\Epistola\Destination\DestinationSealer;
use OCA\Epistola\Destination\SealingKeys;
use OCA\Epistola\Tests\Support\InMemoryAppConfig;
use OCP\Security\ISecureRandom;
use PHPUnit\Framework\TestCase;

final class DestinationSealerTest extends TestCase {
	private SealingKeys $keys;
	private DestinationSealer $sealer;
	private InMemoryAppConfig $store;

	protected function setUp(): void {
		[$config, $this->store] = InMemoryAppConfig::create($this);
		$random = $this->createStub(ISecureRandom::class);
		$counter = 0;
		$random->method('generate')->willReturnCallback(function () use (&$counter): string {
			return 'key' . (++$counter) . 'xx';
		});
		$this->keys = new SealingKeys($config, $random);
		$this->keys->ensureActive();
		$this->sealer = new DestinationSealer($this->keys);
	}

	public function testUnsealingASealedDestinationGivesItBack(): void {
		$destination = new Destination('default', 'alice', 42, null);
		$this->assertEquals($destination, $this->sealer->unseal($this->sealer->seal($destination)));
	}

	public function testABatchRowSurvivesSealing(): void {
		$destination = new Destination('gemeente-a', 'bob@example.org', 7, 1234);
		$this->assertEquals($destination, $this->sealer->unseal($this->sealer->seal($destination)));
	}

	public function testTheSealedValueDoesNotShowTheUserOrFolder(): void {
		$sealed = $this->sealer->seal(new Destination('default', 'alice.van.dijk', 987654, null));
		$this->assertStringNotContainsString('alice', $sealed);
		$this->assertStringNotContainsString('987654', $sealed);
		$this->assertStringStartsWith('nc1.', $sealed);
	}

	public function testSealingTheSameDestinationTwiceGivesDifferentValues(): void {
		$destination = new Destination('default', 'alice', 42, null);
		$this->assertNotSame($this->sealer->seal($destination), $this->sealer->seal($destination));
	}

	public function testTheLongestAllowedDestinationFitsTheContractLimit(): void {
		$destination = new Destination(str_repeat('c', 16), str_repeat('u', 64), PHP_INT_MAX, 999999);
		$sealed = $this->sealer->seal($destination);
		$this->assertLessThanOrEqual(DestinationSealer::MAX_LENGTH, strlen($sealed));
		$this->assertEquals($destination, $this->sealer->unseal($sealed));
	}

	public function testADestinationTooLongToSealIsRefusedRatherThanTruncated(): void {
		$this->expectException(CannotSeal::class);
		$this->sealer->seal(new Destination('default', str_repeat('u', 200), 1, null));
	}

	public function testAChangedCharacterMakesTheValueUnsealable(): void {
		$sealed = $this->sealer->seal(new Destination('default', 'alice', 42, null));
		$last = substr($sealed, -1);
		$tampered = substr($sealed, 0, -1) . ($last === 'A' ? 'B' : 'A');
		$this->assertNull($this->sealer->unseal($tampered));
	}

	public function testASealedValueMovedToAnotherKeyIdDoesNotUnseal(): void {
		$sealed = $this->sealer->seal(new Destination('default', 'alice', 42, null));
		$oldId = explode('.', $sealed)[1];
		$newId = $this->keys->rotate();
		$this->assertNull($this->sealer->unseal(str_replace(".$oldId.", ".$newId.", $sealed)));
	}

	public function testAValueSealedBeforeARotationStillUnseals(): void {
		$destination = new Destination('default', 'alice', 42, null);
		$sealed = $this->sealer->seal($destination);
		$this->keys->rotate();
		$this->assertEquals($destination, $this->sealer->unseal($sealed));
		$this->assertNotSame(explode('.', $sealed)[1], explode('.', $this->sealer->seal($destination))[1]);
	}

	/** @return iterable<string, array{0: ?string}> */
	public static function foreignCorrelationIds(): iterable {
		yield 'none' => [null];
		yield 'another system' => ['order-7890'];
		yield 'a bridge job' => ['stuf:0193-abc'];
		yield 'unknown key' => ['nc1.knope00.AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA'];
		yield 'not base64' => ['nc1.k000000.!!!'];
		yield 'too short' => ['nc1.k000000.AAAA'];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('foreignCorrelationIds')]
	public function testACorrelationIdThisNextcloudDidNotSealIsNotOurs(?string $correlationId): void {
		$this->assertNull($this->sealer->unseal($correlationId));
	}

	public function testTheSealingKeyIsStoredAsASensitiveValue(): void {
		$keyEntries = array_filter(array_keys($this->store->values), static fn (string $k): bool => str_contains($k, 'sealing.key.'));
		$this->assertNotEmpty($keyEntries);
		foreach ($keyEntries as $entry) {
			$this->assertTrue($this->store->sensitive[$entry]);
		}
	}

	public function testSealingWithoutAKeyFailsInsteadOfCreatingOne(): void {
		[$config] = InMemoryAppConfig::create($this);
		$sealer = new DestinationSealer(new SealingKeys($config, $this->createStub(ISecureRandom::class)));
		$this->expectException(CannotSeal::class);
		$sealer->seal(new Destination('default', 'alice', 42, null));
	}
}
