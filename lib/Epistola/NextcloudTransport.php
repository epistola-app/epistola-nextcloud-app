<?php

declare(strict_types=1);

namespace OCA\Epistola\Epistola;

use OCA\Epistola\Vendor\Epistola\Client\Http\Request;
use OCA\Epistola\Vendor\Epistola\Client\Http\Response;
use OCA\Epistola\Vendor\Epistola\Client\Http\Transport;
use OCP\Http\Client\IClient;
use OCP\Http\Client\LocalServerException;

/**
 * Sends the requests of Epistola's client with Nextcloud's HTTP client, so that its
 * proxy, certificates and rule on local addresses apply (ADR 0014). That rule is not
 * overridden: an Epistola on the same network needs allow_local_remote_servers, as
 * any other service does.
 */
final readonly class NextcloudTransport implements Transport {
	private const TIMEOUT_SECONDS = 30;
	/** Someone waits for a form to open, and it can open without the answer. */
	private const PING_TIMEOUT_SECONDS = 5;
	/** What is larger goes to a temporary file. */
	private const MEMORY_LIMIT_BYTES = 2 * 1024 * 1024;

	public function __construct(
		private IClient $client,
	) {
	}

	/** @throws EpistolaUnavailable when there is no response */
	public function send(#[\SensitiveParameter] Request $request): Response {
		$options = [
			'headers' => $request->headers,
			'timeout' => $request->method === 'POST' && str_ends_with($request->url, '/ping') ? self::PING_TIMEOUT_SECONDS : self::TIMEOUT_SECONDS,
			'http_errors' => false,
			'allow_redirects' => false,
			// Nextcloud gives any other body as one string, and a document can be large.
			'stream' => str_starts_with($request->headers['Accept'] ?? '', 'application/pdf'),
		];
		if ($request->body !== null) {
			$options['body'] = $request->body;
		}
		try {
			// Not sendRequest(): that one replaces our User-Agent, and throws on an error answer.
			$response = $this->client->request($request->method, $request->url, $options);
			$body = $response->getBody();
		} catch (LocalServerException) {
			throw new EpistolaUnavailable('Nextcloud does not connect to local addresses unless allow_local_remote_servers is set', localAddress: true);
		} catch (\Exception $e) {
			throw new EpistolaUnavailable('Epistola could not be reached: ' . $e->getMessage());
		}

		$headers = [];
		foreach ($response->getHeaders() as $name => $values) {
			$headers[(string)$name] = implode(', ', (array)$values);
		}
		return new Response($response->getStatusCode(), $headers, self::buffer($body));
	}

	/**
	 * The whole body, so that the connection is free again and it can be read twice.
	 *
	 * @param resource|string|null $body
	 * @return resource
	 */
	private static function buffer(#[\SensitiveParameter] $body) {
		$buffer = fopen('php://temp/maxmemory:' . self::MEMORY_LIMIT_BYTES, 'w+b');
		if ($buffer === false) {
			throw new EpistolaUnavailable('Could not buffer an answer of Epistola');
		}
		if (is_resource($body)) {
			$copied = stream_copy_to_stream($body, $buffer) !== false;
			fclose($body);
		} else {
			$copied = fwrite($buffer, (string)$body) === strlen((string)$body);
		}
		if (!$copied) {
			throw new EpistolaUnavailable('Could not buffer an answer of Epistola');
		}
		rewind($buffer);
		return $buffer;
	}
}
