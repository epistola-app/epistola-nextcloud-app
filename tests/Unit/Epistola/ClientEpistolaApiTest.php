<?php

declare(strict_types=1);

namespace OCA\Epistola\Tests\Unit\Epistola;

use OCA\Epistola\Connection\Connection;
use OCA\Epistola\Connection\OrganisationDetails;
use OCA\Epistola\Epistola\ClientEpistolaApi;
use OCA\Epistola\Epistola\ClientIdentity;
use OCA\Epistola\Epistola\EpistolaException;
use OCA\Epistola\Epistola\EpistolaUnavailable;
use OCA\Epistola\Epistola\Model\CatalogRef;
use OCA\Epistola\Epistola\Model\GenerationRequest;
use OCA\Epistola\Epistola\Model\Interaction;
use OCA\Epistola\Epistola\Model\InteractionTrigger;
use OCA\Epistola\Epistola\Model\JobState;
use OCA\Epistola\Epistola\NextcloudTransport;
use OCA\Epistola\Support\Failure;
use OCA\Epistola\Vendor\Epistola\Client\Identity\ClientIdentity as Identity;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IResponse;
use OCP\Http\Client\LocalServerException;
use PHPUnit\Framework\TestCase;

final class ClientEpistolaApiTest extends TestCase {
	private const KEY = 'epk_top_secret';
	private const JOB = '{"requestId":"r-1","status":"awaiting-input","jobType":"single","total":1,"createdAt":"2026-12-31T10:00:00Z","interactive":{"trigger":"always","missingFields":[],"url":"https://epistola.example/form/1"}}';
	private const META = '{"_meta":true,"hasMore":false,"resultCount":0,"lastSequence":null,"partitions":{"total":64,"mine":[0],"hash":"murmur3"}}';

	/** @var list<array{method: string, path: string, options: array<string, mixed>}> */
	private array $sent = [];

	/** @param IResponse|\Exception|\Closure(string): IResponse $answer */
	private function api(IResponse|\Exception|\Closure $answer, string $url = 'https://epistola.example/api', ?string $nodeId = null): ClientEpistolaApi {
		$client = $this->createStub(IClient::class);
		$client->method('request')->willReturnCallback(function (string $method, string $uri, array $options) use ($answer): IResponse {
			$path = str_replace('https://epistola.example/api/tenants/acme', '', $uri);
			$this->sent[] = ['method' => $method, 'path' => $path, 'options' => $options];
			return match (true) {
				$answer instanceof \Exception => throw $answer,
				$answer instanceof \Closure => $answer($path),
				default => $answer,
			};
		});
		$identity = $this->createStub(ClientIdentity::class);
		$identity->method('forNode')->willReturnCallback(static fn (?string $node): Identity => new Identity($node ?? 'this-server', ['epistola-nextcloud' => '1.0.0']));
		return new ClientEpistolaApi(new NextcloudTransport($client), new Connection('default', 'x', $url, 'acme', self::KEY, null, new OrganisationDetails()), $identity, $nodeId);
	}

	/** @param array<string, string> $headers */
	private function response(int $status, string $body, array $headers = [], bool $stream = false): IResponse {
		$response = $this->createStub(IResponse::class);
		$response->method('getStatusCode')->willReturn($status);
		$response->method('getHeaders')->willReturn(array_map(static fn (string $value): array => [$value], $headers));
		$response->method('getBody')->willReturnCallback(static function () use ($body, $stream) {
			if (!$stream) {
				return $body;
			}
			$resource = fopen('php://temp', 'r+b');
			fwrite($resource, $body);
			rewind($resource);
			return $resource;
		});
		return $response;
	}

	private function problem(int $status, string $title): IResponse {
		return $this->response($status, json_encode(['title' => $title, 'status' => $status, 'detail' => 'why'], JSON_THROW_ON_ERROR), ['Content-Type' => 'application/problem+json']);
	}

	private function request(?Interaction $interaction = null, array $data = ['recipient' => ['name' => 'Bob de Vries']]): GenerationRequest {
		return new GenerationRequest(new CatalogRef('r', 'n', 'c'), 'letter', null, $data, 'letter.pdf', 'nc1.sealed', $interaction);
	}

	public function testADocumentIsAskedForAsTheContractSays(): void {
		$submission = $this->api($this->response(202, self::JOB))->generate($this->request(new Interaction(InteractionTrigger::Always, 'https://cloud.example/back', 'Letter'), []));

		$this->assertSame('https://epistola.example/form/1', $submission->formUrl);
		$this->assertSame(JobState::AwaitingInput, $submission->state);
		$this->assertSame(['POST', '/documents/generate'], [$this->sent[0]['method'], $this->sent[0]['path']]);
		$this->assertJsonStringEqualsJsonString('{"registry":"r","namespace":"n","catalogKey":"c","templateKey":"letter","data":{},"filename":"letter.pdf","correlationId":"nc1.sealed","interactive":{"trigger":"always","returnUrl":"https://cloud.example/back","title":"Letter"}}', $this->sent[0]['options']['body']);
		$headers = $this->sent[0]['options']['headers'];
		$this->assertSame('ApiKey ' . self::KEY, $headers['Authorization']);
		$this->assertSame('this-server', $headers['X-EP-Node-Id']);
		$this->assertMatchesRegularExpression('#^epistola-contract/\S+ epistola-nextcloud/1\.0\.0$#', $headers['User-Agent']);
	}

