<?php

declare(strict_types=1);

namespace OCA\Epistola\Tests\Integration;

use OCA\Epistola\Connection\Connection;
use OCA\Epistola\Connection\OrganisationDetails;
use OCA\Epistola\Epistola\ClientEpistolaApi;
use OCA\Epistola\Epistola\ClientIdentity;
use OCA\Epistola\Epistola\EpistolaApi;
use OCA\Epistola\Epistola\EpistolaException;
use OCA\Epistola\Epistola\EpistolaUnavailable;
use OCA\Epistola\Epistola\Model\CatalogRef;
use OCA\Epistola\Epistola\Model\GenerationRequest;
use OCA\Epistola\Epistola\Model\Interaction;
use OCA\Epistola\Epistola\Model\InteractionTrigger;
use OCA\Epistola\Epistola\NextcloudTransport;
use OCA\Epistola\Tests\Support\StreamHttpClient;
use OCA\Epistola\Vendor\Epistola\Client\Identity\ClientIdentity as Identity;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * The app's use of Epistola against the contract's own mock server (Prism), which answers from
 * the specification and refuses a request that does not conform to it. What this
 * proves is that every request the app sends is one the contract accepts, and
 * that the contract's examples parse.
 *
 * Run with `mise run test:contract`, which starts the mock servers of the
 * contract versions it has to work with. Skipped without it.
 */
#[Group('contract')]
final class ContractMockServerTest extends TestCase {
	private const CATALOG = 'exchange.epistola.app/acme/letters';

	private EpistolaApi $api;

	protected function setUp(): void {
		$url = getenv('EPISTOLA_MOCK_URL');
		if ($url === false || $url === '') {
			$this->markTestSkipped('EPISTOLA_MOCK_URL is not set; run mise run test:contract');
		}
		$identity = $this->createStub(ClientIdentity::class);
		$identity->method('forNode')->willReturn(new Identity('contract-test-host', ['epistola-nextcloud' => '0.1.0', 'nextcloud' => '35.0.4']));
		$this->api = new ClientEpistolaApi(
			new NextcloudTransport(StreamHttpClient::create($this)),
			new Connection('default', 'Mock', $url, 'acme', 'epk_mock_key', null, new OrganisationDetails()),
			$identity,
		);
	}

	public function testCatalogsAreListed(): void {
		$this->assertNotEmpty($this->api->listCatalogs());
	}

	public function testEnvironmentsAreListed(): void {
		$this->assertIsArray($this->api->listEnvironments());
	}

	public function testTemplatesAreListedWithTheirReleasesForAnEnvironment(): void {
		$templates = $this->api->listTemplates(CatalogRef::fromString(self::CATALOG), 'production');
		$this->assertNotEmpty($templates);
		$this->assertNotEmpty($templates[0]->releases);
	}

	public function testADataContractIsReadByReleaseVersion(): void {
		$this->assertIsArray($this->api->dataContract(CatalogRef::fromString(self::CATALOG), '1.4.0', 'besluit'));
	}

	public function testAnInteractiveGenerationRequestIsOneTheContractAccepts(): void {
		$submission = $this->api->generate(new GenerationRequest(
			CatalogRef::fromString(self::CATALOG),
			'besluit',
			'production',
			['sender' => ['name' => 'Alice'], 'date' => '2026-12-16'],
			'Besluit - Bob - 2026-12-16.pdf',
			'nc1.k123456.' . str_repeat('A', 96),
			new Interaction(InteractionTrigger::Always, 'https://cloud.example/apps/epistola/return/default', 'Besluit', 'nl-NL'),
		));
		$this->assertNotSame('', $submission->requestId);
	}

	public function testAnUnattendedGenerationRequestWithNoDataIsOneTheContractAccepts(): void {
		$submission = $this->api->generate(new GenerationRequest(
			CatalogRef::fromString(self::CATALOG), 'besluit', null, [], 'Besluit.pdf', 'nc1.k123456.' . str_repeat('A', 96),
			routingKey: 'server-1',
		));
		$this->assertNotSame('', $submission->requestId);
	}

	public function testAJobsStatusAndItemsAreRead(): void {
		$requestId = '0193a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b';
		$this->api->jobStatus($requestId);
		$this->assertIsArray($this->api->jobItems($requestId));
	}

	public function testACollectRequestIsOneTheContractAccepts(): void {
		// Prism answers an NDJSON operation with the placeholder `string`, not a
		// stream, so reading it fails; parsing is tested against a capture from
		// the Suite. A request the contract refused fails as EpistolaException.
		$this->expectException(EpistolaUnavailable::class);
		$this->api->collect(41, 50);
	}

	public function testADocumentIsDownloadedAsAStream(): void {
		$content = $this->api->download('0193a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5c');
		$this->assertIsResource($content);
		fclose($content);
	}

	public function testADocumentIsDeleted(): void {
		$this->api->delete('0193a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5c');
		$this->addToAssertionCount(1);
	}

	public function testAPingIsOneTheContractAccepts(): void {
		// Contract 2.1 does not have the member; the mock of 2.2 answers the contract's example.
		$this->assertContains($this->api->formEmbedOrigins(), [null, ['https://cases.example.org']]);
	}

	public function testAProblemFromEpistolaIsReadAsOne(): void {
		$this->expectException(EpistolaException::class);
		$this->api->generate(new GenerationRequest(
			CatalogRef::fromString(self::CATALOG), '', null, [], '', '',
		));
	}
}
