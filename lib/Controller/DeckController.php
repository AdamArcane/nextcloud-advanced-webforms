<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 ArcaneX
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Webforms\Controller;

use OCA\Webforms\Actions\Ports\DeckFailure;
use OCA\Webforms\Actions\Ports\DeckPort;
use OCA\Webforms\AppInfo\Application;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * What the builder's Deck action needs to let an owner pick a board, a list and labels. Everything is
 * read as the signed-in user, so they only ever see boards Deck lets them add cards to
 * (docs/SCHEMA.md section 25).
 */
class DeckController extends Controller {
	public function __construct(
		IRequest $request,
		private readonly DeckPort $deck,
		private readonly IUserSession $userSession,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/**
	 * The boards the user may add cards to. `available` is false when Deck is not installed.
	 */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/v1/deck/boards')]
	public function boards(): JSONResponse {
		if (!$this->deck->isAvailable()) {
			return new JSONResponse(['available' => false, 'boards' => []]);
		}
		try {
			return new JSONResponse(['available' => true, 'boards' => $this->deck->writableBoards($this->userId())]);
		} catch (DeckFailure $e) {
			return new JSONResponse(['error' => $e->reason], Http::STATUS_BAD_GATEWAY);
		}
	}

	/**
	 * The lists and labels of one board the user may add cards to.
	 */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/v1/deck/boards/{id}')]
	public function board(int $id): JSONResponse {
		try {
			return new JSONResponse($this->deck->board($id, $this->userId()));
		} catch (DeckFailure $e) {
			return new JSONResponse(['error' => $e->reason], match ($e->reason) {
				'deck_error' => Http::STATUS_BAD_GATEWAY,
				'deck_forbidden' => Http::STATUS_FORBIDDEN,
				default => Http::STATUS_NOT_FOUND,
			});
		}
	}

	private function userId(): string {
		return (string)$this->userSession->getUser()?->getUID();
	}
}
