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
		$this->assertSame('Brief (000000000001).pdf', FilenameBuilder::forResult('Brief.pdf', '0193a1b2-c3d4-7e5f-8a9b-000000000001', 'simple-letter'));
	}

	public function testWithoutANameTheTemplateKeyIsUsed(): void {
		$this->assertSame('simple-letter (000000000001).pdf', FilenameBuilder::forResult(null, '0193a1b2-c3d4-7e5f-8a9b-000000000001', 'simple-letter'));
	}

	public function testAPathInARecipientNameCannotLeaveTheFolder(): void {
		$name = FilenameBuilder::forRequest('Brief', '../../etc/passwd', new \DateTimeImmutable('2026-12-16'));
		$this->assertStringNotContainsString('/', $name);
		$this->assertStringNotContainsString('\\', $name);
	}

	public function testANameOfOnlyDotsBecomesAnOrdinaryName(): void {
		$this->assertSame('document (0193a1b2c3d4).pdf', FilenameBuilder::forResult('...pdf', '0193a1b2-c3d4', 'x'));
	}

	public function testAVeryLongNameIsShortenedButKeepsItsRequestId(): void {
		$name = FilenameBuilder::forResult(str_repeat('a', 400) . '.pdf', '0193a1b2-c3d4-7e5f-8a9b-000000000001', 'x');
		$this->assertLessThan(250, strlen($name));
		$this->assertStringEndsWith(' (000000000001).pdf', $name);
	}

	public function testTwoDocumentsOfTheSameMinuteAreToldApart(): void {
		// Two request ids as Epistola Suite 2.2.2 gave them, 17 seconds apart.
		$first = FilenameBuilder::forResult('Letter.pdf', '01a2c73d-15a5-7aeb-b891-589cd064d620', 'letter');
		$second = FilenameBuilder::forResult('Letter.pdf', '01a2c73d-5963-716c-8501-cbc32c450824', 'letter');
		$this->assertSame('Letter (589cd064d620).pdf', $first);
		$this->assertSame('Letter (cbc32c450824).pdf', $second);
	}
}
