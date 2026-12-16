<?php

declare(strict_types=1);

namespace OCA\Epistola\Connection;

use OCA\Epistola\AppInfo\Application;
use OCP\IAppConfig;

/**
 * The connections, in Nextcloud's app configuration.
 *
 * The list holds everything but the keys. Each key is a value of its own, marked
 * sensitive, so it is never part of a value that is listed or exported in the
 * clear (ADR 0005).
 */
class ConnectionRepository {
	private const KEY_LIST = 'connections';

	public function __construct(
		private readonly IAppConfig $appConfig,
	) {
	}

	/** @return list<Connection> */
	public function all(): array {
		$connections = [];
		foreach ($this->appConfig->getValueArray(Application::APP_ID, self::KEY_LIST) as $stored) {
			if (!is_array($stored)) {
				continue;
			}
			try {
				$connections[] = $this->fromStored($stored);
			} catch (InvalidConnection) {
				// A stored entry an older version accepted. Skipped rather than
				// failing every page; the admin page shows the list it reads.
				continue;
			}
		}
		return $connections;
	}

	/** @return list<Connection> */
	public function usable(): array {
		return array_values(array_filter($this->all(), static fn (Connection $c): bool => $c->isComplete()));
	}

	public function get(string $id): Connection {
		foreach ($this->all() as $connection) {
			if ($connection->id === $id) {
				return $connection;
			}
		}
		throw new ConnectionNotFound($id);
	}

	public function find(string $id): ?Connection {
		try {
			return $this->get($id);
		} catch (ConnectionNotFound) {
			return null;
		}
	}

	/**
	 * Adds or replaces a connection. An empty key keeps the stored one, so the
	 * settings page never has to send a key back to the browser.
	 */
	public function save(Connection $connection): Connection {
		if ($connection->apiKey === '') {
			$connection = $connection->withApiKey($this->storedKey($connection->id));
		} else {
			$this->appConfig->setValueString(Application::APP_ID, $this->keyName($connection->id), $connection->apiKey, sensitive: true);
		}

		$list = array_values(array_filter(
			$this->appConfig->getValueArray(Application::APP_ID, self::KEY_LIST),
			static fn (mixed $stored): bool => is_array($stored) && ($stored['id'] ?? null) !== $connection->id,
		));
		$list[] = $this->toStored($connection);
		$this->appConfig->setValueArray(Application::APP_ID, self::KEY_LIST, $list);

		return $connection;
	}

	/** @param array<array-key, mixed> $stored */
	private function fromStored(array $stored): Connection {
		$id = is_string($stored['id'] ?? null) ? $stored['id'] : '';
		$environment = $stored['environment'] ?? null;
		return new Connection(
			id: $id,
			label: is_string($stored['label'] ?? null) ? $stored['label'] : $id,
			baseUrl: is_string($stored['baseUrl'] ?? null) ? $stored['baseUrl'] : '',
			tenant: is_string($stored['tenant'] ?? null) ? $stored['tenant'] : '',
			apiKey: $this->storedKey($id),
			environment: is_string($environment) && $environment !== '' ? $environment : null,
			organisation: OrganisationDetails::fromArray(is_array($stored['organisation'] ?? null) ? $stored['organisation'] : []),
			deleteAfterDownload: ($stored['deleteAfterDownload'] ?? true) !== false,
		);
	}

	/** @return array<string, mixed> */
	private function toStored(Connection $connection): array {
		return [
			'id' => $connection->id,
			'label' => $connection->label,
			'baseUrl' => $connection->baseUrl,
			'tenant' => $connection->tenant,
			'environment' => $connection->environment,
			'organisation' => $connection->organisation->toArray(),
			'deleteAfterDownload' => $connection->deleteAfterDownload,
		];
	}

	private function storedKey(string $id): string {
		return $this->appConfig->getValueString(Application::APP_ID, $this->keyName($id));
	}

	private function keyName(string $id): string {
		return 'connection.' . $id . '.api_key';
	}
}
