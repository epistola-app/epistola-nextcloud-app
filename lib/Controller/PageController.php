<?php

declare(strict_types=1);

namespace OCA\Epistola\Controller;

use OCA\Epistola\AppInfo\Application;
use OCA\Epistola\Epistola\EpistolaException;
use OCA\Epistola\Epistola\EpistolaUnavailable;
use OCA\Epistola\Generation\EmbeddedForms;
use OCA\Epistola\Generation\JobNotFound;
use OCA\Epistola\Generation\JobTracker;
use OCA\Epistola\Storage\DocumentWriter;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\ContentSecurityPolicy;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserSession;
use OCP\Util;

final class PageController extends Controller {
	public function __construct(
		IRequest $request,
		private readonly IInitialState $initialState,
		private readonly IUserSession $userSession,
		private readonly DocumentWriter $writer,
		private readonly JobTracker $jobs,
		private readonly EmbeddedForms $forms,
		private readonly IURLGenerator $urlGenerator,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/** Start a document: choose a template, a recipient and a folder. */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'GET', url: '/')]
	public function index(?int $folderId = null): TemplateResponse {
		// Files sends the folder the person was in; show it only if they may write there.
		$user = $this->userSession->getUser();
		$folder = $user !== null && $folderId !== null ? $this->writer->chosenFolder($user, $folderId) : null;
		$this->initialState->provideInitialState('start', [
			'folderId' => $folder?->getId(),
			'folderPath' => $user !== null && $folder !== null ? $this->writer->displayPath($user, $folder) : null,
		]);
		Util::addScript(Application::APP_ID, 'epistola-main');
		return new TemplateResponse(Application::APP_ID, 'main');
	}

	/**
	 * Epistola's form, in this page when Epistola allows that, else as a page of its
	 * own (ADR 0007). Every load gets a fresh link, as a link works once and for
	 * minutes. Whoever has no form to complete here goes to the return page, which
	 * says what became of the document.
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	#[FrontpageRoute(verb: 'GET', url: '/form/{connectionId}/{requestId}')]
	public function form(string $connectionId, string $requestId): TemplateResponse|RedirectResponse {
		$user = $this->userSession->getUser();
		try {
			$formUrl = $user !== null ? $this->jobs->ask($user, $connectionId, $requestId)->formUrl : null;
		} catch (JobNotFound|EpistolaException|EpistolaUnavailable) {
			$formUrl = null;
		}
		if ($formUrl === null) {
			return new RedirectResponse($this->urlGenerator->linkToRoute('epistola.page.returned', ['connectionId' => $connectionId, 'epistolaRequestId' => $requestId]));
		}
		$origin = $this->forms->frameOrigin($connectionId, $formUrl);
		if ($origin === null) {
			return new RedirectResponse($formUrl);
		}

		$this->initialState->provideInitialState('form', [
			'connectionId' => $connectionId,
			'requestId' => $requestId,
			'formUrl' => $formUrl,
		]);
		Util::addScript(Application::APP_ID, 'epistola-form');
		$response = new TemplateResponse(Application::APP_ID, 'main');
		$policy = new ContentSecurityPolicy();
		$policy->addAllowedFrameDomain($origin);
		$response->setContentSecurityPolicy($policy);
		return $response;
	}

	/**
	 * Where Epistola's form sends the person back (ADR 0007). The parameters are
	 * not trusted: the page asks for the job, and the job is shown only to the
	 * user its sealed destination names.
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'GET', url: '/return/{connectionId}')]
	public function returned(string $connectionId, string $epistolaRequestId = '', string $epistolaRequestStatus = ''): TemplateResponse {
		$this->initialState->provideInitialState('return', [
			'connectionId' => $connectionId,
			'requestId' => $epistolaRequestId,
			'reportedStatus' => $epistolaRequestStatus,
		]);
		Util::addScript(Application::APP_ID, 'epistola-return');
		return new TemplateResponse(Application::APP_ID, 'main');
	}
}
