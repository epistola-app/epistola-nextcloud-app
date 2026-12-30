<?php

declare(strict_types=1);

namespace OCA\Epistola\Collector;

use OCA\Epistola\Connection\Connection;
use OCA\Epistola\Epistola\ClientIdentity;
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
 * Each server of a Nextcloud is a node, and gets its own part of a connection's
 * results (ADR 0013). One process at a time collects for a node (ADR 0012). Three
 * start it: a page someone waits on takes a short [turn], the
 * background job delivers what is waiting, and `occ epistola:collect` can go on
 * listening, waiting a little longer each time nothing comes, up to a limit.
 *
 * A result is acknowledged once it is handled, whatever became of it, and not
 * before. One that fails is tried again later, and does not hold up the documents
 * behind it: those are delivered, but not acknowledged, because Epistola's cursor
 * would pass the one that failed (see [Backlog]). After [MAX_ATTEMPTS], and no
 * sooner than [GIVE_UP_SECONDS] after the first, it is given up.
 *
 * Epistola gives a node's part to the others a minute after it last asked, and an
 * acknowledgement counts for every part a node has at that moment, also one it got
 * just then, with results nobody has seen. So servers do not let each other go
 * quiet: whoever collects does it for the quiet ones too, under their names, and
 * asks for them before it acknowledges.
 *
 * @psalm-type Feed = array{connection: Connection, node: string, api: EpistolaApi, ack: ?int, sent: ?int, delete: list<string>, others: array<string, true>}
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
	/** After missing two turns, a server's part is collected by another one. */
	public const QUIET_SECONDS = 5;
	/** Well within the minute after which Epistola gives a node's part away. */
	private const ASK_AGAIN_SECONDS = 30;
	/** Longer ago than this, Epistola may have given this node's part away. */
	private const MEMBER_SECONDS = 45;
	/** Longer ago than this, it certainly has. */
	private const GONE_SECONDS = 120;
	private const IDLE_PAUSES = [1.0, 2.0, 4.0, 8.0, 10.0];

	public function __construct(
		private readonly EpistolaApiFactory $apiFactory,
		private readonly ResultHandler $handler,
		private readonly DeliveryLease $lease,
		private readonly CollectorStatus $status,
		private readonly ClientIdentity $identity,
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
			$feed = $this->feed($connection, $this->identity->nodeId());
			if (!$this->enter($feed, $paced, $report)) {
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
				foreach (array_keys($active) as $id) {
					$forOthers = $this->collectForQuietServers($active[$id], $drainDeadline, $report);
					$result = $this->drain($active[$id], $drainDeadline, $report);
					if ($result === null) {
						// Unreachable, or a result keeps failing: leave it for the next run.
						$state = $active[$id];
						unset($active[$id]);
						$this->finish($state, self::PAUSE_AFTER_FAILURE_SECONDS, $report);
						continue;
					}
					$handled += $result + $forOthers;
					if ($result === 0 && $active[$id]['ack'] === $active[$id]['sent']) {
						// Listening, with nobody's document waiting.
						$this->handler->deleteDelivered($active[$id]['api'], $active[$id]['delete']);
						$active[$id]['delete'] = [];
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
			foreach ($active as $state) {
				$this->finish($state, self::PAUSE_SECONDS, $report);
			}
		}
		return $report;
	}

	/** @return Feed */
	private function feed(Connection $connection, string $node): array {
		return ['connection' => $connection, 'node' => $node, 'api' => $this->apiFactory->forConnection($connection, $node), 'ack' => null, 'sent' => null, 'delete' => [], 'others' => []];
	}

	/**
	 * Takes this server's lease. A server that comes back, or is new, gets part of
	 * what the others had, and with it any result they are handling right now. So it
	 * waits until none of them is.
	 *
	 * @param Feed $feed
	 */
	private function enter(array $feed, bool $paced, CollectorReport $report): bool {
		$connection = $feed['connection'];
		if (!$this->lease->acquire($connection->id, $feed['node'], $paced)) {
			return false;
		}
		$nodes = $this->lease->nodes($connection->id);
		$others = array_keys($this->others($nodes, $feed['node']));
		if ($others === [] || ($nodes[$feed['node']]->seenAt ?? 0) > $this->time->getTime() - self::MEMBER_SECONDS) {
			return true;
		}
		$held = [];
		$pause = 1;
		$entered = false;
		try {
			foreach ($others as $node) {
				if (!$this->lease->acquire($connection->id, $node, false)) {
					return false;
				}
				$held[] = $node;
			}
			$this->ask($feed);
			$entered = true;
		} catch (EpistolaException|EpistolaUnavailable $e) {
			$this->unreachable($connection, $e, $report);
			$pause = self::PAUSE_AFTER_FAILURE_SECONDS;
		} finally {
			foreach ($held as $node) {
				$this->lease->release($connection->id, $node, 0);
			}
			if (!$entered) {
				$this->lease->release($connection->id, $feed['node'], $pause);
			}
		}
		return $entered;
	}

	/**
	 * The other servers Epistola may still count, or that are at work.
	 *
	 * @param array<string, Node> $nodes
	 * @return array<string, Node>
	 */
	private function others(array $nodes, string $self): array {
		$gone = $this->time->getTime() - self::GONE_SECONDS;
		return array_filter($nodes, static fn (Node $node): bool => $node->id !== $self && ($node->held || $node->seenAt > $gone));
	}

	/**
	 * Nobody may be waiting on another server any more, or it was stopped. Its
	 * results do not wait for it.
	 *
	 * @param Feed $feed
	 */
	private function collectForQuietServers(array $feed, int $deadline, CollectorReport $report): int {
		$connection = $feed['connection'];
		$handled = 0;
		foreach ($this->others($this->lease->nodes($connection->id), $feed['node']) as $node) {
			$now = $this->time->getTime();
			if ($node->held || $node->seenAt > $now - self::QUIET_SECONDS || $now >= $deadline || !$this->lease->acquire($connection->id, $node->id, true)) {
				continue;
			}
			$quiet = $this->feed($connection, $node->id);
			$pause = self::PAUSE_AFTER_FAILURE_SECONDS;
			try {
				$result = $this->drain($quiet, $deadline, $report);
				if ($result !== null) {
					$handled += $result;
					$pause = self::PAUSE_SECONDS;
				}
			} finally {
				$this->finish($quiet, $pause, $report);
			}
		}
		return $handled;
	}

	/**
	 * Before each call that may change what a node has: no other server may drop out
	 * between collecting results and acknowledging them, however long that took.
	 *
	 * @param Feed $feed
	 */
	private function keepOthers(array &$feed): void {
		$nodes = $this->lease->nodes($feed['connection']->id);
		$feed['others'] += array_fill_keys(array_keys($this->others($nodes, $feed['node'])), true);
		foreach (array_keys($feed['others']) as $id) {
			$seenAt = $nodes[$id]->seenAt ?? 0;
			if ($seenAt > 0 && $seenAt <= $this->time->getTime() - self::ASK_AGAIN_SECONDS) {
				$this->ask($this->feed($feed['connection'], (string)$id));
			}
		}
	}

	/**
	 * Asks for a node's results only to be counted. They are not acknowledged, so
	 * they come again.
	 *
	 * @param Feed $feed
	 */
	private function ask(array $feed): void {
		$this->lease->seen($feed['connection']->id, $feed['node'], $feed['api']->collect(null, 1)->partitions);
	}

	/**
	 * Collects and handles until the feed has nothing more or time is up.
	 *
	 * @param Feed $state
	 * @return ?int how many results were handled, or null to stop this connection
	 */
	private function drain(array &$state, int $deadline, CollectorReport $report): ?int {
		$backlog = $this->lease->backlog($state['connection']->id, $state['node']);
		$before = $backlog->toArray();
		try {
			return $this->drainWith($backlog, $state, $deadline, $report);
		} finally {
			// Once, not per result.
			// A process that dies before it does no harm: a file that is there already
			// is recognised.
			if ($backlog->toArray() !== $before) {
				$this->lease->keepBacklog($state['connection']->id, $state['node'], $backlog);
			}
		}
	}

	/** @param Feed $state */
	private function drainWith(Backlog $backlog, array &$state, int $deadline, CollectorReport $report): ?int {
		$connection = $state['connection'];
		$handled = 0;
		$failures = 0;
		do {
			if (!$this->lease->renew($connection->id, $state['node'])) {
				return null;
			}
			try {
				$this->keepOthers($state);
				// Acknowledged once, not on every call: Epistola applies it to all the
				// partitions this node has at that moment, which may by then include
				// some of a node that stopped, with results nobody has handled yet.
				$batch = $state['api']->collect($state['ack'] !== $state['sent'] ? $state['ack'] : null, self::BATCH_SIZE + $backlog->size());
			} catch (EpistolaException|EpistolaUnavailable $e) {
				$this->unreachable($connection, $e, $report);
				return null;
			}
			$state['sent'] = $state['ack'];
			$this->lease->seen($connection->id, $state['node'], $batch->partitions);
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
					if (!$this->lease->renew($connection->id, $state['node'])) {
						return null;
					}
					try {
						$outcome = $this->handler->handle($connection, $state['api'], $result);
						$failures = 0;
					} catch (\Throwable $e) {
						$enough = $backlog->failed($result->sequence, $this->time->getTime(), self::MAX_ATTEMPTS, self::GIVE_UP_SECONDS);
						$this->logger->warning('Could not deliver a generated document; it will be tried again', ['connection' => $connection->id, 'requestId' => $result->requestId, 'attempt' => $backlog->attempts($result->sequence), 'error' => Failure::describe($e)]);
						if (!$enough) {
							$this->status->failed($connection->id, 'A document could not be delivered and will be tried again.');
							$report->errors[$connection->id] = 'A document could not be delivered and will be tried again.';
							$held = true;
							if (++$failures >= self::MAX_FAILURES_IN_A_ROW || $backlog->size() >= self::MAX_BACKLOG) {
								// Not one document but Epistola or the storage of all.
								return null;
							}
							continue;
						}
						$outcome = $this->handler->giveUp($connection, $result);
					}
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
				$state['ack'] = $result->sequence;
				$backlog->forget($result->sequence);
				if ($connection->deleteAfterDownload && $deletable && $result->documentId !== null) {
					$state['delete'][] = $result->documentId;
				}
			}
			if ($held && ($new === 0 || $backlog->size() >= self::MAX_BACKLOG)) {
				return $handled;
			}
		} while ($batch->hasMore && $this->time->getTime() < $deadline);
		return $handled;
	}

	/**
	 * Acknowledges, lets the next one go on delivering, and only then deletes
	 * Epistola's copies, so nobody else waits for that. What was not acknowledged comes
	 * again, and its copy has to be there still.
	 *
	 * @param Feed $state
	 */
	private function finish(array $state, int $pauseSeconds, CollectorReport $report): void {
		$acknowledged = $this->acknowledge($state, $report);
		$this->lease->release($state['connection']->id, $state['node'], $pauseSeconds);
		if ($acknowledged) {
			$this->handler->deleteDelivered($state['api'], $state['delete']);
		}
	}

	/**
	 * Sends an acknowledgement the last collect call did not carry. The contract
	 * acknowledges only on a collect call; what that call returns is left
	 * unacknowledged and comes again next run. True when nothing is left to say.
	 *
	 * @param Feed $state
	 */
	private function acknowledge(array $state, CollectorReport $report): bool {
		if ($state['ack'] === $state['sent']) {
			return true;
		}
		if (!$this->lease->renew($state['connection']->id, $state['node'])) {
			// Another process has taken over, and collects these results again.
			return false;
		}
		try {
			$this->keepOthers($state);
			$this->lease->seen($state['connection']->id, $state['node'], $state['api']->collect($state['ack'], 1)->partitions);
			return true;
		} catch (EpistolaException|EpistolaUnavailable $e) {
			// Not lost: those results come again and are recognised as delivered.
			$this->unreachable($state['connection'], $e, $report);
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
