<?php

declare(strict_types=1);

namespace OCA\Epistola\Tests\Unit\Connection;

use OCA\Epistola\Connection\Connection;
use OCA\Epistola\Connection\ConnectionNotFound;
use OCA\Epistola\Connection\ConnectionRepository;
use OCA\Epistola\Connection\InvalidConnection;
use OCA\Epistola\Connection\OrganisationDetails;
use OCA\Epistola\Tests\Support\InMemoryAppConfig;
use PHPUnit\Framework\TestCase;

final class ConnectionRepositoryTest extends TestCase {
	private static function connection(string $id = 'default', string $key = 'epk_secret'): Connection {
		return new Connection($id, 'Gemeente', 'https://epistola.example/api', 'acme', $key, 'production', new OrganisationDetails('Gemeente Voorbeeld'));
	}

	public function testASavedConnectionIsReadBackWithItsKey(): void {
		[$config] = InMemoryAppConfig::create($this);
		$repository = new ConnectionRepository($config);
		$repository->save(self::connection());

		$read = $repository->get('default');
		$this->assertSame('epk_secret', $read->apiKey());
		$this->assertSame('production', $read->environment);
		$this->assertSame('Gemeente Voorbeeld', $read->organisation->name);
	}

	public function testTheKeyIsKeptOutOfTheConnectionListAndStoredSensitive(): void {
		[$config, $store] = InMemoryAppConfig::create($this);
		(new ConnectionRepository($config))->save(self::connection());

		$this->assertStringNotContainsString('epk_secret', json_encode($store->values['epistola/connections']));
		$this->assertTrue($store->sensitive['epistola/connection.default.api_key']);
	}

	public function testSavingWithoutAKeyKeepsTheStoredOne(): void {
		[$config] = InMemoryAppConfig::create($this);
		$repository = new ConnectionRepository($config);
		$repository->save(self::connection());
		$repository->save(self::connection(key: ''));
		$this->assertSame('epk_secret', $repository->get('default')->apiKey());
	}

	public function testSavingAgainReplacesRatherThanAdds(): void {
		[$config] = InMemoryAppConfig::create($this);
		$repository = new ConnectionRepository($config);
		$repository->save(self::connection());
		$repository->save(self::connection());
		$repository->save(self::connection('gemeente-b'));
		$this->assertCount(2, $repository->all());
	}

	public function testWhereTheFormOpensIsKept(): void {
		[$config] = InMemoryAppConfig::create($this);
		$repository = new ConnectionRepository($config);
		foreach ([false, true] as $inNextcloud) {
			$repository->save(new Connection('default', 'x', 'https://epistola.example/api', 'acme', '', null, new OrganisationDetails(), formInNextcloud: $inNextcloud));
			$this->assertSame($inNextcloud, $repository->get('default')->formInNextcloud);
		}
	}

	public function testAConnectionSavedBeforeThereWasAChoiceOpensTheFormInNextcloud(): void {
		[$config] = InMemoryAppConfig::create($this);
		$config->setValueArray('epistola', 'connections', [['id' => 'default', 'label' => 'x', 'baseUrl' => 'https://epistola.example/api', 'tenant' => 'acme']]);
		$this->assertTrue((new ConnectionRepository($config))->get('default')->formInNextcloud);
	}

	public function testAnUnknownConnectionIsReportedByName(): void {
		[$config] = InMemoryAppConfig::create($this);
		$this->expectException(ConnectionNotFound::class);
		(new ConnectionRepository($config))->get('nope');
	}

	public function testAConnectionIdTooLongToSealIsRefused(): void {
		$this->expectException(InvalidConnection::class);
		self::connection(str_repeat('a', 17));
	}

	public function testAConnectionWithoutAnAbsoluteUrlIsRefused(): void {
		$this->expectException(InvalidConnection::class);
		new Connection('default', 'x', 'epistola.example', 'acme', 'k', null, new OrganisationDetails());
	}

	public function testTheStoredKeyIsNotSentToAnotherServer(): void {
		[$config] = InMemoryAppConfig::create($this);
		$repository = new ConnectionRepository($config);
		$repository->save(self::connection());
		$at = static fn (string $url, string $key): Connection => new Connection('default', 'x', $url, 'acme', $key, null, new OrganisationDetails());

		// The same server, written differently or on another path, keeps it.
		$repository->save($at('https://EPISTOLA.example:443/other/api', ''));
		$this->assertSame('epk_secret', $repository->get('default')->apiKey());

		foreach (['https://evil.example/api', 'http://epistola.example/api', 'https://epistola.example:8443/api'] as $url) {
			try {
				$repository->save($at($url, ''));
				$this->fail("The key was kept for $url");
			} catch (InvalidConnection) {
				$this->assertStringStartsWith('https://EPISTOLA.example', $repository->get('default')->baseUrl);
			}
		}
		$this->assertSame('epk_new', $repository->save($at('https://evil.example/api', 'epk_new'))->apiKey());
	}
}
