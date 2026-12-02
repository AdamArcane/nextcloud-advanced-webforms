<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 ArcaneX
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Webforms\Actions\Ports;

/**
 * Nextcloud Deck, seen as the Deck action needs it (docs/SCHEMA.md section 25). Everything runs as the
 * given account, so Deck's own permission checks decide what is allowed.
 */
interface DeckPort {
	/** Whether the Deck app is installed and enabled. */
	public function isAvailable(): bool;

	/**
	 * The boards the user may add cards to: not archived, and with edit rights.
	 *
	 * @return list<array{id: int, title: string, color: string}>
	 * @throws DeckFailure
	 */
	public function writableBoards(string $userId): array;

	/**
	 * What a form needs to know about one board the user can add cards to: its lists and labels.
	 *
	 * @return array{stacks: list<array{id: int, title: string}>, labels: list<array{id: int, title: string, color: string}>}
	 * @throws DeckFailure `deck_not_found`, `deck_forbidden` (no edit rights) or `deck_archived`
	 */
	public function board(int $boardId, string $userId): array;

	/**
	 * Add a card at the end of a list.
	 *
	 * @param string|null $due a day as `YYYY-MM-DD`, or null for no due date
	 * @param list<int> $labelIds labels of the board; one that no longer exists is left off
	 * @return int the new card's id
	 * @throws DeckFailure
	 */
	public function addCard(int $boardId, int $stackId, string $title, string $description, ?string $due, array $labelIds, string $userId): int;
}
