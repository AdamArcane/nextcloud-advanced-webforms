<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 ArcaneX
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Webforms\Actions\Adapter;

use OCA\Webforms\Actions\Ports\DeckFailure;
use OCA\Webforms\Actions\Ports\DeckPort;
use OCP\App\IAppManager;
use OCP\IUserSession;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Talks to the Deck app through its own services, as the form owner (docs/SCHEMA.md section 25).
 * Deck has no public PHP interface for writing, so every call is wrapped: a change in Deck shows up as a
 * clear failure in the delivery log, never as a failed submission.
 *
 * Deck's card service checks rights for the signed-in account, and a background job has none. So for the
 * length of one write the permission service is told to act as the owner, then cleared again. Reads name
 * the account explicitly and need none of that.
 */
final class NextcloudDeck implements DeckPort {
	private const NS = 'OCA\\Deck\\';
	/** Deck's own numbers for what a person may do on a board. */
	private const READ = 0;
	private const EDIT = 1;

	public function __construct(
		private readonly IAppManager $apps,
		private readonly ContainerInterface $container,
		private readonly IUserSession $session,
		private readonly LoggerInterface $logger,
	) {
	}

	public function isAvailable(): bool {
		return $this->apps->isInstalled('deck') && class_exists(self::NS . 'Service\\CardService');
	}

	public function writableBoards(string $userId): array {
		if (!$this->isAvailable()) {
			return [];
		}
		try {
			$boards = [];
			foreach ($this->container->get(self::NS . 'Db\\BoardMapper')->findAllForUser($userId, -1, false) as $board) {
				if ((int)$board->getDeletedAt() === 0 && !$board->getArchived() && $this->can((int)$board->getId(), self::EDIT, $userId)) {
					$boards[] = ['id' => (int)$board->getId(), 'title' => (string)$board->getTitle(), 'color' => (string)$board->getColor()];
				}
			}
			return $boards;
		} catch (\Throwable $e) {
			throw $this->fail($e);
		}
	}

	public function board(int $boardId, string $userId): array {
		try {
			$board = $this->container->get(self::NS . 'Db\\BoardMapper')->find($boardId);
			if (!$this->can($boardId, self::READ, $userId)) {
				throw new DeckFailure('deck_not_found');
			}
			if (!$this->can($boardId, self::EDIT, $userId)) {
				throw new DeckFailure('deck_forbidden');
			}
			if ($board->getArchived() || (int)$board->getDeletedAt() > 0) {
				throw new DeckFailure('deck_archived');
			}
			$stacks = [];
			foreach ($this->container->get(self::NS . 'Db\\StackMapper')->findAll($boardId) as $stack) {
				if ((int)$stack->getDeletedAt() === 0) {
					$stacks[] = ['id' => (int)$stack->getId(), 'title' => (string)$stack->getTitle()];
				}
			}
			$labels = [];
			foreach ($this->container->get(self::NS . 'Db\\LabelMapper')->findAll($boardId) as $label) {
				$labels[] = ['id' => (int)$label->getId(), 'title' => (string)$label->getTitle(), 'color' => (string)$label->getColor()];
			}
			return ['stacks' => $stacks, 'labels' => $labels];
		} catch (\Throwable $e) {
			throw $this->fail($e);
		}
	}

	public function addCard(int $boardId, int $stackId, string $title, string $description, ?string $due, array $labelIds, string $userId): int {
		try {
			$info = $this->board($boardId, $userId);
			if (!in_array($stackId, array_column($info['stacks'], 'id'), true)) {
				throw new DeckFailure('deck_not_found');
			}
			$known = array_column($info['labels'], 'id');
			return $this->actingAs($userId, function () use ($stackId, $title, $description, $due, $labelIds, $known, $userId): int {
				$cards = $this->container->get(self::NS . 'Service\\CardService');
				$card = $cards->create($title, $stackId, 'plain', $this->nextOrder($stackId), $userId, $description, $due);
				foreach ($labelIds as $labelId) {
					// A label deleted since the form was published is left off, not a failure.
					if (in_array($labelId, $known, true)) {
						$cards->assignLabel((int)$card->getId(), $labelId);
					}
				}
				return (int)$card->getId();
			});
		} catch (\Throwable $e) {
			throw $this->fail($e);
		}
	}

	private function can(int $boardId, int $permission, string $userId): bool {
		try {
			$permissions = $this->container->get(self::NS . 'Service\\PermissionService')->getPermissions($boardId, $userId);
		} catch (\Throwable) {
			return false;
		}
		return ($permissions[$permission] ?? false) === true;
	}

	/** The position after the last card of a list, as Deck's own app puts a new card. */
	private function nextOrder(int $stackId): int {
		$order = -1;
		foreach ($this->container->get(self::NS . 'Db\\CardMapper')->findAll($stackId) as $card) {
			$order = max($order, (int)$card->getOrder());
		}
		return $order + 1;
	}

	/**
	 * @template T
	 * @param callable(): T $work
	 * @return T
	 */
	private function actingAs(string $userId, callable $work): mixed {
		if ($this->session->getUser()?->getUID() === $userId) {
			return $work();
		}
		$permissions = $this->container->get(self::NS . 'Service\\PermissionService');
		$permissions->setUserId($userId);
		try {
			return $work();
		} finally {
			// Nobody, so that nothing later in this process acts as the owner by accident.
			$permissions->setUserId('');
		}
	}

	/**
	 * Deck's own error types decide whether trying again can help.
	 */
	private function fail(\Throwable $e): DeckFailure {
		if ($e instanceof DeckFailure) {
			return $e;
		}
		$name = (new \ReflectionClass($e))->getShortName();
		if ($name === 'NoPermissionException') {
			return new DeckFailure('deck_forbidden');
		}
		if ($name === 'DoesNotExistException' || $name === 'NotFoundException') {
			return new DeckFailure('deck_not_found');
		}
		if ($name === 'StatusException' && stripos($e->getMessage(), 'archived') !== false) {
			return new DeckFailure('deck_archived');
		}
		if ($name === 'BadRequestException' || $name === 'StatusException') {
			// Deck refused the values (a title that is too long, a bad date).
			return new DeckFailure('deck_rejected', false, mb_substr($e->getMessage(), 0, 200));
		}
		$this->logger->warning('Advanced Webforms could not use Deck', ['exception' => $e, 'app' => 'webforms']);
		return new DeckFailure('deck_error', true, mb_substr($e->getMessage(), 0, 200));
	}
}
