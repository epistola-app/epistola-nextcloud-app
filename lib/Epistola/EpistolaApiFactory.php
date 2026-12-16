<?php

declare(strict_types=1);

namespace OCA\Epistola\Epistola;

use OCA\Epistola\Connection\Connection;
use OCP\Http\Client\IClientService;

class EpistolaApiFactory {
	public function __construct(
		private readonly IClientService $clientService,
		private readonly ClientIdentity $identity,
	) {
	}

	public function forConnection(Connection $connection): EpistolaApi {
		return new HttpEpistolaApi($this->clientService->newClient(), $connection, $this->identity);
	}
}
