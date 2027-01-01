<?php

declare(strict_types=1);

namespace OCA\Epistola\Epistola;

use OCA\Epistola\Epistola\Model\CatalogRef;
use OCA\Epistola\Epistola\Model\CollectedBatch;
use OCA\Epistola\Epistola\Model\CollectedResult;
use OCA\Epistola\Epistola\Model\JobState;
use OCA\Epistola\Epistola\Model\Partitions;
use OCA\Epistola\Vendor\Epistola\Client\Auth\Credentials;
use OCA\Epistola\Vendor\Epistola\Client\Contract\ContractMediaTypes;
use OCA\Epistola\Vendor\Epistola\Client\Http\Transport;
use OCA\Epistola\Vendor\Epistola\Client\Identity\ClientIdentity;
use OCA\Epistola\Vendor\Epistola\Client\Internal\ApiClient;
use OCA\Epistola\Vendor\Epistola\Client\Internal\Json;
use OCA\Epistola\Vendor\Epistola\Client\Model\CollectMeta;
use OCA\Epistola\Vendor\Epistola\Client\Model\CollectRequest;
use OCA\Epistola\Vendor\Epistola\Client\Model\GenerationResult;

/**
 * One call to the collect feed, with an acknowledgement of our choice.
 *
 * The client has a collector of its own, which acknowledges a batch when all of it was
 * handled. Ours decides per result, and one batch can be handled by several processes
 * (ADR 0012, 0013), so it needs the single call. The client has no public operation for
 * that yet. Until it has, this uses two of its internal classes, which is safe as long
 * as the app ships one exact version (ADR 0014).
 */
final readonly class CollectFeed {
	private ApiClient $client;

	public function __construct(string $baseUrl, ClientIdentity $identity, #[\SensitiveParameter] Credentials $credentials, Transport $transport) {
		$this->client = new ApiClient($baseUrl, $identity, $credentials, $transport);
	}

	public function collect(string $tenant, ?int $acknowledgeUpTo, int $limit): CollectedBatch {
		$response = $this->client->send(
			'collectGenerationResults',
			'POST',
			'/tenants/{tenantKey}/generation/collect',
			ContractMediaTypes::VENDOR_NDJSON . ', application/problem+json',
			path: ['tenantKey' => $tenant],
			// lz4 and zstd are not standard PHP extensions (ADR 0003).
			headers: ['Accept-Encoding' => 'gzip'],
			body: new CollectRequest($acknowledgeUpTo, $limit),
			contentType: ContractMediaTypes::VENDOR_JSON,
		);
		return self::parse($response->contents());
	}

	/**
	 * Reads a collect response: one result per line, the meta line last. The body is
	 * decoded here if the HTTP client left it compressed.
	 */
	public static function parse(#[\SensitiveParameter] string $body): CollectedBatch {
		if (str_starts_with($body, "\x1f\x8b")) {
			$body = @gzdecode($body);
			if ($body === false) {
				throw new EpistolaUnavailable('The collect feed sent a gzip body that does not decode');
			}
		}

		$results = [];
		foreach (explode("\n", $body) as $line) {
			if (trim($line) === '') {
				continue;
			}
			try {
				$node = Json::decode($line);
				if (!$node instanceof \stdClass) {
					throw new \UnexpectedValueException();
				}
				if (($node->_meta ?? null) === true) {
					$meta = CollectMeta::fromJson($node);
					usort($results, static fn (CollectedResult $a, CollectedResult $b): int => $a->sequence <=> $b->sequence);
					return new CollectedBatch($results, $meta->hasMore, new Partitions($meta->partitions->total, $meta->partitions->mine, $meta->partitions->hash));
				}
				$results[] = self::result(GenerationResult::fromJson($node));
			} catch (\JsonException|\TypeError|\UnexpectedValueException) {
				throw new EpistolaUnavailable('The collect feed sent a line that is not what the contract describes');
			}
		}
		// The meta line comes last. Without it the stream was cut off, and acting on
		// part of it would acknowledge what was never seen whole.
		throw new EpistolaUnavailable('The collect feed ended without its meta line');
	}

	private static function result(GenerationResult $result): CollectedResult {
		$reason = $result->cancelReason;
		return new CollectedResult(
			sequence: $result->sequence,
			requestId: $result->requestId,
			batchId: $result->batchId,
			state: JobState::of($result->status),
			documentId: $result->documentId,
			correlationId: $result->correlationId,
			catalog: new CatalogRef($result->registry, $result->namespace, $result->catalogKey),
			templateKey: $result->templateKey,
			filename: $result->filename,
			error: $result->error,
			cancelReason: $reason instanceof \BackedEnum ? $reason->value : $reason,
		);
	}
}
