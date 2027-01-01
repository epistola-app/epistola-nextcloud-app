<?php

declare(strict_types=1);

namespace OCA\Epistola\Tests\Unit\Controller;

use OCA\Epistola\Collector\CollectorStatus;
use OCA\Epistola\Connection\Connection;
use OCA\Epistola\Connection\ConnectionRepository;
use OCA\Epistola\Connection\OrganisationDetails;
use OCA\Epistola\Controller\AdminController;
use OCA\Epistola\Epistola\EpistolaApi;
use OCA\Epistola\Epistola\EpistolaApiFactory;
use OCA\Epistola\Epistola\EpistolaException;
use OCA\Epistola\Epistola\EpistolaUnavailable;
use OCA\Epistola\Generation\EmbeddedForms;
use OCP\IL10N;
use OCP\IRequest;
use PHPUnit\Framework\TestCase;

final class AdminControllerTest extends TestCase {
	public function testAFailingConnectionIsExplained(): void {
		$this->assertStringContainsString('redirects to another address', $this->messageFor(new EpistolaException(301, null, null, null)));
		$this->assertStringContainsString('did not accept the API key', $this->messageFor(new EpistolaException(401, null, 'Unauthorized', null)));
		$this->assertStringContainsString('allow_local_remote_servers', $this->messageFor(new EpistolaUnavailable('no', localAddress: true)));
		$this->assertStringContainsString('could not be reached', $this->messageFor(new EpistolaUnavailable('no')));
	}

	private function messageFor(\Exception $failure): string {
		$connections = $this->createStub(ConnectionRepository::class);
		$connections->method('find')->willReturn(new Connection('default', 'x', 'http://epistola.example/api', 'acme', 'key', null, new OrganisationDetails()));
		$api = $this->createStub(EpistolaApi::class);
		$api->method('listCatalogs')->willThrowException($failure);
		$factory = $this->createStub(EpistolaApiFactory::class);
		$factory->method('forConnection')->willReturn($api);
		$l10n = $this->createStub(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $values = []): string => vsprintf($text, $values));

		$answer = (new AdminController($this->createStub(IRequest::class), $connections, $factory, $this->createStub(CollectorStatus::class), $this->createStub(EmbeddedForms::class), $l10n))->test('default')->getData();
		$this->assertFalse($answer['ok']);
		return $answer['message'];
	}
}
