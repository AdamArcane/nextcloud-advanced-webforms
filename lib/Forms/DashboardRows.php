<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 ArcaneX
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Webforms\Forms;

/**
 * The decisions behind the Dashboard widgets (docs/SCHEMA.md section 26), kept free of the framework so they
 * can be tested: which forms Recent responses looks at, and what a pinned form's row says and opens.
 */
final class DashboardRows {
	/** What a pinned row opens. */
	public const OPEN_RESPONSES = 'responses';
	public const OPEN_FORM = 'form';
	public const OPEN_BUILDER = 'builder';

	/** What a pinned row's second line says. The widget words these in the person's language. */
	public const LABEL_NEW = 'new';
	public const LABEL_RESPONSES = 'responses';
	public const LABEL_FILL_IN = 'fill_in';
	public const LABEL_DRAFT = 'draft';
	public const LABEL_CLOSED = 'closed';
	public const LABEL_OPENS = 'opens';
	public const LABEL_FULL = 'full';

	/** Most responses Recent responses ever returns, whatever the Dashboard asks for. */
	public const MAX_RESPONSES = 50;
	/** Most pins a person has (section 26.2). */
	public const MAX_PINS = 20;

	/**
	 * The forms Recent responses looks at (section 26.1): the ones the person can open that are not archived,
	 * and are not in a folder they switched off (section 26.3). A form in no folder is always in.
	 *
	 * @param list<array{id: int, archived: bool}> $forms the forms the person can open
	 * @param array<int, int> $folderOf form id to the id of the person's folder for it, when it is in one
	 * @param array<int, true> $hiddenFolders ids of the person's folders that are off the Dashboard
	 * @return list<int>
	 */
	public static function responseFormIds(array $forms, array $folderOf, array $hiddenFolders): array {
		$ids = [];
		foreach ($forms as $form) {
			if ($form['archived']) {
				continue;
			}
			$folder = $folderOf[$form['id']] ?? null;
			if ($folder !== null && isset($hiddenFolders[$folder])) {
				continue;
			}
			$ids[] = $form['id'];
		}
		return $ids;
	}

	/**
	 * How many rows to ask the database for: what the Dashboard wants, within what is allowed.
	 */
	public static function limit(int $asked): int {
		return max(1, min(self::MAX_RESPONSES, $asked));
	}

	/**
	 * Whether a response is new for the person: it came after the moment they last opened the form's
	 * responses, or they never did (section 26.1).
	 */
	public static function isNew(int $submittedAt, ?int $seenAt): bool {
		return $seenAt === null || $submittedAt > $seenAt;
	}

	/**
	 * What a pinned row says and opens (section 26.2). It never gives a link that leads nowhere.
	 *
	 * @param string $target `responses` or `form`
	 * @param bool $canEdit the person is an Editor or the owner, the only ones who can open the builder
	 * @param string $status `draft`, `published` or `closed`
	 * @param string|null $availability the form's `Availability` state while it is published, else null
	 * @param bool $waitlist the form keeps taking responses at its limit, on a waiting list
	 * @param bool $hasAddress the form has a link or custom address to open
	 * @return array{open: string, label: string, count: int, at: int|null} `count` goes with the labels
	 *         `new` and `responses`, `at` (unix seconds) with `opens`
	 */
	public static function pinnedRow(string $target, bool $canEdit, string $status, ?string $availability, bool $waitlist, bool $hasAddress, int $newCount, int $responses, ?int $opensAt): array {
		if ($target !== 'form') {
			return self::responses($newCount, $responses);
		}
		if ($status === 'draft') {
			return ['open' => $canEdit ? self::OPEN_BUILDER : self::OPEN_RESPONSES, 'label' => self::LABEL_DRAFT, 'count' => 0, 'at' => null];
		}
		if ($status === 'closed') {
			return ['open' => self::OPEN_RESPONSES, 'label' => self::LABEL_CLOSED, 'count' => 0, 'at' => null];
		}
		if (!$hasAddress) {
			return self::responses($newCount, $responses);
		}
		return match ($availability) {
			Availability::ENDED => ['open' => self::OPEN_RESPONSES, 'label' => self::LABEL_CLOSED, 'count' => 0, 'at' => null],
			Availability::SCHEDULED => ['open' => self::OPEN_RESPONSES, 'label' => self::LABEL_OPENS, 'count' => 0, 'at' => $opensAt],
			Availability::FULL => $waitlist
				? ['open' => self::OPEN_FORM, 'label' => self::LABEL_FILL_IN, 'count' => 0, 'at' => null]
				: ['open' => self::OPEN_RESPONSES, 'label' => self::LABEL_FULL, 'count' => 0, 'at' => null],
			default => ['open' => self::OPEN_FORM, 'label' => self::LABEL_FILL_IN, 'count' => 0, 'at' => null],
		};
	}

	/**
	 * @return array{open: string, label: string, count: int, at: int|null}
	 */
	private static function responses(int $newCount, int $responses): array {
		return $newCount > 0
			? ['open' => self::OPEN_RESPONSES, 'label' => self::LABEL_NEW, 'count' => $newCount, 'at' => null]
			: ['open' => self::OPEN_RESPONSES, 'label' => self::LABEL_RESPONSES, 'count' => $responses, 'at' => null];
	}
}
