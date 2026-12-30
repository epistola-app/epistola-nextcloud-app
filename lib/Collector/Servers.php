<?php

declare(strict_types=1);

namespace OCA\Epistola\Collector;

use OCA\Epistola\Connection\Connection;
use OCA\Epistola\Epistola\ClientIdentity;
use OCA\Epistola\Epistola\EpistolaApiFactory;
use OCA\Epistola\Epistola\EpistolaException;
use OCA\Epistola\Epistola\EpistolaUnavailable;
use OCA\Epistola\Epistola\Model\CollectedBatch;
use OCP\AppFramework\Utility\ITimeFactory;

/**
 * The servers of one Nextcloud, each a node of Epistola with a share of the
 * results (ADR 0013).
 *
 * Epistola expects nodes that ask all the time. When one has not asked for
 * [SILENCE_SECONDS], the others get its share, at once. Ours ask only while someone
 * waits, which would go wrong in three ways. There is a rule against each:
 *
 * 1. The results of a silent server would wait that long. So the others collect for
 *    it: [quiet] and [standInFor].
 * 2. An acknowledgement counts for all a node has at that moment. A share that came
 *    with the same call has results nobody has seen, and they would be lost
 *    (epistola-suite#1610). So no share moves to a node that is collecting:
 *    [collect] asks for the others first.
 * 3. A server that comes back gets part of what the others have, and with it any
 *    result they are handling. So it waits until they are done: [enter].
 *
 * With one server, none of this does anything.
 */
class Servers {
	/** After so long without a call, Epistola gives a node's share to the others. */
	private const SILENCE_SECONDS = 60;
	/** Rule 1: after missing two turns. */
	public const QUIET_SECONDS = 5;
	/** Rule 2: in time, also when the call is slow. */
	private const ASK_AGAIN_SECONDS = self::SILENCE_SECONDS / 2;
	/** Rule 3: until then this server surely still has its share. */
	private const STILL_IN_SECONDS = self::SILENCE_SECONDS - 15;
	/** From then on a server surely has no share any more. */
	private const GONE_SECONDS = self::SILENCE_SECONDS * 2;

	public function __construct(
		private readonly DeliveryLease $lease,
		private readonly EpistolaApiFactory $apiFactory,
		private readonly ClientIdentity $identity,
		private readonly ITimeFactory $time,
	) {
	}

	/**
	 * Starts collecting for this server, with its lease. Null when another process
	 * does, or when this server has to wait before it can take part again.
	 *
	 * @throws EpistolaException|EpistolaUnavailable
	 */
	public function enter(Connection $connection, bool $paced): ?Feed {
		$feed = $this->standInFor($connection, $this->identity->nodeId(), $paced);
		if ($feed === null) {
			return null;
		}
		$nodes = $this->lease->nodes($connection->id);
		$others = $this->others($nodes, $feed->node);
		if ($others === [] || $this->secondsSince($nodes[$feed->node] ?? null) < self::STILL_IN_SECONDS) {
			return $feed;
		}

		$pause = ResultCollector::PAUSE_AFTER_FAILURE_SECONDS;
		$held = [];
		try {
			// With everyone's lease, nobody is handling anything during this call.
			foreach ($others as $node) {
				if (!$this->lease->acquire($connection->id, $node->id, false)) {
					$pause = 1;
					return null;
				}
				$held[] = $node->id;
			}
			$this->ask($connection, $feed->node);
			$pause = null;
			return $feed;
		} finally {
			foreach ($held as $node) {
				$this->lease->release($connection->id, $node, 0);
			}
			if ($pause !== null) {
				$this->lease->release($connection->id, $feed->node, $pause);
			}
		}
	}

	/** @return list<string> the servers nobody collects for now, though Epistola may have results for them */
	public function quiet(Feed $feed): array {
		$quiet = array_filter(
			$this->others($this->lease->nodes($feed->connection->id), $feed->node),
			fn (Node $node): bool => !$node->held && $this->secondsSince($node) >= self::QUIET_SECONDS,
		);
		return array_column($quiet, 'id');
	}

	/** Collects for a server under its own node id and lease; null when another process does. */
	public function standInFor(Connection $connection, string $node, bool $paced = true): ?Feed {
		if (!$this->lease->acquire($connection->id, $node, $paced)) {
			return null;
		}
		return new Feed($connection, $node, $this->apiFactory->forConnection($connection, $node));
	}

	/**
	 * Acknowledges what the feed has handled, once, and gets what comes next.
	 *
	 * @throws EpistolaException|EpistolaUnavailable
	 */
	public function collect(Feed $feed, int $limit): CollectedBatch {
		$this->keepOthersIn($feed);
		$batch = $feed->api->collect($feed->toAcknowledge(), $limit);
		$feed->acknowledged();
		$this->lease->seen($feed->connection->id, $feed->node, $batch->partitions);
		return $batch;
	}

	/** Those that took part at an earlier call count too, however long ago that was. */
	private function keepOthersIn(Feed $feed): void {
		$nodes = $this->lease->nodes($feed->connection->id);
		$feed->others += array_fill_keys(array_column($this->others($nodes, $feed->node), 'id'), true);
		foreach (array_intersect_key($nodes, $feed->others) as $node) {
			if ($node->seenAt > 0 && $this->secondsSince($node) >= self::ASK_AGAIN_SECONDS) {
				$this->ask($feed->connection, $node->id);
			}
		}
	}

	/** Only to be counted by Epistola: what comes is not acknowledged, and comes again. */
	private function ask(Connection $connection, string $node): void {
		$batch = $this->apiFactory->forConnection($connection, $node)->collect(null, 1);
		$this->lease->seen($connection->id, $node, $batch->partitions);
	}

	/**
	 * The other servers that may have a share, or are at work.
	 *
	 * @param array<string, Node> $nodes
	 * @return list<Node>
	 */
	private function others(array $nodes, string $self): array {
		return array_values(array_filter($nodes, fn (Node $node): bool => $node->id !== $self && ($node->held || $this->secondsSince($node) < self::GONE_SECONDS)));
	}

	private function secondsSince(?Node $node): int {
		return $this->time->getTime() - ($node->seenAt ?? 0);
	}
}
