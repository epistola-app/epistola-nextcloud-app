<?php

declare(strict_types=1);

namespace OCA\Epistola\Tests\Unit\Epistola;

use OCA\Epistola\Connection\Connection;
use OCA\Epistola\Connection\OrganisationDetails;
use OCA\Epistola\Epistola\ClientIdentity;
use OCA\Epistola\Epistola\EpistolaException;
use OCA\Epistola\Epistola\EpistolaUnavailable;
use OCA\Epistola\Epistola\HttpEpistolaApi;
use OCA\Epistola\Epistola\Model\CatalogRef;
use OCA\Epistola\Epistola\Model\GenerationRequest;
use OCA\Epistola\Support\Failure;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IResponse;
use OCP\Http\Client\LocalServerException;
use PHPUnit\Framework\TestCase;

final class HttpEpistolaApiTest extends TestCase {
	private const KEY = 'epk_top_secret';

	private function api(IResponse|\Exception $answer): HttpEpistolaApi {
		$client = $this->createStub(IClient::class);
		foreach (['get', 'post'] as $method) {
			$client->method($method)->willReturnCallback(static fn (string $uri, array $options): IResponse => $answer instanceof \Exception ? throw $answer : $answer);
		}
		return new HttpEpistolaApi($client, new Connection('default', 'x', 'https://epistola.example/api', 'acme', self::KEY, null, new OrganisationDetails()), $this->createStub(ClientIdentity::class));
	}

	/** @param array<string, string> $headers */
	private function response(int $status, string $body, array $headers = [], bool $stream = false): IResponse {
		$response = $this->createStub(IResponse::class);
		$response->method('getStatusCode')->willReturn($status);
		$response->method('getHeader')->willReturnCallback(static fn (string $name): string => $headers[$name] ?? '');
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
		foreach ([['%P', '4'], ['', '']] as [$body, $length]) {
			try {
				$this->api($this->response(200, $body, ['Content-Length' => $length], true))->download('d');
				$this->fail('It was accepted');
			} catch (EpistolaUnavailable $e) {
				$this->assertSame('A document did not download completely', $e->getMessage());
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
		$request = new GenerationRequest(new CatalogRef('r', 'n', 'c'), 'letter', null, ['recipient' => ['name' => 'Bob de Vries']], 'letter.pdf', 'nc1.sealed');
		foreach ([$this->response(500, '{"title":"boom"}'), new \RuntimeException('timeout')] as $answer) {
			try {
				$this->api($answer)->generate($request);
				$this->fail('No failure');
			} catch (EpistolaException|EpistolaUnavailable $e) {
				$own = array_filter($e->getTrace(), static fn (array $frame): bool => str_starts_with($frame['class'] ?? '', 'OCA\Epistola\Epistola'));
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
}
