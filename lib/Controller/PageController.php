<?php

declare(strict_types=1);

namespace OCA\Epistola\Controller;

use OCA\Epistola\AppInfo\Application;
use OCA\Epistola\Storage\DocumentWriter;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\IRequest;
use OCP\IUserSession;
use OCP\Util;

final class PageController extends Controller {
	public function __construct(
		IRequest $request,
		private readonly IInitialState $initialState,
		private readonly IUserSession $userSession,
		private readonly DocumentWriter $writer,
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
