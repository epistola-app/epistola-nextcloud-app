<?php

declare(strict_types=1);

namespace OCA\Epistola\Tests\Unit\Epistola;

use OCA\Epistola\Epistola\HttpEpistolaApi;
use OCA\Epistola\Epistola\Model\Partitions;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class PartitionsTest extends TestCase {
	/** The partitions are the ones Epistola Suite 2.2.2 put these keys in. */
	#[TestWith(['79c6f8b16e4134a9-0', 21])]
	#[TestWith(['4ab7bc1c465165c8-0', 30])]
	#[TestWith(['ac9788489457d2a0-2', 46])]
	#[TestWith(['012cf6f87eb89558-0', 63])]
	#[TestWith(['9e14ba6f53dc6a31-0', 2])]
	public function testAKeyIsInThePartitionEpistolaPutsItIn(string $key, int $partition): void {
		$this->assertSame($partition, Partitions::partitionOf($key, 64));
	}

	public function testAKeyIsMadeForThisNode(): void {
		for ($i = 0; $i < 50; $i++) {
			$this->assertSame(17, Partitions::partitionOf((string)(new Partitions(64, [17], 'murmur3'))->routingKey(), 64));
		}
	}

	public function testNoKeyIsMadeWithoutAReasonOrWithAnUnknownHash(): void {
		$this->assertNull((new Partitions(4, [0, 1, 2, 3], 'murmur3'))->routingKey());
		$this->assertNull((new Partitions(4, [], 'murmur3'))->routingKey());
		$this->assertNull((new Partitions(4, [1], 'something-new'))->routingKey());
	}

	public function testTheFeedSaysWhichPartIsThisNodes(): void {
		$meta = '{"_meta":true,"hasMore":false,"resultCount":0,"lastSequence":null,"partitions":{"total":12,"mine":[0,3],"hash":"murmur3"}}';
		$this->assertEquals(new Partitions(12, [0, 3], 'murmur3'), HttpEpistolaApi::parseCollectStream($meta)->partitions);
		$this->assertNull(HttpEpistolaApi::parseCollectStream('{"_meta":true,"hasMore":false}')->partitions);
	}
}
