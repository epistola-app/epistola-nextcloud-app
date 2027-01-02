<?php

declare(strict_types=1);

namespace OCA\Epistola\Tests\Unit\Epistola;

use OCA\Epistola\Epistola\NextcloudTransport;
use OCA\Epistola\Vendor\Epistola\Client\Http\Request;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IResponse;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class NextcloudTransportTest extends TestCase {
	/** What Epistola's client asks of a transport, in the options Nextcloud's client takes. */
	#[TestWith(['application/vnd.epistola.v2+json, application/problem+json', false])]
	#[TestWith(['application/pdf, application/problem+json', true])]
	public function testARequestIsSentAsGivenAndEveryAnswerReturned(string $accept, bool $stream): void {
		$response = $this->createStub(IResponse::class);
		$response->method('getStatusCode')->willReturn(302);
		$response->method('getHeaders')->willReturn(['Location' => ['/login'], 'Vary' => ['Accept', 'Origin']]);
		$response->method('getBody')->willReturn('moved');
		$client = $this->createMock(IClient::class);
		$client->expects($this->once())->method('request')->with('DELETE', 'https://epistola.example/x', [
			'headers' => ['Accept' => $accept, 'User-Agent' => 'ours'],
			'timeout' => 30,
			'http_errors' => false,
			'allow_redirects' => false,
			'stream' => $stream,
			'body' => '{}',
		])->willReturn($response);

		$received = (new NextcloudTransport($client))->send(new Request('DELETE', 'https://epistola.example/x', ['Accept' => $accept, 'User-Agent' => 'ours'], '{}'));

		$this->assertSame(302, $received->status);
		$this->assertSame('/login', $received->header('location'));
		$this->assertSame('Accept, Origin', $received->header('Vary'));
		$this->assertSame('moved', $received->contents());
	}
}
