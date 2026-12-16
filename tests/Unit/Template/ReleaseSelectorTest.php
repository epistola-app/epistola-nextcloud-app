<?php

declare(strict_types=1);

namespace OCA\Epistola\Tests\Unit\Template;

use OCA\Epistola\Epistola\Model\Template;
use OCA\Epistola\Epistola\Model\TemplateRelease;
use OCA\Epistola\Template\ReleaseSelector;
use PHPUnit\Framework\TestCase;

final class ReleaseSelectorTest extends TestCase {
	private static function template(TemplateRelease ...$releases): Template {
		return new Template('simple-letter', 'Simple letter', $releases);
	}

	public function testWithoutAnEnvironmentTheHighestReleaseIsRendered(): void {
		$selected = ReleaseSelector::select(self::template(
			new TemplateRelease('r-6-9', '6.9.0', false),
			new TemplateRelease('r-6-15', '6.15.0', false),
			new TemplateRelease('r-6-12', '6.12.0', false),
		), null);
		$this->assertSame('r-6-15', $selected?->releaseId);
	}

	public function testWithAnEnvironmentADraftDeployedThereIsRenderedLive(): void {
		$selected = ReleaseSelector::select(self::template(
			new TemplateRelease('r-6-15', '6.15.0', false),
			new TemplateRelease('draft', null, true),
		), 'staging');
		$this->assertSame('draft', $selected?->releaseId);
	}

	public function testWithoutAnEnvironmentADraftIsNeverRendered(): void {
		$this->assertNull(ReleaseSelector::select(self::template(new TemplateRelease('draft', null, true)), null));
	}

	public function testAReleasedReleaseIsAddressedByItsVersion(): void {
		$this->assertSame('6.15.0', (new TemplateRelease('01a27b78-2898-750e-bcc7-36d3b07cfb98', '6.15.0', false))->ref());
	}

	public function testADraftIsAddressedByItsId(): void {
		$this->assertSame('vgp3uauf', (new TemplateRelease('vgp3uauf', null, true))->ref());
	}

	public function testATemplateInNoReleaseIsNotOffered(): void {
		$this->assertNull(ReleaseSelector::select(self::template(), 'production'));
	}
}
