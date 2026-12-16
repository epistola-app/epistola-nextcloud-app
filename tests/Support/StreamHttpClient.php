<?php

declare(strict_types=1);

namespace OCA\Epistola\Tests\Support;

use OCP\Http\Client\IClient;
use OCP\Http\Client\IResponse;
use PHPUnit\Framework\TestCase;

/**
 * Nextcloud's HTTP client, as far as the app uses it, on PHP's own streams: the
 * real one needs a running Nextcloud. Supports the options HttpEpistolaApi passes:
 * headers, query, body, timeout and stream.
 */
final class StreamHttpClient {
	public static function create(TestCase $test): IClient {
		/** @var IClient&\PHPUnit\Framework\MockObject\Stub $client */
		$client = (new \ReflectionMethod(TestCase::class, 'createStub'))->invoke(null, IClient::class);
		foreach (['get' => 'GET', 'post' => 'POST', 'put' => 'PUT', 'delete' => 'DELETE'] as $method => $verb) {
			$client->method($method)->willReturnCallback(static fn (string $uri, array $options = []): IResponse => self::send($verb, $uri, $options));
		}
		return $client;
	}

	/** @param array<string, mixed> $options */
	private static function send(string $method, string $uri, array $options): IResponse {
		if (is_array($options['query'] ?? null) && $options['query'] !== []) {
			$uri .= (str_contains($uri, '?') ? '&' : '?') . http_build_query($options['query']);
		}
		$headers = [];
		foreach ((array)($options['headers'] ?? []) as $name => $value) {
			$headers[] = $name . ': ' . $value;
		}
		$context = stream_context_create(['http' => [
			'method' => $method,
			'header' => implode("\r\n", $headers),
			'content' => (string)($options['body'] ?? ''),
			'timeout' => (float)($options['timeout'] ?? 30),
			'ignore_errors' => true,
			'protocol_version' => 1.1,
		]]);
		$stream = @fopen($uri, 'r', false, $context);
		if ($stream === false) {
			throw new \RuntimeException('Could not connect to ' . $uri);
		}
		$meta = stream_get_meta_data($stream);
		$status = 0;
		$responseHeaders = [];
		foreach ($meta['wrapper_data'] ?? [] as $line) {
			if (preg_match('#^HTTP/\S+ (\d{3})#', (string)$line, $m) === 1) {
				$status = (int)$m[1];
				$responseHeaders = [];
			} elseif (str_contains((string)$line, ':')) {
				[$name, $value] = explode(':', (string)$line, 2);
				$responseHeaders[strtolower(trim($name))][] = trim($value);
			}
		}
		$body = ($options['stream'] ?? false) === true ? $stream : (string)stream_get_contents($stream);
		if (!is_resource($body)) {
			fclose($stream);
		}

		return new class($status, $responseHeaders, $body) implements IResponse {
			/** @param array<string, list<string>> $headers */
			public function __construct(
				private int $status,
				private array $headers,
				private mixed $body,
			) {
			}

			public function getBody() {
				return $this->body;
			}

			public function getStatusCode(): int {
				return $this->status;
			}

			public function getHeader(string $key): string {
				return implode(', ', $this->headers[strtolower($key)] ?? []);
			}

			public function getHeaders(): array {
				return $this->headers;
			}
		};
	}
}
