<?php

declare(strict_types=1);

namespace OCA\Epistola\Collector;

use OCA\Epistola\AppInfo\Application;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;

/**
 * What an administrator needs to see that collection works, per connection:
 * when it last ran, last reached Epistola, last delivered, and the last error.
 * Also the one result that keeps failing, counted across runs, so it is given up
 * rather than blocking every result behind it.
 *
 * Holds no personal data: an error is a class of failure, not a message that
 * might quote a destination.
 */
class CollectorStatus {
	public function __construct(
		private readonly IAppConfig $config,
		private readonly ITimeFactory $time,
	) {
	}

	/** @return array{lastRunAt: ?int, lastContactAt: ?int, lastDeliveredAt: ?int, lastError: ?string, lastErrorAt: ?int, failing: ?array{sequence: int, attempts: int}} */
	public function get(string $connectionId): array {
		$stored = $this->config->getValueArray(Application::APP_ID, $this->key($connectionId));
		return [
			'lastRunAt' => self::int($stored['lastRunAt'] ?? null),
			'lastContactAt' => self::int($stored['lastContactAt'] ?? null),
			'lastDeliveredAt' => self::int($stored['lastDeliveredAt'] ?? null),
			'lastError' => is_string($stored['lastError'] ?? null) ? $stored['lastError'] : null,
			'lastErrorAt' => self::int($stored['lastErrorAt'] ?? null),
			'failing' => is_array($stored['failing'] ?? null) ? ['sequence' => (int)$stored['failing']['sequence'], 'attempts' => (int)$stored['failing']['attempts']] : null,
		];
	}

	public function ran(string $connectionId): void {
		$this->update($connectionId, ['lastRunAt' => $this->now()]);
	}

	public function contacted(string $connectionId): void {
		$this->update($connectionId, ['lastContactAt' => $this->now()]);
	}

	public function delivered(string $connectionId): void {
		$this->update($connectionId, ['lastDeliveredAt' => $this->now()]);
	}

	public function failed(string $connectionId, string $error): void {
		$this->update($connectionId, ['lastError' => $error, 'lastErrorAt' => $this->now()]);
	}

	/**
	 * Someone started a document: only that it happened, not which or whose. Under
	 * a key of its own, because a running collector rewrites the others from what
	 * it read when it began.
	 */
	public function documentStarted(string $connectionId): void {
		$this->config->setValueInt(Application::APP_ID, 'started.' . $connectionId, $this->now());
	}

	/** When a document was last started, or 0. */
	public function lastStartedAt(string $connectionId): int {
		return $this->config->getValueInt(Application::APP_ID, 'started.' . $connectionId);
	}

	/** Counts a failed attempt at one result; returns how many there have been. */
	public function failedAttempt(string $connectionId, int $sequence): int {
		$failing = $this->get($connectionId)['failing'];
		$attempts = $failing !== null && $failing['sequence'] === $sequence ? $failing['attempts'] + 1 : 1;
		$this->update($connectionId, ['failing' => ['sequence' => $sequence, 'attempts' => $attempts]]);
		return $attempts;
	}

	public function passed(string $connectionId, int $sequence): void {
		$failing = $this->get($connectionId)['failing'];
		if ($failing !== null && $failing['sequence'] <= $sequence) {
			$this->update($connectionId, ['failing' => null]);
		}
	}

	/** @param array<string, mixed> $changes */
	private function update(string $connectionId, array $changes): void {
		$stored = $this->config->getValueArray(Application::APP_ID, $this->key($connectionId));
		$this->config->setValueArray(Application::APP_ID, $this->key($connectionId), array_merge($stored, $changes));
	}

	private function key(string $connectionId): string {
		return 'collector.' . $connectionId;
	}

	private function now(): int {
		return $this->time->getTime();
	}

	private static function int(mixed $value): ?int {
		return is_int($value) ? $value : null;
	}
}
