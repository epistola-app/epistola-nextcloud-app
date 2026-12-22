<?php

declare(strict_types=1);

namespace OCA\Epistola\Collector;

use OCA\Epistola\Connection\Connection;
use OCA\Epistola\Epistola\EpistolaApi;
use OCA\Epistola\Epistola\EpistolaApiFactory;
use OCA\Epistola\Epistola\EpistolaException;
use OCA\Epistola\Epistola\EpistolaUnavailable;
use OCA\Epistola\Support\Failure;
use OCP\AppFramework\Utility\ITimeFactory;
use Psr\Log\LoggerInterface;

/**
 * Reads every connection's collect feed and delivers what it finds (ADR 0003).
 *
 * A run takes each connection in turn, drains what is waiting, and when nothing
 * is, waits a little longer each time, up to a limit, before it looks again.
 * Started by cron every few minutes with a runtime just short of that, it keeps a
 * collector listening most of the time without a daemon.
 *
 * A result is acknowledged once it is handled, whatever became of it, and not
 * before. A result that fails, for whatever reason, stops the connection's
 * batch, so nothing after it is acknowledged past it; after [MAX_ATTEMPTS] it is
 * given up so it does not block the rest for ever.
 */
class ResultCollector {
	public const BATCH_SIZE = 50;
	public const MAX_ATTEMPTS = 5;
	private const IDLE_PAUSES = [1.0, 2.0, 4.0, 8.0, 10.0];

	public function __construct(
		private readonly EpistolaApiFactory $apiFactory,
		private readonly ResultHandler $handler,
		private readonly CollectorLock $lock,
		private readonly CollectorStatus $status,
		private readonly ITimeFactory $time,
		private readonly Pause $pause,
		private readonly LoggerInterface $logger,
	) {
	}

	/**
	 * @param list<Connection> $connections
	 * @param int $maxRuntime seconds to keep listening; 0 drains once and stops
	 */
	public function run(array $connections, int $maxRuntime): CollectorReport {
		$report = new CollectorReport();
		$deadline = $this->time->getTime() + max(0, $maxRuntime);
		// Draining once means draining until the feed is empty, however long that takes.
		$drainDeadline = $maxRuntime > 0 ? $deadline : PHP_INT_MAX;

		/** @var array<string, array{connection: Connection, api: EpistolaApi, ack: ?int, sent: ?int}> $active */
		$active = [];
		foreach ($connections as $connection) {
			if (!$this->lock->acquire($connection->id)) {
				$report->skipped[$connection->id] = 'Another collector is running for this connection.';
				continue;
			}
			$this->status->ran($connection->id);
			$active[$connection->id] = ['connection' => $connection, 'api' => $this->apiFactory->forConnection($connection), 'ack' => null, 'sent' => null];
		}

		try {
			$idle = 0;
			do {
				$handled = 0;
				foreach (array_keys($active) as $id) {
					$result = $this->drain($active[$id], $drainDeadline, $report);
					if ($result === null) {
						// Unreachable, or a result keeps failing: leave it for the next run.
						$this->acknowledge($active[$id], $report);
						$this->lock->release($id);
						unset($active[$id]);
						continue;
					}
					$handled += $result;
				}

				if ($handled > 0) {
					$idle = 0;
				} elseif ($active !== [] && $this->time->getTime() < $deadline) {
					$this->pause->for(min(self::IDLE_PAUSES[min($idle, count(self::IDLE_PAUSES) - 1)], max(0, $deadline - $this->time->getTime())));
					$idle++;
				}
			} while ($active !== [] && $this->time->getTime() < $deadline);
		} finally {
			foreach ($active as $id => $state) {
				$this->acknowledge($state, $report);
				$this->lock->release($id);
			}
		}
		return $report;
	}

	/**
	 * Collects and handles until the feed has nothing more or time is up.
	 *
	 * @param array{connection: Connection, api: EpistolaApi, ack: ?int, sent: ?int} $state
	 * @return ?int how many results were handled, or null to stop this connection
	 */
	private function drain(array &$state, int $deadline, CollectorReport $report): ?int {
		$connection = $state['connection'];
		$handled = 0;
		do {
			try {
				// Acknowledged once, not on every call: Epistola applies it to all the
				// partitions this node has at that moment, which may by then include
				// some of a node that stopped, with results nobody has handled yet.
				$batch = $state['api']->collect($state['ack'] !== $state['sent'] ? $state['ack'] : null, self::BATCH_SIZE);
			} catch (EpistolaException|EpistolaUnavailable $e) {
				$this->unreachable($connection, $e, $report);
				return null;
			}
			$state['sent'] = $state['ack'];
			$this->status->contacted($connection->id);

			// A sequence below the last one is no repeat: it comes with a partition
			// taken over from another node, and still has to be delivered.
			foreach ($batch->results as $result) {
				try {
					$outcome = $this->handler->handle($connection, $state['api'], $result);
				} catch (\Throwable $e) {
					$attempts = $this->status->failedAttempt($connection->id, $result->sequence);
					$this->logger->warning('Could not deliver a generated document; it will be tried again', ['connection' => $connection->id, 'requestId' => $result->requestId, 'attempt' => $attempts, 'error' => Failure::describe($e)]);
					if ($attempts < self::MAX_ATTEMPTS) {
						$this->status->failed($connection->id, 'A document could not be delivered and will be tried again.');
						$report->errors[$connection->id] = 'A document could not be delivered and will be tried again.';
						return null;
					}
					$outcome = $this->handler->giveUp($connection, $result);
				}
				$state['ack'] = $result->sequence;
				$this->status->passed($connection->id, $result->sequence);
				$report->count($connection->id, $outcome);
				if ($outcome === Outcome::Delivered) {
					$this->status->delivered($connection->id);
				}
				$handled++;
			}
		} while ($batch->hasMore && $this->time->getTime() < $deadline);
		return $handled;
	}

	/**
	 * Sends an acknowledgement the last collect call did not carry. The contract
	 * acknowledges only on a collect call; what that call returns is left
	 * unacknowledged and comes again next run.
	 *
	 * @param array{connection: Connection, api: EpistolaApi, ack: ?int, sent: ?int} $state
	 */
	private function acknowledge(array $state, CollectorReport $report): void {
		if ($state['ack'] === null || $state['ack'] === $state['sent']) {
			return;
		}
		try {
			$state['api']->collect($state['ack'], 1);
		} catch (EpistolaException|EpistolaUnavailable $e) {
			// Not lost: those results come again and are recognised as delivered.
			$this->unreachable($state['connection'], $e, $report);
		}
	}

	private function unreachable(Connection $connection, \Throwable $e, CollectorReport $report): void {
		$message = match (true) {
			$e instanceof EpistolaException => sprintf('Epistola answered %d %s', $e->status, $e->title ?? ''),
			$e instanceof EpistolaUnavailable && $e->localAddress => 'Nextcloud does not connect to local addresses; set allow_local_remote_servers.',
			default => 'Epistola could not be reached.',
		};
		$this->logger->warning('Could not collect generation results from Epistola', ['connection' => $connection->id, 'error' => Failure::describe($e)]);
		$this->status->failed($connection->id, trim($message));
		$report->errors[$connection->id] = trim($message);
	}
}
