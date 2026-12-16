<?php

declare(strict_types=1);

namespace OCA\Epistola\Tests\Unit\Context;

use OCA\Epistola\Connection\Connection;
use OCA\Epistola\Connection\OrganisationDetails;
use OCA\Epistola\Context\DataContractFilter;
use OCA\Epistola\Context\NextcloudContextBuilder;
use OCA\Epistola\Context\PostalAddress;
use OCP\Accounts\IAccount;
use OCP\Accounts\IAccountManager;
use OCP\Accounts\IAccountProperty;
use OCP\Accounts\PropertyDoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IUser;
use PHPUnit\Framework\TestCase;

final class NextcloudContextBuilderTest extends TestCase {
	private NextcloudContextBuilder $builder;
	private IUser $user;
	private Connection $connection;

	protected function setUp(): void {
		$profile = [
			IAccountManager::PROPERTY_DISPLAYNAME => 'Alice van Dijk',
			IAccountManager::PROPERTY_EMAIL => 'alice@gemeente.example',
			IAccountManager::PROPERTY_ROLE => 'Beleidsmedewerker',
		];
		$account = $this->createStub(IAccount::class);
		$account->method('getProperty')->willReturnCallback(function (string $name) use ($profile): IAccountProperty {
			if (!isset($profile[$name])) {
				throw new PropertyDoesNotExistException($name);
			}
			$property = $this->createStub(IAccountProperty::class);
			$property->method('getValue')->willReturn($profile[$name]);
			return $property;
		});
		$accounts = $this->createStub(IAccountManager::class);
		$accounts->method('getAccount')->willReturn($account);
		$time = $this->createStub(ITimeFactory::class);
		$time->method('getDateTime')->willReturn(new \DateTime('2026-12-16 10:00'));

		$this->builder = new NextcloudContextBuilder($accounts, $time, new DataContractFilter());
		$this->user = $this->createStub(IUser::class);
		$this->connection = new Connection('default', 'Demo', 'https://epistola.example/api', 'demo', 'epk', null, new OrganisationDetails('Gemeente Voorbeeld', city: 'Utrecht'));
	}

	private static function contract(string $template): array {
		return json_decode((string)file_get_contents(__DIR__ . "/../../fixtures/data-contracts/$template.json"), true, flags: JSON_THROW_ON_ERROR);
	}

	public function testTheSimpleLetterIsPrefilledWithSenderRecipientAndDate(): void {
		$recipient = new PostalAddress(name: 'Bob de Vries', address: 'Dorpsstraat 1', postalCode: '1234 AB', city: 'Utrecht', email: 'bob@example.org');
		$data = $this->builder->build($this->user, $this->connection, $recipient, 'Brieven', self::contract('simple-letter'));

		$this->assertSame(['name' => 'Alice van Dijk'], $data['sender']);
		$this->assertSame(['name' => 'Bob de Vries', 'address' => 'Dorpsstraat 1', 'city' => 'Utrecht'], $data['recipient']);
		$this->assertSame('2026-12-16', $data['date']);
		$this->assertArrayNotHasKey('organisation', $data);
		$this->assertArrayNotHasKey('file', $data);
	}

	public function testATemplateWithoutAContractGetsNothingAboutTheRecipient(): void {
		$recipient = new PostalAddress(name: 'Bob de Vries', email: 'bob@example.org');
		$data = $this->builder->build($this->user, $this->connection, $recipient, 'Brieven', []);

		$this->assertArrayNotHasKey('recipient', $data);
		$this->assertSame('Alice van Dijk', $data['sender']['name']);
		$this->assertSame('alice@gemeente.example', $data['sender']['email']);
		$this->assertSame(['name' => 'Gemeente Voorbeeld', 'city' => 'Utrecht'], $data['organisation']);
		$this->assertSame(['folder' => 'Brieven'], $data['file']);
	}

	public function testAProfileFieldTheUserNeverFilledInIsLeftOut(): void {
		$data = $this->builder->build($this->user, $this->connection, null, 'Brieven', []);
		$this->assertArrayNotHasKey('phone', $data['sender']);
		$this->assertArrayNotHasKey('address', $data['sender']);
	}
}
