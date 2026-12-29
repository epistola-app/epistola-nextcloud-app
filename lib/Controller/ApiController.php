<?php

declare(strict_types=1);

namespace OCA\Epistola\Controller;

use OCA\Epistola\AppInfo\Application;
use OCA\Epistola\Context\ContactDirectory;
use OCA\Epistola\Destination\CannotSeal;
use OCA\Epistola\Epistola\EpistolaException;
use OCA\Epistola\Epistola\EpistolaUnavailable;
use OCA\Epistola\Epistola\Model\CatalogRef;
use OCA\Epistola\Generation\DocumentStarter;
use OCA\Epistola\Generation\GenerationMode;
use OCA\Epistola\Generation\InvalidDestination;
use OCA\Epistola\Generation\JobNotFound;
use OCA\Epistola\Generation\JobTracker;
use OCA\Epistola\Generation\NoRoom;
use OCA\Epistola\Generation\ProofRefused;
use OCA\Epistola\Generation\StartDocument;
use OCA\Epistola\Support\Failure;
use OCA\Epistola\Template\TemplateCatalogue;
use OCA\Epistola\Template\TemplateNotOffered;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/** What the app's pages ask for. Every call acts for the signed-in user. */
final class ApiController extends Controller {
	public function __construct(
		IRequest $request,
		private readonly IUserSession $userSession,
		private readonly TemplateCatalogue $catalogue,
		private readonly ContactDirectory $contacts,
		private readonly DocumentStarter $starter,
		private readonly JobTracker $jobs,
		private readonly IL10N $l,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/templates')]
	public function templates(): JSONResponse {
		return new JSONResponse($this->catalogue->forUser($this->user()));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/contacts')]
	public function contacts(string $q = ''): JSONResponse {
		return new JSONResponse(mb_strlen(trim($q)) < 2 ? [] : $this->contacts->search(trim($q)));
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 30, period: 60)]
	#[FrontpageRoute(verb: 'POST', url: '/api/documents')]
	public function start(string $connectionId, string $catalog, string $templateKey, #[\SensitiveParameter] int $folderId, #[\SensitiveParameter] ?string $recipientId = null): JSONResponse {
		try {
			$started = $this->starter->start($this->user(), new StartDocument(
				$connectionId,
				CatalogRef::fromString($catalog),
				$templateKey,
				$folderId,
				$recipientId !== '' ? $recipientId : null,
				GenerationMode::Interactive,
			));
		} catch (TemplateNotOffered|\InvalidArgumentException) {
			return $this->problem(Http::STATUS_NOT_FOUND, $this->l->t('This template is not available.'));
		} catch (InvalidDestination) {
			return $this->problem(Http::STATUS_BAD_REQUEST, $this->l->t('Choose a folder you can create files in.'));
		} catch (NoRoom) {
			return $this->problem(Http::STATUS_INSUFFICIENT_STORAGE, $this->l->t('There is not enough storage left in this folder. Free up space, or choose another folder.'));
		} catch (CannotSeal $e) {
			$this->logger->error('Could not seal a destination', ['error' => Failure::describe($e)]);
			return $this->problem(Http::STATUS_INTERNAL_SERVER_ERROR, $this->l->t('The document could not be started. Ask your administrator to check the Epistola app.'));
		} catch (EpistolaException|EpistolaUnavailable $e) {
			return $this->epistolaProblem($e);
		}
		return new JSONResponse([
			'connectionId' => $started->connectionId,
			'requestId' => $started->requestId,
			'nextUrl' => $started->nextUrl,
			'proof' => $started->proof,
		], Http::STATUS_CREATED);
	}

	/** Asks Epistola whose job this is and where it stands. A page needs it once at most. */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	#[FrontpageRoute(verb: 'POST', url: '/api/jobs/{connectionId}/{requestId}/ask')]
	public function askJob(string $connectionId, string $requestId): JSONResponse {
		try {
			return new JSONResponse($this->jobs->ask($this->user(), $connectionId, $requestId));
		} catch (JobNotFound) {
			return $this->problem(Http::STATUS_NOT_FOUND, $this->l->t('This document was not found.'));
		} catch (EpistolaException|EpistolaUnavailable $e) {
			return $this->epistolaProblem($e);
		}
	}

	/** What a waiting page repeats: looks in Nextcloud only, and may deliver for everyone (ADR 0012). */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/jobs/check')]
	public function checkJob(#[\SensitiveParameter] string $proof): JSONResponse {
		try {
			return new JSONResponse($this->jobs->check($this->user(), $proof));
		} catch (ProofRefused) {
			return $this->problem(Http::STATUS_GONE, $this->l->t('This document was not found.'));
		}
	}

	private function user(): IUser {
		$user = $this->userSession->getUser();
		if ($user === null) {
			throw new \LogicException('The framework lets no anonymous request through to this controller');
		}
		return $user;
	}

	private function epistolaProblem(EpistolaException|EpistolaUnavailable $e): JSONResponse {
		$this->logger->warning('An Epistola call failed', ['error' => Failure::describe($e)]);
		if ($e instanceof EpistolaException && $e->status === Http::STATUS_UNPROCESSABLE_ENTITY && $e->detail !== null) {
			// Epistola explains what it refused, such as a return URL it does not allow.
			return $this->problem(Http::STATUS_BAD_GATEWAY, $this->l->t('Epistola refused the document: %s', [$e->detail]));
		}
		return $this->problem(Http::STATUS_BAD_GATEWAY, $this->l->t('Epistola could not be reached. Try again later.'));
	}

	/** @param Http::STATUS_* $status */
	private function problem(int $status, string $message): JSONResponse {
		return new JSONResponse(['message' => $message], $status);
	}
}
