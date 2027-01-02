<?php

declare(strict_types=1);

namespace OCA\Epistola\Tests\Unit\Generation;

use OCA\Epistola\Connection\Connection;
use OCA\Epistola\Connection\ConnectionRepository;
use OCA\Epistola\Connection\OrganisationDetails;
use OCA\Epistola\Context\ContactDirectory;
use OCA\Epistola\Context\DataContractFilter;
use OCA\Epistola\Context\NextcloudContextBuilder;
use OCA\Epistola\Context\PostalAddress;
use OCA\Epistola\Destination\Destination;
use OCA\Epistola\Destination\DestinationSealer;
use OCA\Epistola\Destination\SealingKeys;
use OCA\Epistola\Epistola\ClientIdentity;
use OCA\Epistola\Epistola\EpistolaApiFactory;
use OCA\Epistola\Epistola\Model\CatalogRef;
use OCA\Epistola\Epistola\Model\InteractionTrigger;
use OCA\Epistola\Epistola\Model\Partitions;
use OCA\Epistola\Generation\DocumentStarter;
use OCA\Epistola\Generation\GenerationMode;
use OCA\Epistola\Generation\InvalidDestination;
use OCA\Epistola\Generation\JobProof;
use OCA\Epistola\Generation\JobProofs;
use OCA\Epistola\Generation\NoRoom;
use OCA\Epistola\Generation\StartDocument;
use OCA\Epistola\Storage\DocumentWriter;
use OCA\Epistola\Template\TemplateCatalogue;
use OCA\Epistola\Template\TemplateChoice;
use OCA\Epistola\Template\TemplateNotOffered;
use OCA\Epistola\Tests\Support\FakeEpistola;
use OCA\Epistola\Tests\Support\InMemoryAppConfig;
use OCA\Epistola\Tests\Support\InMemoryLease;
use OCP\Accounts\IAccount;
use OCP\Accounts\IAccountManager;
use OCP\Accounts\PropertyDoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\Folder;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\L10N\IFactory;
use OCP\Security\ISecureRandom;
use PHPUnit\Framework\TestCase;

final class DocumentStarterTest extends TestCase {
	private const CATALOG = 'exchange.epistola.app/epistola/epistola-demo';

	private FakeEpistola $epistola;
	private InMemoryLease $lease;
	private DestinationSealer $sealer;
	private ?Folder $folder;
	private bool $full = false;
	private string $language = 'nl_NL';
	private IUser $user;
	private ConnectionRepository $connections;
	/** @var list<JobProof> */
	private array $proven = [];

	protected function setUp(): void {
		$this->lease = new InMemoryLease(static fn (): int => 1_000_000);
		[$config] = InMemoryAppConfig::create($this);
		$random = $this->createStub(ISecureRandom::class);
		$random->method('generate')->willReturn('k123456');
		$keys = new SealingKeys($config, $random);
		$keys->ensureActive();
		$this->sealer = new DestinationSealer($keys);
		$this->epistola = new FakeEpistola();
		$this->epistola->dataContract = json_decode((string)file_get_contents(__DIR__ . '/../../fixtures/data-contracts/simple-letter.json'), true);

		$this->folder = $this->createStub(Folder::class);
		$this->folder->method('getId')->willReturn(85);
		$this->folder->method('getName')->willReturn('Brieven');

		$this->user = $this->createStub(IUser::class);
		$this->user->method('getUID')->willReturn('alice');
		$this->user->method('getDisplayName')->willReturn('Alice van Dijk');
		$this->connections = new ConnectionRepository($config);
		$this->connections->save(new Connection('default', 'Demo', 'https://epistola.example/api', 'demo', 'epk', 'staging', new OrganisationDetails()));
	}

