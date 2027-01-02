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

	/** @param ?string $nodeId the node to collect for, when it is not this server */
	public function forConnection(Connection $connection, ?string $nodeId = null): EpistolaApi {
		return new ClientEpistolaApi(new NextcloudTransport($this->clientService->newClient()), $connection, $this->identity, $nodeId);
	}
}
