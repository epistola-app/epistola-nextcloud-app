<?php

declare(strict_types=1);

namespace OCA\Epistola\Collector;

use OCA\Epistola\Connection\Connection;
use OCA\Epistola\Epistola\EpistolaException;
use OCA\Epistola\Epistola\EpistolaUnavailable;
use OCA\Epistola\Epistola\Model\CollectedResult;
use OCA\Epistola\Support\Failure;
use OCP\AppFramework\Utility\ITimeFactory;
use Psr\Log\LoggerInterface;

/**
 * Reads every connection's collect feed and delivers what it finds (ADR 0003).
 *
 * One process at a time does this for each server of a Nextcloud (ADR 0012); how
 * the servers divide the results is up to [Servers]. Three start it: a page someone
 * waits on takes a short [turn], the background job delivers what is waiting, and
 * `occ epistola:collect` can go on listening, waiting a little longer each time
 * nothing comes, up to a limit.
 *
 * A result is acknowledged once it is handled, whatever became of it, and not
 * before. One that fails is tried again later, and does not hold up the documents
 * behind it: those are delivered, but not acknowledged, because Epistola's cursor
 * would pass the one that failed (see [Backlog]). After [MAX_ATTEMPTS], and no
 * sooner than [GIVE_UP_SECONDS] after the first, it is given up.
 */
class ResultCollector {
	public const BATCH_SIZE = 50;
	public const MAX_ATTEMPTS = 5;
	/**
	 * Longer than Nextcloud keeps the lock of a process that was killed while it
	 * wrote a file, which is an hour.
	 */
	public const GIVE_UP_SECONDS = 2 * 60 * 60;
	/** So many different ones in a row are no longer about one document. */
	public const MAX_FAILURES_IN_A_ROW = 3;
	private const MAX_BACKLOG = 1000;
	/** How long a page's turn starts new results for, so nobody's page hangs on other people's. */
	public const TURN_SECONDS = 10;
	/** The least time between two turns, and after one that failed. */
	public const PAUSE_SECONDS = 2;
	public const PAUSE_AFTER_FAILURE_SECONDS = 30;
	private const IDLE_PAUSES = [1.0, 2.0, 4.0, 8.0, 10.0];

	public function __construct(
		private readonly Servers $servers,
		private readonly ResultHandler $handler,
		private readonly DeliveryLease $lease,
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
		$deadline = $this->time->getTime() + max(0, $maxRuntime);
		// Draining once means draining until the feed is empty, however long that takes.
		return $this->collect($connections, $deadline, $maxRuntime > 0 ? $deadline : PHP_INT_MAX, false);
	}

	/**
	 * Delivers what is waiting for a page someone looks at, for whoever it is, if
	 * nobody else is at it or just was. Never listens.
	 */
	public function turn(Connection $connection): CollectorReport {
		$now = $this->time->getTime();
		return $this->collect([$connection], $now, $now + self::TURN_SECONDS, true);
	}

	/**
	 * @param list<Connection> $connections
	 * @param int $deadline until when to go on listening
	 * @param int $drainDeadline until when to start on another result
	 * @param bool $paced whether to leave time since the last turn
	 */
	private function collect(array $connections, int $deadline, int $drainDeadline, bool $paced): CollectorReport {
		$report = new CollectorReport();
		/** @var array<string, Feed> $active */
		$active = [];
		foreach ($connections as $connection) {
			$feed = null;
			try {
				$feed = $this->servers->enter($connection, $paced);
			} catch (EpistolaException|EpistolaUnavailable $e) {
				$this->unreachable($connection, $e, $report);
			}
			if ($feed === null) {
				$report->skipped[$connection->id] = 'Another collector is running for this connection.';
				continue;
			}
			$this->status->ran($connection->id);
			$active[$connection->id] = $feed;
		}

		try {
			$idle = 0;
			do {
				$handled = 0;
				foreach ($active as $id => $feed) {
					$result = $this->collectAll($feed, $drainDeadline, $report);
					if ($result === null) {
						// Unreachable, or a result keeps failing: leave it for the next run.
						unset($active[$id]);
						$this->finish($feed, self::PAUSE_AFTER_FAILURE_SECONDS, $report);
						continue;
					}
					$handled += $result;
					if ($result === 0 && $feed->toAcknowledge() === null) {
						// Listening, with nobody's document waiting.
						$this->handler->deleteDelivered($feed->api, $feed->takeCopies());
					}
				}

				if ($handled > 0) {
					$idle = 0;
				} elseif ($active !== [] && $this->time->getTime() < $deadline) {
					$this->pause->for(min(self::IDLE_PAUSES[min($idle, count(self::IDLE_PAUSES) - 1)], max(0, $deadline - $this->time->getTime())));
					$idle++;
				}
			} while ($active !== [] && $this->time->getTime() < $deadline);
		} finally {
			foreach ($active as $feed) {
				$this->finish($feed, self::PAUSE_SECONDS, $report);
			}
		}
		return $report;
	}

	/** Collects for this server, and first for those nobody collects for now. */
	private function collectAll(Feed $feed, int $deadline, CollectorReport $report): ?int {
		$handled = 0;
		foreach ($this->servers->quiet($feed) as $node) {
			if ($this->time->getTime() >= $deadline) {
				break;
			}
			$other = $this->servers->standInFor($feed->connection, $node);
			if ($other === null) {
				continue;
			}
			$pause = self::PAUSE_AFTER_FAILURE_SECONDS;
			try {
				$result = $this->drain($other, $deadline, $report);
				if ($result !== null) {
					$handled += $result;
					$pause = self::PAUSE_SECONDS;
				}
			} finally {
				$this->finish($other, $pause, $report);
			}
		}
		$own = $this->drain($feed, $deadline, $report);
		return $own === null ? null : $handled + $own;
	}