	private function starter(): DocumentStarter {
		$catalogue = $this->createStub(TemplateCatalogue::class);
		$catalogue->method('resolve')->willReturnCallback(static function (IUser $u, string $connectionId, CatalogRef $catalog, string $templateKey): TemplateChoice {
			if ($connectionId !== 'default' || $templateKey !== 'simple-letter') {
				throw new TemplateNotOffered('no');
			}
			return new TemplateChoice('default', 'Demo', $catalog, 'Demo catalog', 'simple-letter', 'Simple Letter', '6.15.0', false, 'staging');
		});
		$factory = $this->createStub(EpistolaApiFactory::class);
		$factory->method('forConnection')->willReturn($this->epistola);

		$contacts = $this->createStub(ContactDirectory::class);
		$contacts->method('find')->willReturnCallback(static fn (string $id): ?PostalAddress => $id === '3:bob'
			? new PostalAddress(name: 'Bob de Vries', address: 'Dorpsstraat 1', city: 'Utrecht', email: 'bob@example.org')
			: null);

		$account = $this->createStub(IAccount::class);
		$account->method('getProperty')->willThrowException(new PropertyDoesNotExistException('x'));
		$accounts = $this->createStub(IAccountManager::class);
		$accounts->method('getAccount')->willReturn($account);
		$time = $this->createStub(ITimeFactory::class);
		$time->method('getDateTime')->willReturn(new \DateTime('2026-12-16 10:00'));

		$writer = $this->createStub(DocumentWriter::class);
		$writer->method('chosenFolder')->willReturnCallback(fn (IUser $u, int $id): ?Folder => $id === 85 ? $this->folder : null);

		$writer->method('isFull')->willReturnCallback(fn (): bool => $this->full);

		$urls = $this->createStub(IURLGenerator::class);
		$urls->method('linkToRouteAbsolute')->willReturnCallback(static fn (string $route, array $p): string => match ($route) {
			'epistola.page.returned' => "http://nc.example/apps/epistola/return/{$p['connectionId']}",
			'epistola.page.form' => "http://nc.example/apps/epistola/form/{$p['connectionId']}/{$p['requestId']}",
		});
		$l10n = $this->createStub(IFactory::class);
		$l10n->method('getUserLanguage')->willReturnCallback(fn (): string => $this->language);

		$proofs = $this->createStub(JobProofs::class);
		$proofs->method('issue')->willReturnCallback(function (IUser $user, JobProof $proof): string {
			$this->proven[] = $proof;
			return 'proof for ' . $user->getUID();
		});
		$identity = $this->createStub(ClientIdentity::class);
		$identity->method('nodeId')->willReturn('server-1');
		return new DocumentStarter(
			$this->connections, $catalogue, $factory, $contacts,
			new NextcloudContextBuilder($accounts, $time, new DataContractFilter()),
			$this->sealer, $writer, $urls, $l10n, $time, $proofs, $this->lease, $identity,
		);
	}

	public function testTheResultComesBackToTheServerThatAskedForIt(): void {
		$this->starter()->start($this->user, $this->command());
		$this->assertArrayNotHasKey('routingKey', $this->epistola->generated[0]->toArray(), 'one server gets everything anyway');

		$this->lease->seen('default', 'server-1', new Partitions(64, [3, 40], 'murmur3'));
		$this->starter()->start($this->user, $this->command());
		$this->assertContains(Partitions::partitionOf($this->epistola->generated[1]->toArray()['routingKey'], 64), [3, 40]);
	}

	private function command(GenerationMode $mode = GenerationMode::Interactive, int $folderId = 85, ?string $recipient = '3:bob', array $data = []): StartDocument {
		return new StartDocument('default', CatalogRef::fromString(self::CATALOG), 'simple-letter', $folderId, $recipient, $mode, $data);
	}

	public function testAnInteractiveStartSendsThePersonToThePageForTheForm(): void {
		$started = $this->starter()->start($this->user, $this->command());

		$this->assertSame('http://nc.example/apps/epistola/form/default/0193a1b2-0000-7000-8000-000000000001', $started->nextUrl);
		$request = $this->epistola->generated[0];
		$this->assertSame(InteractionTrigger::Always, $request->interaction?->trigger);
		$this->assertSame('http://nc.example/apps/epistola/return/default', $request->interaction->returnUrl);
		$this->assertSame('Simple Letter', $request->interaction->title);
	}

