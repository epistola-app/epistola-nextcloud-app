<?php

declare(strict_types=1);

namespace OCA\Epistola\Controller;

use OCA\Epistola\AppInfo\Application;
use OCA\Epistola\Collector\CollectorStatus;
use OCA\Epistola\Connection\Connection;
use OCA\Epistola\Connection\ConnectionRepository;
use OCA\Epistola\Connection\InvalidConnection;
use OCA\Epistola\Connection\OrganisationDetails;
use OCA\Epistola\Epistola\EpistolaApiFactory;
use OCA\Epistola\Epistola\EpistolaException;
use OCA\Epistola\Epistola\EpistolaUnavailable;
use OCA\Epistola\Generation\EmbeddedForms;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\PasswordConfirmationRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IL10N;
use OCP\IRequest;

/** Connection settings. Administrators only: no attribute lifts that default. */
final class AdminController extends Controller {
	public function __construct(
		IRequest $request,
		private readonly ConnectionRepository $connections,
		private readonly EpistolaApiFactory $apiFactory,
		private readonly CollectorStatus $status,
		private readonly EmbeddedForms $forms,
		private readonly IL10N $l,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[FrontpageRoute(verb: 'GET', url: '/api/admin/connections')]
	public function list(): JSONResponse {
		return new JSONResponse(array_map(fn (Connection $c): array => $this->describe($c), $this->connections->all()));
	}

	/**
	 * @param array<string, string> $organisation
	 */
	#[PasswordConfirmationRequired]
	#[FrontpageRoute(verb: 'PUT', url: '/api/admin/connections/{id}')]
	public function save(string $id, string $label, string $baseUrl, string $tenant, #[\SensitiveParameter] string $apiKey = '', ?string $environment = null, array $organisation = [], bool $deleteAfterDownload = true, bool $formInNextcloud = true): JSONResponse {
		try {
			$saved = $this->connections->save(new Connection(
				$id,
				$label,
				trim($baseUrl),
				trim($tenant),
				trim($apiKey),
				$environment !== null && trim($environment) !== '' ? trim($environment) : null,
				OrganisationDetails::fromArray($organisation),
				$deleteAfterDownload,
				$formInNextcloud,
			));
		} catch (InvalidConnection $e) {
			return new JSONResponse(['message' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}
		return new JSONResponse($this->describe($saved));
	}

	/** Tries the connection as saved: can it read catalogs and environments? */
	#[FrontpageRoute(verb: 'POST', url: '/api/admin/connections/{id}/test')]
	public function test(string $id): JSONResponse {
		$connection = $this->connections->find($id);
		if ($connection === null || !$connection->isComplete()) {
			return new JSONResponse(['ok' => false, 'message' => $this->l->t('Save a URL, tenant and API key first.')]);
		}
		$api = $this->apiFactory->forConnection($connection);
		try {
			$catalogs = $api->listCatalogs();
			$environments = $api->listEnvironments();
		} catch (EpistolaException $e) {
			$message = match ($e->status) {
				301, 302, 303, 307, 308 => $this->l->t('This URL redirects to another address. Enter the address it redirects to, such as the one with https.'),
				401 => $this->l->t('Epistola did not accept the API key.'),
				403 => $this->l->t('The API key may not read catalogs or templates. Give its application the CATALOG_VIEW, TEMPLATE_VIEW, DOCUMENT_GENERATE and DOCUMENT_VIEW permissions.'),
				404 => $this->l->t('Epistola does not know this tenant, or the URL does not point at its API.'),
				default => $this->l->t('Epistola answered %1$s: %2$s', [(string)$e->status, $e->title ?? '']),
			};
			return new JSONResponse(['ok' => false, 'message' => $message]);
		} catch (EpistolaUnavailable $e) {
			if ($e->localAddress) {
				return new JSONResponse(['ok' => false, 'message' => $this->l->t('Nextcloud does not connect to addresses on the local network. If Epistola runs there, set allow_local_remote_servers to true in config.php.')]);
			}
			return new JSONResponse(['ok' => false, 'message' => $this->l->t('Epistola could not be reached at this URL.')]);
		}
		return new JSONResponse([
			'ok' => true,
			'catalogs' => array_map(static fn ($c): string => $c->name, $catalogs),
			'environments' => array_map(static fn ($e): string => $e->key, $environments),
			// Whether Epistola goes along with the form inside Nextcloud, and the address it has to allow.
			'formEmbedding' => $connection->formInNextcloud ? $this->forms->embedding($connection) : null,
			'origin' => $this->forms->ownOrigin(),
			'environmentKnown' => $connection->environment === null || in_array($connection->environment, array_map(static fn ($e): string => $e->key, $environments), true),
		]);
	}

	/** @return array<string, mixed> a connection as the settings page shows it: never its key */
	private function describe(Connection $connection): array {
		return [
			'id' => $connection->id,
			'label' => $connection->label,
			'baseUrl' => $connection->baseUrl,
			'tenant' => $connection->tenant,
			'hasApiKey' => $connection->apiKey() !== '',
			'environment' => $connection->environment,
			'organisation' => $connection->organisation->toArray(),
			'deleteAfterDownload' => $connection->deleteAfterDownload,
			'formInNextcloud' => $connection->formInNextcloud,
			'collector' => $this->status->get($connection->id),
		];
	}
}