	/**
	 * Collects and handles until the feed has nothing more or time is up.
	 *
	 * @return ?int how many results were handled, or null to stop this connection
	 */
	private function drain(Feed $feed, int $deadline, CollectorReport $report): ?int {
		$backlog = $this->lease->backlog($feed->connection->id, $feed->node);
		$before = $backlog->toArray();
		try {
			return $this->drainWith($backlog, $feed, $deadline, $report);
		} finally {
			// Once, not per result. A process that dies before it does no harm: a file
			// that is there already is recognised.
			if ($backlog->toArray() !== $before) {
				$this->lease->keepBacklog($feed->connection->id, $feed->node, $backlog);
			}
		}
	}

	private function drainWith(Backlog $backlog, Feed $feed, int $deadline, CollectorReport $report): ?int {
		$connection = $feed->connection;
		$handled = 0;
		$failures = 0;
		do {
			if (!$this->lease->renew($connection->id, $feed->node)) {
				return null;
			}
			try {
				$batch = $this->servers->collect($feed, self::BATCH_SIZE + $backlog->size());
			} catch (EpistolaException|EpistolaUnavailable $e) {
				$this->unreachable($connection, $e, $report);
				return null;
			}
			if (!$batch->hasMore) {
				$backlog->keepOnly(array_column($batch->results, 'sequence'));
			}
			$this->status->contacted($connection->id);

			// Once one result fails, those behind it are handled but not acknowledged.
			$held = false;
			$new = 0;
			// A sequence below the last one is no repeat: it comes with a partition
			// taken over from another node, and still has to be delivered.
			foreach ($batch->results as $result) {
				$deletable = $backlog->wasHandled($result->sequence);
				if ($deletable === null) {
					if ($backlog->isResting($result->sequence, $this->time->getTime())) {
						$held = true;
						continue;
					}
					if ($this->time->getTime() >= $deadline) {
						// The rest was not acknowledged, and comes again.
						return $handled;
					}
					if (!$this->lease->renew($connection->id, $feed->node)) {
						return null;
					}
					$outcome = $this->attempt($feed, $backlog, $result, $report);
					if ($outcome === null) {
						$held = true;
						if (++$failures >= self::MAX_FAILURES_IN_A_ROW || $backlog->size() >= self::MAX_BACKLOG) {
							// Not one document but Epistola or the storage of all.
							return null;
						}
						continue;
					}
					$failures = 0;
					$report->count($connection->id, $outcome);
					if ($outcome === Outcome::Delivered) {
						$this->status->delivered($connection->id);
					}
					$deletable = $outcome === Outcome::Delivered || $outcome === Outcome::AlreadyDelivered;
					$handled++;
					$new++;
				}
				if ($held) {
					$backlog->handledAhead($result->sequence, $deletable);
					continue;
				}
				$feed->handled($result->sequence, $connection->deleteAfterDownload && $deletable ? $result->documentId : null);
				$backlog->forget($result->sequence);
			}
			if ($held && ($new === 0 || $backlog->size() >= self::MAX_BACKLOG)) {
				return $handled;
			}
		} while ($batch->hasMore && $this->time->getTime() < $deadline);
		return $handled;
	}

	/** Null when it failed and has to be tried again. */
	private function attempt(Feed $feed, Backlog $backlog, CollectedResult $result, CollectorReport $report): ?Outcome {
		$connection = $feed->connection;
		try {
			return $this->handler->handle($connection, $feed->api, $result);
		} catch (\Throwable $e) {
			$enough = $backlog->failed($result->sequence, $this->time->getTime(), self::MAX_ATTEMPTS, self::GIVE_UP_SECONDS);
			$this->logger->warning('Could not deliver a generated document; it will be tried again', ['connection' => $connection->id, 'requestId' => $result->requestId, 'attempt' => $backlog->attempts($result->sequence), 'error' => Failure::describe($e)]);
			if ($enough) {
				return $this->handler->giveUp($connection, $result);
			}
			$this->status->failed($connection->id, 'A document could not be delivered and will be tried again.');
			$report->errors[$connection->id] = 'A document could not be delivered and will be tried again.';
			return null;
		}
	}

	/**
	 * Acknowledges, lets the next one go on delivering, and only then deletes
	 * Epistola's copies, so nobody else waits for that. What was not acknowledged comes
	 * again, and its copy has to be there still.
	 */
	private function finish(Feed $feed, int $pauseSeconds, CollectorReport $report): void {
		$acknowledged = $this->acknowledge($feed, $report);
		$this->lease->release($feed->connection->id, $feed->node, $pauseSeconds);
		if ($acknowledged) {
			$this->handler->deleteDelivered($feed->api, $feed->takeCopies());
		}
	}

	/**
	 * Sends an acknowledgement the last collect call did not carry. The contract
	 * acknowledges only on a collect call; what that call returns is left
	 * unacknowledged and comes again next run. True when nothing is left to say.
	 */
	private function acknowledge(Feed $feed, CollectorReport $report): bool {
		if ($feed->toAcknowledge() === null) {
			return true;
		}
		if (!$this->lease->renew($feed->connection->id, $feed->node)) {
			// Another process has taken over, and collects these results again.
			return false;
		}
		try {
			$this->servers->collect($feed, 1);
			return true;
		} catch (EpistolaException|EpistolaUnavailable $e) {
			// Not lost: those results come again and are recognised as delivered.
			$this->unreachable($feed->connection, $e, $report);
			return false;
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
