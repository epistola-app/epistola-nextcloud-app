<?php

declare(strict_types=1);

namespace OCA\Epistola\Generation;

use OCA\Epistola\Connection\Connection;
use OCA\Epistola\Connection\ConnectionRepository;
use OCA\Epistola\Epistola\EpistolaApiFactory;
use OCA\Epistola\Epistola\EpistolaException;
use OCA\Epistola\Epistola\EpistolaUnavailable;
use OCA\Epistola\Support\Failure;
use OCP\IURLGenerator;
use Psr\Log\LoggerInterface;

/**
 * Whether Epistola's form is shown inside Nextcloud (ADR 0007, contract ADR 0011):
 * when the connection wants it and Epistola allows it. Epistola is asked each time, so it starts to work as soon as somebody
 * allows it there. Any doubt means a page of its own, which always works.
 */
class EmbeddedForms {
	private const ORIGIN = '#^(https?)://([a-z0-9._-]+|\[[0-9a-f:.]+\])(?::(\d{1,5}))?(?:[/?\#]|$)#i';
	private const DEFAULT_PORTS = ['http' => '80', 'https' => '443'];

	public function __construct(
		private readonly ConnectionRepository $connections,
		private readonly EpistolaApiFactory $apiFactory,
		private readonly IURLGenerator $urlGenerator,
		private readonly LoggerInterface $logger,
	) {
	}

	/** The origin to frame [formUrl] from, or null when the form has to be a page of its own. */
	public function frameOrigin(string $connectionId, #[\SensitiveParameter] string $formUrl): ?string {
		$connection = $this->connections->find($connectionId);
		// Not the API's address: people may reach Epistola at another one than Nextcloud does.
		$origin = self::originOf($formUrl);
		return $connection !== null && $connection->formInNextcloud && $origin !== null && $this->embedding($connection) === FormEmbedding::Allowed ? $origin : null;
	}

	public function embedding(Connection $connection): FormEmbedding {
		try {
			$origins = $this->apiFactory->forConnection($connection)->formEmbedOrigins();
		} catch (EpistolaException|EpistolaUnavailable $e) {
			$this->logger->warning('Epistola did not say whether its form may be shown inside Nextcloud', ['connection' => $connection->id, 'error' => Failure::describe($e)]);
			return FormEmbedding::Unknown;
		}
		if ($origins === null) {
			return FormEmbedding::NotSupported;
		}
		return in_array($this->ownOrigin(), array_map(self::originOf(...), $origins), true) ? FormEmbedding::Allowed : FormEmbedding::NotAllowed;
	}

	/** This Nextcloud as a browser names it, such as `https://cloud.example.org`. */
	public function ownOrigin(): string {
		return self::originOf($this->urlGenerator->getAbsoluteURL('/')) ?? throw new \LogicException('Nextcloud has no address');
	}

	/** Strict, because it ends up in a content security policy. */
	private static function originOf(#[\SensitiveParameter] string $url): ?string {
		if (preg_match(self::ORIGIN, $url, $match) !== 1) {
			return null;
		}
		$scheme = strtolower($match[1]);
		$port = $match[3] ?? '';
		return $scheme . '://' . strtolower($match[2]) . ($port === '' || $port === self::DEFAULT_PORTS[$scheme] ? '' : ':' . $port);
	}
}
