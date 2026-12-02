<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 ArcaneX
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Webforms\Controller;

use OCA\Webforms\AppInfo\Application;
use OCA\Webforms\Service\DashboardService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * What the Dashboard widgets list (docs/SCHEMA.md section 26). The widgets draw their own rows, because the Dashboard's
 * own item list opens every link in a new tab, and read them from here. The caller's own forms only, and no answers.
 */
class DashboardController extends Controller {
	public function __construct(
		IRequest $request,
		private readonly DashboardService $service,
		private readonly IUserSession $userSession,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/** The latest responses, newest first. `since` is a response id: only larger ones are returned. */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/v1/dashboard/recent-responses')]
	public function recentResponses(int $limit = 7, ?int $since = null): JSONResponse {
		return new JSONResponse(['rows' => $this->service->recentResponses($this->userId(), $since, $limit)]);
	}

	/** The person's pinned forms, in their order, each with what its row says and opens. */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/v1/dashboard/pinned-forms')]
	public function pinnedForms(int $limit = 7): JSONResponse {
		return new JSONResponse(['rows' => $this->service->pinnedForms($this->userId(), $limit)]);
	}

	private function userId(): string {
		// #[NoAdminRequired] still requires a logged-in user, so this is set.
		return (string)$this->userSession->getUser()?->getUID();
	}
}
