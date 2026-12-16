<?php

declare(strict_types=1);

namespace OCA\Epistola\Tests\Unit\Epistola;

use OCA\Epistola\Epistola\EpistolaUnavailable;
use OCA\Epistola\Epistola\HttpEpistolaApi;
use OCA\Epistola\Epistola\Model\JobState;
use PHPUnit\Framework\TestCase;

final class CollectStreamTest extends TestCase {
	private const META = '{"_meta":true,"hasMore":%s,"resultCount":%d,"lastSequence":%s,"partitions":{"total":64,"mine":[0],"hash":"murmur3"}}';

	private static function line(int $sequence, string $status = 'completed', ?string $correlationId = 'nc1.k1.x'): string {
		return json_encode([
			'sequence' => $sequence,
			'requestId' => "request-$sequence",
			'batchId' => null,
			'status' => $status,
			'documentId' => $status === 'completed' ? "document-$sequence" : null,
			'correlationId' => $correlationId,
			'registry' => 'exchange.epistola.app',
			'namespace' => 'epistola',
			'catalogKey' => 'epistola-demo',
			'templateKey' => 'simple-letter',
			'filename' => 'letter.pdf',
			'error' => $status === 'failed' ? 'Rendering failed' : null,
			'completedAt' => '2026-12-16T10:00:00Z',
		], JSON_THROW_ON_ERROR);
	}

	public function testAnEmptyFeedCapturedFromEpistolaParsesAsNoResults(): void {
		$batch = HttpEpistolaApi::parseCollectStream((string)file_get_contents(__DIR__ . '/../../fixtures/collect-empty.ndjson.gz'));
		$this->assertSame([], $batch->results);
		$this->assertFalse($batch->hasMore);
	}

	public function testResultsAreReadWithTheirDestinationAndDocument(): void {
		$body = self::line(11) . "\n" . self::line(12, 'failed') . "\n" . sprintf(self::META, 'true', 2, '12');
		$batch = HttpEpistolaApi::parseCollectStream($body);

		$this->assertTrue($batch->hasMore);
		$this->assertCount(2, $batch->results);
		$this->assertSame(11, $batch->results[0]->sequence);
		$this->assertSame(JobState::Completed, $batch->results[0]->state);
		$this->assertSame('document-11', $batch->results[0]->documentId);
		$this->assertSame('nc1.k1.x', $batch->results[0]->correlationId);
		$this->assertSame('epistola-demo', $batch->results[0]->catalog->catalogKey);
		$this->assertSame(JobState::Failed, $batch->results[1]->state);
		$this->assertSame('Rendering failed', $batch->results[1]->error);
	}

	public function testAGzipBodyTheHttpClientDidNotDecodeIsDecodedHere(): void {
		$body = gzencode(self::line(3) . "\n" . sprintf(self::META, 'false', 1, '3'));
		$this->assertCount(1, HttpEpistolaApi::parseCollectStream((string)$body)->results);
	}

	public function testResultsAreHandedOnInSequenceOrder(): void {
		$body = self::line(9) . "\n" . self::line(4) . "\n" . sprintf(self::META, 'false', 2, '9');
		$sequences = array_map(static fn ($r) => $r->sequence, HttpEpistolaApi::parseCollectStream($body)->results);
		$this->assertSame([4, 9], $sequences);
	}

	public function testAStreamCutOffBeforeItsMetaLineIsNotActedOn(): void {
		$this->expectException(EpistolaUnavailable::class);
		HttpEpistolaApi::parseCollectStream(self::line(1) . "\n");
	}

	public function testAStatusANewerServerAddsReadsAsUnknown(): void {
		$body = self::line(1, 'archived') . "\n" . sprintf(self::META, 'false', 1, '1');
		$this->assertSame(JobState::Unknown, HttpEpistolaApi::parseCollectStream($body)->results[0]->state);
	}
}
