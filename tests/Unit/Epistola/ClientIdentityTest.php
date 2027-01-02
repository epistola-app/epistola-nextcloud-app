<?php

declare(strict_types=1);

namespace OCA\Epistola\Tests\Unit\Epistola;

use OCA\Epistola\Epistola\ClientIdentity;
use OCA\Epistola\Vendor\Epistola\Client\Contract\ContractVersion;
use OCP\App\IAppManager;
use OCP\IConfig;
use OCP\ServerVersion;
use PHPUnit\Framework\TestCase;

final class ClientIdentityTest extends TestCase {
	public function testItNamesTheAppAndNextcloudAlsoBeforeARelease(): void {
		$apps = $this->createStub(IAppManager::class);
		$apps->method('getAppVersion')->willReturn('0.1.0-beta.1');
		$config = $this->createStub(IConfig::class);
		$config->method('getSystemValueString')->willReturn('oc12345');
		$server = $this->createStub(ServerVersion::class);
		$server->method('getVersionString')->willReturn('35.0.0 beta 1');
		$identity = new ClientIdentity($apps, $config, $server);

		$this->assertSame('epistola-contract/' . ContractVersion::VERSION . ' epistola-nextcloud/0.1.0-beta.1 nextcloud/35.0.0-beta-1', $identity->forNode()->userAgent);
		$this->assertMatchesRegularExpression('/^oc12345-[0-9a-f]{12}$/', $identity->forNode()->nodeId);
		$this->assertSame('other', $identity->forNode('other')->nodeId);
	}
}