	public function testAConnectionCanSendThePersonToEpistolasOwnPage(): void {
		$this->connections->save(new Connection('default', 'Demo', 'https://epistola.example/api', 'demo', 'epk', 'staging', new OrganisationDetails(), formInNextcloud: false));
		$this->assertSame('https://epistola.example/form/abc', $this->starter()->start($this->user, $this->command())->nextUrl);
	}

	public function testTheDestinationTravelsSealedAndNamesUserConnectionAndFolder(): void {
		$this->starter()->start($this->user, $this->command());
		$request = $this->epistola->generated[0];

		$this->assertEquals(new Destination('default', 'alice', 85), $this->sealer->unseal($request->correlationId));
		$this->assertStringNotContainsString('alice', $request->correlationId);
		$this->assertStringNotContainsString('alice', $request->interaction?->returnUrl ?? '');
	}

	public function testTheDataContractOfTheReleaseThatWillRenderIsRead(): void {
		$this->starter()->start($this->user, $this->command());
		$this->assertSame('6.15.0', $this->epistola->dataContractsRead[0]['release']);
		$this->assertSame('staging', $this->epistola->generated[0]->environment);
	}

	public function testTheRecipientIsPrefilledOnlyWithWhatTheTemplateAsksFor(): void {
		$this->starter()->start($this->user, $this->command());
		$this->assertSame(['name' => 'Bob de Vries', 'address' => 'Dorpsstraat 1', 'city' => 'Utrecht'], $this->epistola->generated[0]->data['recipient']);
	}

	public function testFieldsGivenByTheCallerWinOverThePrefill(): void {
		$this->starter()->start($this->user, $this->command(data: ['date' => '2027-01-04', 'subject' => 'Besluit']));
		$data = $this->epistola->generated[0]->data;
		$this->assertSame('2027-01-04', $data['date']);
		$this->assertSame('Besluit', $data['subject']);
	}

	public function testTheFilenameReadsAsTemplateRecipientAndDate(): void {
		$this->starter()->start($this->user, $this->command());
		$this->assertSame('Simple Letter - Bob de Vries - 2026-12-16.pdf', $this->epistola->generated[0]->filename);
	}

	public function testTheFormIsInTheUsersLanguageAsABcp47Tag(): void {
		$this->starter()->start($this->user, $this->command());
		$this->assertSame('nl-NL', $this->epistola->generated[0]->interaction?->locale);
	}

	public function testALanguageEpistolaCannotTakeIsLeftOut(): void {
		$this->language = 'x';
		$this->starter()->start($this->user, $this->command());
		$this->assertNull($this->epistola->generated[0]->interaction?->locale);
	}

	public function testAnUnattendedStartAsksNobody(): void {
		$started = $this->starter()->start($this->user, $this->command(GenerationMode::Unattended));
		$this->assertNull($this->epistola->generated[0]->interaction);
		$this->assertNull($started->nextUrl);
	}

	public function testAFolderTheUserCannotWriteInIsRefusedBeforeEpistolaIsAsked(): void {
		try {
			$this->starter()->start($this->user, $this->command(folderId: 999));
			$this->fail('A folder the user cannot write in was accepted');
		} catch (InvalidDestination) {
			$this->assertSame([], $this->epistola->generated);
		}
	}

	public function testATemplateNotOfferedToTheUserIsRefused(): void {
		$this->expectException(TemplateNotOffered::class);
		$this->starter()->start($this->user, new StartDocument('default', CatalogRef::fromString(self::CATALOG), 'secret', 85, null, GenerationMode::Interactive));
	}

	public function testAFullStorageIsRefusedBeforeEpistolaIsAsked(): void {
		$this->full = true;
		try {
			$this->starter()->start($this->user, $this->command());
			$this->fail('A document that cannot be saved was started');
		} catch (NoRoom) {
			$this->assertSame([], $this->epistola->generated);
		}
	}

	public function testTheBrowserGetsAProofThatNamesTheFileTheCollectorWillWrite(): void {
		$started = $this->starter()->start($this->user, $this->command());

		$this->assertSame('proof for alice', $started->proof);
		$this->assertEquals([new JobProof('default', $started->requestId, 85, 'Simple Letter - Bob de Vries - 2026-12-16 (000000000001).pdf')], $this->proven);
	}
}
