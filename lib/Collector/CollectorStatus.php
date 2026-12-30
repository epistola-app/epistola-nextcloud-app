<?php

declare(strict_types=1);

namespace OCA\Epistola\Collector;

use OCA\Epistola\AppInfo\Application;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;

/**
 * What an administrator needs to see that collection works, per connection:
 * when it last ran, last reached Epistola, last delivered, and the last error.
 * Also the [Backlog] of results Epistola will send again.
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

	/** @return array{lastRunAt: ?int, lastContactAt: ?int, lastDeliveredAt: ?int, lastError: ?string, lastErrorAt: ?int} */
	public function get(string $connectionId): array {
		$stored = $this->config->getValueArray(Application::APP_ID, $this->key($connectionId));
		return [
			'lastRunAt' => self::int($stored['lastRunAt'] ?? null),
			'lastContactAt' => self::int($stored['lastContactAt'] ?? null),
			'lastDeliveredAt' => self::int($stored['lastDeliveredAt'] ?? null),
			'lastError' => is_string($stored['lastError'] ?? null) ? $stored['lastError'] : null,
			'lastErrorAt' => self::int($stored['lastErrorAt'] ?? null),
		];
	}

	public function ran(string $connectionId): void {
		$this->note($connectionId, 'lastRunAt');
	}

	public function contacted(string $connectionId): void {
		$this->note($connectionId, 'lastContactAt');
	}

	public function delivered(string $connectionId): void {
		$this->note($connectionId, 'lastDeliveredAt');
	}

	public function failed(string $connectionId, string $error): void {
		$this->update($connectionId, ['lastError' => $error, 'lastErrorAt' => $this->now()]);
	}

	/**
	 * The results that failed, and those behind the first of them that were handled
	 * already. Epistola's cursor cannot pass a result that failed, so everything
	 * from there on comes again; this says what not to do twice. Sequence numbers
	 * only, and gone as soon as the cursor has moved on.
	 */
	public function backlog(string $connectionId): Backlog {
		return Backlog::fromArray($this->config->getValueArray(Application::APP_ID, $this->key($connectionId))['backlog'] ?? null);
	}

	public function keepBacklog(string $connectionId, Backlog $backlog): void {
		$this->update($connectionId, ['backlog' => $backlog->isEmpty() ? null : $backlog->toArray()]);
	}

	/**
	 * To the minute is enough to see that it works. A write makes every request of
	 * this Nextcloud read its settings anew, and waiting pages collect every few
	 * seconds.
	 */
	private function note(string $connectionId, string $what): void {
		$last = $this->config->getValueArray(Application::APP_ID, $this->key($connectionId))[$what] ?? null;
		if (!is_int($last) || $this->now() - $last >= 60) {
			$this->update($connectionId, [$what => $this->now()]);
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
