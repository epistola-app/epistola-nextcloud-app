<?php

declare(strict_types=1);

namespace OCA\Epistola\Template;

use OCA\Epistola\Connection\Connection;
use OCA\Epistola\Connection\ConnectionRepository;
use OCA\Epistola\Epistola\EpistolaApiFactory;
use OCA\Epistola\Epistola\EpistolaException;
use OCA\Epistola\Epistola\EpistolaUnavailable;
use OCA\Epistola\Epistola\Model\CatalogRef;
use OCA\Epistola\Support\Failure;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IUser;
use Psr\Log\LoggerInterface;

/**
 * The templates a user can start a document from, over every connection
 * (ADR 0005).
 *
 * Every user sees every template of every connection for now. The mapping of
 * Nextcloud groups to connections, catalogs and environments belongs here when it
 * is built: everything that offers or accepts a template goes through
 * [forUser] or [resolve].
 */
class TemplateCatalogue {
	private const CACHE_SECONDS = 60;
	private const CACHE_VERSION = 2;

	private readonly ICache $cache;

	public function __construct(
		private readonly ConnectionRepository $connections,
		private readonly EpistolaApiFactory $apiFactory,
		ICacheFactory $cacheFactory,
		private readonly LoggerInterface $logger,
	) {
		$this->cache = $cacheFactory->createDistributed('epistola-templates');
	}

	/**
	 * The templates, and the labels of connections that could not be read, so
	 * the picker can say which are missing rather than show fewer in silence.
	 *
	 * @return array{templates: list<TemplateChoice>, unavailable: list<string>}
	 */
	public function forUser(IUser $user): array {
		$templates = [];
		$unavailable = [];
		foreach ($this->connections->usable() as $connection) {
			try {
				array_push($templates, ...$this->ofConnection($connection));
			} catch (EpistolaException|EpistolaUnavailable $e) {
				$this->logger->warning('Could not list the templates of an Epistola connection', ['connection' => $connection->id, 'error' => Failure::describe($e)]);
				$unavailable[] = $connection->label;
			}
		}
		return ['templates' => $templates, 'unavailable' => $unavailable];
	}

	public function resolve(IUser $user, string $connectionId, CatalogRef $catalog, string $templateKey): TemplateChoice {
		$connection = $this->connections->find($connectionId);
		if ($connection === null || !$connection->isComplete()) {
			throw new TemplateNotOffered('The template is not available.');
		}
		foreach ($this->ofConnection($connection) as $choice) {
			if ($choice->catalog == $catalog && $choice->templateKey === $templateKey) {
				return $choice;
			}
		}
		throw new TemplateNotOffered('The template is not available.');
	}

	/** @return list<TemplateChoice> */
	private function ofConnection(Connection $connection): array {
		// The version changes with TemplateChoice's shape: an object cached in an
		// older shape would unserialize with properties left uninitialised.
		$cacheKey = self::CACHE_VERSION . '/' . $connection->id . '/' . ($connection->environment ?? '');
		$cached = $this->cache->get($cacheKey);
		if (is_string($cached)) {
			$restored = @unserialize($cached, ['allowed_classes' => [TemplateChoice::class, CatalogRef::class]]);
			if (is_array($restored)) {
				/** @var list<TemplateChoice> $restored */
				return $restored;
			}
		}

		$api = $this->apiFactory->forConnection($connection);
		$choices = [];
		foreach ($api->listCatalogs() as $catalog) {
			foreach ($api->listTemplates($catalog->ref, $connection->environment) as $template) {
				$release = ReleaseSelector::select($template, $connection->environment);
				if ($release === null) {
					continue;
				}
				$choices[] = new TemplateChoice(
					$connection->id,
					$connection->label,
					$catalog->ref,
					$catalog->name,
					$template->key,
					$template->name,
					$release->ref(),
					$release->draft,
					$connection->environment,
					$template->description,
				);
			}
		}
		$this->cache->set($cacheKey, serialize($choices), self::CACHE_SECONDS);
		return $choices;
	}
}