	public function testEveryPageOfAListIsRead(): void {
		$page = fn (int $number): IResponse => $this->response(200, sprintf('{"items":[{"key":"e%1$d","tenantKey":"acme","name":"E%1$d","production":false,"createdAt":"2026-12-31T10:00:00Z"}],"page":{"number":%1$d,"size":100,"total":3,"totalPages":3}}', $number));
		$environments = $this->api(static fn (string $path): IResponse => $page((int)substr($path, strlen('/environments?page='), 1)))->listEnvironments();
		$this->assertSame(['e0', 'e1', 'e2'], array_column($environments, 'key'));
	}

	public function testOnlyWhatIsGivenIsAcknowledgedAndOnce(): void {
		$api = $this->api($this->response(200, self::META), nodeId: 'other-server');
		$api->collect(41, 50);
		$api->collect(null, 1);
		$this->assertSame(['{"acknowledgeUpTo":41,"limit":50}', '{"limit":1}'], array_column(array_column($this->sent, 'options'), 'body'));
		$this->assertSame('other-server', $this->sent[1]['options']['headers']['X-EP-Node-Id']);
		$this->assertSame('gzip', $this->sent[1]['options']['headers']['Accept-Encoding']);
	}

	/** The bodies are those of the contract's conformance scenarios 202, 203 and 204. */
	public function testWhoMayFrameAFormIsToldFromNobodyAndFromNotSaying(): void {
		$pong = '{"status":"up","timestamp":"2026-04-21T10:30:00Z","details":{"serverVersion":"2.2.0","apiVersion":"2.2.0"%s}}';
		$this->assertSame(
			['https://cases.example.org', 'https://portal.example.org:8443'],
			$this->api($this->response(200, sprintf($pong, ',"features":["time-travel","interactive-generation"],"formEmbedOrigins":["https://cases.example.org","https://portal.example.org:8443"]')))->formEmbedOrigins(),
		);
		$this->assertNull($this->api($this->response(200, sprintf($pong, '')))->formEmbedOrigins());
		$this->assertSame([], $this->api($this->response(200, sprintf($pong, ',"features":["interactive-generation"],"formEmbedOrigins":[]')))->formEmbedOrigins());
		$this->assertNull($this->api($this->response(200, '{"status":"up","timestamp":"2026-04-21T10:30:00Z"}'))->formEmbedOrigins());
	}

	public function testAPingIsForNoTenantNamesThisServerAndIsNotWaitedForLong(): void {
		$api = $this->api($this->response(200, '{"status":"up","timestamp":"2026-04-21T10:30:00Z"}'));
		$api->formEmbedOrigins();

		$this->assertSame(['POST', 'https://epistola.example/api/ping'], [$this->sent[0]['method'], $this->sent[0]['path']]);
		$this->assertSame('this-server', $this->sent[0]['options']['headers']['X-EP-Node-Id']);
		$this->assertSame('ApiKey ' . self::KEY, $this->sent[0]['options']['headers']['Authorization']);
		$this->assertSame('{}', $this->sent[0]['options']['body']);
		$this->assertSame(5, $this->sent[0]['options']['timeout']);
	}

	public function testAProblemIsToldInEpistolasWords(): void {
		try {
			$this->api($this->problem(403, 'Forbidden'))->listCatalogs();
			$this->fail('No failure');
		} catch (EpistolaException $e) {
			$this->assertSame([403, 'Forbidden', 'why', 'Forbidden: why (HTTP 403)'], [$e->status, $e->title, $e->detail, $e->getMessage()]);
		}
	}

	public function testAnAnswerThatIsNotTheApiIsAFailureToReachIt(): void {
		foreach (['<html>Log in</html>', '{}', '[]'] as $body) {
			try {
				$this->api($this->response(200, $body))->listCatalogs();
				$this->fail("$body was accepted");
			} catch (EpistolaUnavailable $e) {
				$this->assertFalse($e->localAddress);
			}
		}
	}

	public function testAUrlTheClientRefusesFailsAsARequestDoes(): void {
		$api = $this->api($this->response(200, ''), 'https://epistola.example/api?tenant=acme');
		$this->expectException(EpistolaUnavailable::class);
		$api->collect(null, 1);
	}

