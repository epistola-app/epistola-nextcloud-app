<?php

declare(strict_types=1);

namespace OCA\Epistola\Tests\Unit\Template;

use OCA\Epistola\Connection\Connection;
use OCA\Epistola\Connection\ConnectionRepository;
use OCA\Epistola\Connection\OrganisationDetails;
use OCA\Epistola\Epistola\EpistolaApiFactory;
use OCA\Epistola\Epistola\Model\Catalog;
use OCA\Epistola\Epistola\Model\CatalogRef;
use OCA\Epistola\Epistola\Model\Template;
use OCA\Epistola\Epistola\Model\TemplateRelease;
use OCA\Epistola\Template\TemplateCatalogue;
use OCA\Epistola\Template\TemplateNotOffered;
use OCA\Epistola\Tests\Support\FakeEpistola;
use OCA\Epistola\Tests\Support\InMemoryAppConfig;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IUser;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class TemplateCatalogueTest extends TestCase {
	/** @var array<string, FakeEpistola> connection id => its Epistola */
	private array $epistolas = [];
	private ConnectionRepository $connections;
	/** @var array<string, mixed> */
	private array $cached = [];

	protected function setUp(): void {
		[$config] = InMemoryAppConfig::create($this);
		$this->connections = new ConnectionRepository($config);
		foreach (['default' => 'Gemeente', 'regio' => 'Regio'] as $id => $label) {
			$this->connections->save(new Connection($id, $label, "https://$id.example/api", $id, 'epk', null, new OrganisationDetails()));
			$epistola = new FakeEpistola();
			$ref = new CatalogRef('exchange.epistola.app', 'epistola', 'letters');
			$epistola->catalogs = [new Catalog($ref, 'Letters')];
			$epistola->templates[$ref->toString()] = [
				new Template('letter', 'Letter', [new TemplateRelease('r2', '2.0.0', false), new TemplateRelease('r1', '1.0.0', false)], 'A letter to a resident.'),
				new Template('draft-only', 'Draft only', [new TemplateRelease('d1', null, true)]),
			];
			$this->epistolas[$id] = $epistola;
		}
	}

	private function catalogue(): TemplateCatalogue {
		$factory = $this->createStub(EpistolaApiFactory::class);
		$factory->method('forConnection')->willReturnCallback(fn (Connection $c): FakeEpistola => $this->epistolas[$c->id]);
		$cache = $this->createStub(ICache::class);
		$cache->method('get')->willReturnCallback(fn (string $key): mixed => $this->cached[$key] ?? null);
		$cache->method('set')->willReturnCallback(function (string $key, mixed $value): bool {
			$this->cached[$key] = $value;
			return true;
		});
		$caches = $this->createStub(ICacheFactory::class);
		$caches->method('createDistributed')->willReturn($cache);
		return new TemplateCatalogue($this->connections, $factory, $caches, new NullLogger());
	}

	public function testEveryConnectionsTemplatesAreOfferedWithTheReleaseThatWillRender(): void {
		$templates = $this->catalogue()->forUser($this->createStub(IUser::class))['templates'];

		$this->assertSame(['default', 'regio'], array_map(static fn ($t) => $t->connectionId, $templates));
		$this->assertSame('2.0.0', $templates[0]->release);
	}

	public function testATemplatesDescriptionIsOfferedWithIt(): void {
		$templates = $this->catalogue()->forUser($this->createStub(IUser::class))['templates'];

		$this->assertSame('A letter to a resident.', $templates[0]->description);
		$this->assertSame('A letter to a resident.', $templates[0]->jsonSerialize()['description']);
	}

	public function testAListCachedBeforeTheChoiceChangedShapeIsNotRead(): void {
		$this->cached['default/'] = 'a:1:{i:0;s:13:"an old shape";}';
		$this->cached['regio/'] = 'a:1:{i:0;s:13:"an old shape";}';

		$templates = $this->catalogue()->forUser($this->createStub(IUser::class))['templates'];

		$this->assertSame('letter', $templates[0]->templateKey);
	}

	public function testATemplateWithNothingToRenderIsNotOffered(): void {
		$keys = array_map(static fn ($t) => $t->templateKey, $this->catalogue()->forUser($this->createStub(IUser::class))['templates']);
		$this->assertNotContains('draft-only', $keys);
	}

	public function testAConnectionThatCannotBeReadIsNamedAndTheOthersStillOffered(): void {
		$this->epistolas['regio']->unavailable = true;
		$result = $this->catalogue()->forUser($this->createStub(IUser::class));

		$this->assertSame(['Regio'], $result['unavailable']);
		$this->assertCount(1, $result['templates']);
	}

	public function testTemplatesAreReadFromEpistolaOnceWhileCached(): void {
		$catalogue = $this->catalogue();
		$catalogue->forUser($this->createStub(IUser::class));
		$catalogue->forUser($this->createStub(IUser::class));
		$this->assertSame(1, $this->epistolas['default']->catalogListings);
	}

	public function testATemplateIsResolvedOnlyThroughTheConnectionThatOffersIt(): void {
		$choice = $this->catalogue()->resolve($this->createStub(IUser::class), 'regio', new CatalogRef('exchange.epistola.app', 'epistola', 'letters'), 'letter');
		$this->assertSame('regio', $choice->connectionId);
	}

	public function testATemplateTheCatalogDoesNotHaveIsNotOffered(): void {
		$this->expectException(TemplateNotOffered::class);
		$this->catalogue()->resolve($this->createStub(IUser::class), 'default', new CatalogRef('exchange.epistola.app', 'epistola', 'letters'), 'draft-only');
	}

	public function testAnUnknownConnectionOffersNothing(): void {
		$this->expectException(TemplateNotOffered::class);
		$this->catalogue()->resolve($this->createStub(IUser::class), 'nope', new CatalogRef('a', 'b', 'c'), 'letter');
	}
}
