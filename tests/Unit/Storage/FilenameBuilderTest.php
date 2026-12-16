<?php

declare(strict_types=1);

namespace OCA\Epistola\Tests\Unit\Storage;

use OCA\Epistola\Storage\FilenameBuilder;
use PHPUnit\Framework\TestCase;

final class FilenameBuilderTest extends TestCase {
	public function testTheRequestedNameReadsAsTemplateRecipientAndDate(): void {
		$this->assertSame('Simple letter - Bob de Vries - 2026-12-16.pdf', FilenameBuilder::forRequest('Simple letter', 'Bob de Vries', new \DateTimeImmutable('2026-12-16')));
	}

	public function testWithoutARecipientTheNameLeavesItOut(): void {
		$this->assertSame('Simple letter - 2026-12-16.pdf', FilenameBuilder::forRequest('Simple letter', null, new \DateTimeImmutable('2026-12-16')));
	}

	public function testTheWrittenNameCarriesTheStartOfTheRequestId(): void {
		$this->assertSame('Brief (0193a1b2).pdf', FilenameBuilder::forResult('Brief.pdf', '0193a1b2-c3d4-7e5f-8a9b-000000000001', 'simple-letter'));
	}

	public function testWithoutANameTheTemplateKeyIsUsed(): void {
		$this->assertSame('simple-letter (0193a1b2).pdf', FilenameBuilder::forResult(null, '0193a1b2-c3d4-7e5f-8a9b-000000000001', 'simple-letter'));
	}

	public function testAPathInARecipientNameCannotLeaveTheFolder(): void {
		$name = FilenameBuilder::forRequest('Brief', '../../etc/passwd', new \DateTimeImmutable('2026-12-16'));
		$this->assertStringNotContainsString('/', $name);
		$this->assertStringNotContainsString('\\', $name);
	}

	public function testANameOfOnlyDotsBecomesAnOrdinaryName(): void {
		$this->assertSame('document (0193a1b2).pdf', FilenameBuilder::forResult('...pdf', '0193a1b2-c3d4', 'x'));
	}

	public function testAVeryLongNameIsShortenedButKeepsItsRequestId(): void {
		$name = FilenameBuilder::forResult(str_repeat('a', 400) . '.pdf', '0193a1b2-c3d4-7e5f-8a9b-000000000001', 'x');
		$this->assertLessThan(250, strlen($name));
		$this->assertStringEndsWith(' (0193a1b2).pdf', $name);
	}
}
