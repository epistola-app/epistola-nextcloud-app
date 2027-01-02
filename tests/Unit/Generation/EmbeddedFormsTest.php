<?php

declare(strict_types=1);

namespace OCA\Epistola\Tests\Unit\Generation;

use OCA\Epistola\Connection\Connection;
use OCA\Epistola\Connection\ConnectionRepository;
use OCA\Epistola\Connection\OrganisationDetails;
use OCA\Epistola\Epistola\EpistolaApiFactory;
use OCA\Epistola\Generation\EmbeddedForms;
use OCA\Epistola\Generation\FormEmbedding;
use OCA\Epistola\Tests\Support\FakeEpistola;
use OCA\Epistola\Tests\Support\InMemoryAppConfig;
use OCP\IURLGenerator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class EmbeddedFormsTest extends TestCase {
	private const FORM = 'https://forms.epistola.example/forms/x?authCode=secret';

	private FakeEpistola $epistola;
	private Connection $connection;
	private string $address = 'https://cloud.example.org/nextcloud/';

	protected function setUp(): void {
		$this->epistola = new FakeEpistola();
		$this->connection = new Connection('default', 'Demo', 'https://api.epistola.example/api', 'demo', 'epk', null, new OrganisationDetails());
	}

	private function forms(): EmbeddedForms {
		[$config] = InMemoryAppConfig::create($this);
		$connections = new ConnectionRepository($config);
		$connections->save($this->connection);
		$factory = $this->createStub(EpistolaApiFactory::class);
		$factory->method('forConnection')->willReturn($this->epistola);
		$urls = $this->createStub(IURLGenerator::class);
		$urls->method('getAbsoluteURL')->willReturnCallback(fn (): string => $this->address);
		return new EmbeddedForms($connections, $factory, $urls, new NullLogger());
	}

	public function testTheFormIsFramedFromWhereThePersonReachesEpistolaNotTheApi(): void {
		$this->epistola->formEmbedOrigins = ['https://other.example', 'https://cloud.example.org'];
		$this->assertSame('https://forms.epistola.example', $this->forms()->frameOrigin('default', self::FORM));
	}

	/** @return array<string, array{list<string>|null, FormEmbedding}> */
	public static function answers(): array {
		return [
			'an Epistola that does not say' => [null, FormEmbedding::NotSupported],
			'nobody yet' => [[], FormEmbedding::NotAllowed],
			'another address' => [['https://cloud.example.org.evil.example'], FormEmbedding::NotAllowed],
			'another scheme' => [['http://cloud.example.org'], FormEmbedding::NotAllowed],
			'another port' => [['https://cloud.example.org:8443'], FormEmbedding::NotAllowed],
			'this address' => [['https://cloud.example.org'], FormEmbedding::Allowed],
			'this address, written differently' => [['https://Cloud.Example.org:443/'], FormEmbedding::Allowed],
		];
	}

	/** @param list<string>|null $origins */
	#[DataProvider('answers')]
	public function testWhatEpistolaSaysDecides(?array $origins, FormEmbedding $expected): void {
		$this->epistola->formEmbedOrigins = $origins;
		$this->assertSame($expected, $this->forms()->embedding($this->connection));
		$this->assertSame($expected === FormEmbedding::Allowed, $this->forms()->frameOrigin('default', self::FORM) !== null);
	}

	public function testAnEpistolaThatDoesNotAnswerLeavesTheFormAPageOfItsOwn(): void {
		$this->epistola->unavailable = true;
		$this->assertSame(FormEmbedding::Unknown, $this->forms()->embedding($this->connection));
		$this->assertNull($this->forms()->frameOrigin('default', self::FORM));
	}

	public function testAPortIsPartOfTheAddress(): void {
		$this->address = 'http://localhost:8080/';
		$this->assertSame('http://localhost:8080', $this->forms()->ownOrigin());
	}

	public function testAnAddressThatCouldAddToTheSecurityPolicyIsNotFramed(): void {
		$this->epistola->formEmbedOrigins = ['https://cloud.example.org'];
		foreach (['https://a.example;script-src *', 'https://a.example *', 'https://user@a.example/', 'https://*/', 'javascript:alert(1)', '/forms/x', ''] as $url) {
			$this->assertNull($this->forms()->frameOrigin('default', $url), $url);
		}
	}

	public function testAConnectionThatSendsPeopleToEpistolaDoesNotAskIt(): void {
		$this->connection = new Connection('default', 'Demo', 'https://api.epistola.example/api', 'demo', 'epk', null, new OrganisationDetails(), formInNextcloud: false);
		$this->epistola->formEmbedOrigins = ['https://cloud.example.org'];
		$this->assertNull($this->forms()->frameOrigin('default', self::FORM));
		$this->assertSame(0, $this->epistola->pings);
	}

	public function testAnUnknownConnectionHasNoFormToFrame(): void {
		$this->epistola->formEmbedOrigins = ['https://cloud.example.org'];
		$this->assertNull($this->forms()->frameOrigin('nope', self::FORM));
	}
}