	public function testAWholeDocumentIsDownloadedWithItsSizeKnown(): void {
		foreach ([true, false] as $stream) {
			$document = $this->api($this->response(200, '%PDF', ['Content-Length' => '4'], $stream))->download('d');
			$this->assertSame(4, fstat($document)['size']);
			$this->assertSame('%PDF', stream_get_contents($document));
		}
	}

	public function testACompressedDocumentIsNotHeldToItsCompressedSize(): void {
		$document = $this->api($this->response(200, '%PDF', ['Content-Length' => '40', 'Content-Encoding' => 'gzip']))->download('d');
		$this->assertSame('%PDF', stream_get_contents($document));
	}

	public function testADownloadCutShortIsRefused(): void {
		foreach ([['%P', ['Content-Length' => '4']], ['', []]] as [$body, $headers]) {
			try {
				$this->api($this->response(200, $body, $headers, true))->download('d');
				$this->fail('It was accepted');
			} catch (EpistolaUnavailable $e) {
				$this->assertMatchesRegularExpression('/^The download is incomplete|^A document arrived empty/', $e->getMessage());
			}
		}
	}

	public function testARefusalOfALocalAddressIsRecognised(): void {
		try {
			$this->api(new LocalServerException('no'))->listCatalogs();
			$this->fail('No failure');
		} catch (EpistolaUnavailable $e) {
			$this->assertTrue($e->localAddress);
		}
	}

	/**
	 * What Nextcloud writes for an exception: its trace with every argument, the
	 * public properties of objects included, and the same for its causes.
	 */
	public function testNoExceptionCarriesTheKeyOrThePersonalDataInItsTrace(): void {
		$this->assertSame('0', ini_get('zend.exception_ignore_args'), 'otherwise this test proves nothing');
		foreach ([$this->problem(500, 'boom'), $this->response(502, 'Bob'), $this->response(200, '{"Bob":"de Vries"}'), new \RuntimeException('timeout'), new LocalServerException('no')] as $answer) {
			try {
				$this->api($answer)->generate($this->request());
				$this->fail('No failure');
			} catch (EpistolaException|EpistolaUnavailable $e) {
				$own = array_filter($e->getTrace(), static fn (array $frame): bool => preg_match('/^OCA\\\\Epistola\\\\(Epistola|Vendor)/', $frame['class'] ?? '') === 1);
				$this->assertNotSame([], $own);
				$logged = print_r(array_map(self::encode(...), array_column($own, 'args')), true) . Failure::describe($e);
				$this->assertStringNotContainsString(self::KEY, $logged);
				$this->assertStringNotContainsString('Bob', $logged);
				$this->assertNull($e->getPrevious());
			}
		}
		$connection = new Connection('default', 'x', 'https://epistola.example/api', 'acme', self::KEY, null, new OrganisationDetails());
		$this->assertStringNotContainsString(self::KEY, print_r(self::encode($connection), true));
	}

	private static function encode(mixed $value): mixed {
		if (is_object($value)) {
			$value = ['__class__' => $value::class] + (fn (object $o): array => get_object_vars($o))->bindTo(null, null)($value);
		}
		return is_array($value) ? array_map(self::encode(...), $value) : $value;
	}

	/** @param array<string, IResponse> $answers by the end of the address; anything else does not exist */
	private function dataContractFrom(array $answers): array {
		return $this->api(function (string $path) use ($answers): IResponse {
			foreach ($answers as $end => $answer) {
				if (str_ends_with($path, $end)) {
					return $answer;
				}
			}
			return $this->problem(404, 'Not Found');
		})->dataContract(CatalogRef::fromString('r/n/c'), '1.0.0', 'letter');
	}

	private function template(string $dataModel): IResponse {
		return $this->response(200, '{"key":"letter","tenantKey":"acme","name":"Letter","dataModel":' . $dataModel . ',"variants":[],"createdAt":"2026-12-31T10:00:00Z","lastModified":"2026-12-31T10:00:00Z"}');
	}

	public function testTheDataContractIsReadFromTheTemplateWhereEpistolaHasNoAddressForIt(): void {
		$template = $this->template('{"type":"object"}');
		$this->assertSame(['type' => 'object'], $this->dataContractFrom(['/releases/1.0.0/templates/letter' => $template]));
		$this->assertSame([], $this->dataContractFrom(['/templates/letter' => $this->template('{}')]));
		$this->assertSame(['title' => 'bundled'], $this->dataContractFrom(['/letter/data-contract' => $this->response(200, '{"title":"bundled"}'), '/templates/letter' => $template]));
	}

	public function testATemplateThatDoesNotExistIsStillAnError(): void {
		$this->expectException(EpistolaException::class);
		$this->dataContractFrom([]);
	}

	public function testARefusalToReadTheDataContractIsNotTakenForAMissingAddress(): void {
		$this->expectException(EpistolaException::class);
		$this->dataContractFrom(['/data-contract' => $this->problem(403, 'Forbidden'), '/templates/letter' => $this->template('{}')]);
	}
}
