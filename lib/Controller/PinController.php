<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 ArcaneX
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Webforms\Controller;

use OCA\Webforms\AppInfo\Application;
use OCA\Webforms\Exception\ForbiddenException;
use OCA\Webforms\Exception\NotFoundException;
use OCA\Webforms\Exception\ValidationException;
use OCA\Webforms\Service\PinService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * The caller's own pins on the Dashboard (docs/SCHEMA.md section 26.4).
 */
class PinController extends Controller {
	public function __construct(
		IRequest $request,
		private readonly PinService $service,
		private readonly IUserSession $userSession,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/** Pin a form, or change what an existing pin does. */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'PUT', url: '/api/v1/forms/{id}/pin', requirements: ['id' => '\d+'])]
	public function pin(int $id, string $target = 'responses'): JSONResponse {
		return $this->guard(fn (): JSONResponse => new JSONResponse($this->service->pin($this->userId(), $id, $target)));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'DELETE', url: '/api/v1/forms/{id}/pin', requirements: ['id' => '\d+'])]
	public function unpin(int $id): JSONResponse {
		return $this->guard(function () use ($id): JSONResponse {
			$this->service->unpin($this->userId(), $id);
			return new JSONResponse(['ok' => true]);
		});
	}

	/**
	 * @param list<mixed> $formIds
	 */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'PUT', url: '/api/v1/pins/order')]
	public function order(array $formIds = []): JSONResponse {
		return $this->guard(function () use ($formIds): JSONResponse {
			$this->service->reorder($this->userId(), array_values(array_map(static fn (mixed $id): int => is_numeric($id) ? (int)$id : 0, $formIds)));
			return new JSONResponse(['ok' => true]);
		});
	}

	private function userId(): string {
		// #[NoAdminRequired] still requires a logged-in user, so this is set.
		return (string)$this->userSession->getUser()?->getUID();
	}

	/**
	 * @param callable(): JSONResponse $action
	 */
	private function guard(callable $action): JSONResponse {
		try {
			return $action();
		} catch (NotFoundException) {
			return new JSONResponse(['error' => 'not_found'], Http::STATUS_NOT_FOUND);
		} catch (ForbiddenException) {
			return new JSONResponse(['error' => 'forbidden'], Http::STATUS_FORBIDDEN);
		} catch (ValidationException $e) {
			return new JSONResponse(['error' => 'validation', 'errors' => $e->getErrors()], Http::STATUS_UNPROCESSABLE_ENTITY);
		}
	}
}
