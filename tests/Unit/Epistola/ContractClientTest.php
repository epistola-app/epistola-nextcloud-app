<?php

declare(strict_types=1);

namespace OCA\Epistola\Tests\Unit\Epistola;

use PHPUnit\Framework\TestCase;

/** The copy of Epistola's client that scripts/contract_client.py makes (ADR 0014). */
final class ContractClientTest extends TestCase {
	public function testAllOfItLoadsUnderANamespaceOfThisApp(): void {
		$folder = dirname(__DIR__, 3) . '/lib/Vendor/Epistola/Client';
		$count = 0;
		foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS)) as $file) {
			if ($file->getExtension() !== 'php') {
				continue;
			}
			$this->assertDoesNotMatchRegularExpression('/(?<!Vendor\\\\)Epistola\\\\Client/', (string)file_get_contents($file->getPathname()), $file->getPathname());
			$name = 'OCA\Epistola\Vendor\Epistola\Client' . strtr(substr($file->getPathname(), strlen($folder), -4), '/', '\\');
			$this->assertTrue(class_exists($name) || interface_exists($name) || trait_exists($name), $name);
			$count++;
		}
		$this->assertGreaterThan(200, $count);
	}
}
