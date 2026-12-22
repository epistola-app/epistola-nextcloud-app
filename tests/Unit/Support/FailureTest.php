<?php

declare(strict_types=1);

namespace OCA\Epistola\Tests\Unit\Support;

use OCA\Epistola\Collector\TransientFailure;
use OCA\Epistola\Epistola\EpistolaException;
use OCA\Epistola\Support\Failure;
use OCP\Files\NotPermittedException;
use PHPUnit\Framework\TestCase;

final class FailureTest extends TestCase {
	public function testItNamesEveryCauseButQuotesOnlyThisAppsMessages(): void {
		$path = new NotPermittedException('Could not create path "/alice/files/Letter to Bob.pdf"');
		$text = Failure::describe(new TransientFailure('Could not write', 0, $path));
		$this->assertStringContainsString('NotPermittedException at FailureTest.php:', $text);
		$this->assertStringNotContainsString('alice', $text);

		$this->assertStringContainsString('Not Found (HTTP 404)', Failure::describe(new EpistolaException(404, null, 'Not Found', null)));
	}
}
