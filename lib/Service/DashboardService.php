<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 ArcaneX
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Webforms\Service;

use OCA\Webforms\Access\FormAccess;
use OCA\Webforms\Access\Role;
use OCA\Webforms\Db\EntryMapper;
use OCA\Webforms\Db\FolderFormMapper;
use OCA\Webforms\Db\FolderMapper;
use OCA\Webforms\Db\Form;
use OCA\Webforms\Db\FormSeenMapper;
use OCA\Webforms\Db\PinMapper;
use OCA\Webforms\Db\VersionMapper;
use OCA\Webforms\Forms\Availability;
use OCA\Webforms\Forms\DashboardRows;
use OCP\AppFramework\Utility\ITimeFactory;

/**
 * What the Dashboard widgets list (docs/SCHEMA.md section 26). It only reads, and only what the person can
 * already open: every form comes from FormAccess, so a role is never worked out twice. The rows carry no
 * answer, no respondent, no status and no note.
 */
class DashboardService {
	public function __construct(
		private readonly FormAccess $access,
		private readonly EntryMapper $entries,
		private readonly FormSeenMapper $seen,
		private readonly FolderMapper $folders,
		private readonly FolderFormMapper $folderForms,
		private readonly PinMapper $pins,
		private readonly VersionMapper $versions,
		private readonly PolicyService $policy,
		private readonly ITimeFactory $time,
	) {
	}

	/**
	 * The latest responses on the person's forms, newest first (section 26.1).
	 *
	 * @param int|null $sinceId only responses with a larger id, for polling
	 * @return list<array{entryId: int, formId: int, title: string, submittedAt: int, isNew: bool, waiting: bool}>
	 */
	public function recentResponses(string $userId, ?int $sinceId, int $limit): array {
		$access = $this->access->accessible($userId);
		$forms = [];
		$titles = [];
		foreach ($access as $item) {
			$form = $item['form'];
			$forms[] = ['id' => $form->getId(), 'archived' => $form->isArchived()];
			$titles[$form->getId()] = $form->getTitle();
		}
		$ids = array_map(static fn (array $form): int => $form['id'], $forms);
		$hidden = [];
		foreach ($this->folders->findByUser($userId) as $folder) {
			if (!$folder->onDashboard()) {
				$hidden[$folder->getId()] = true;
			}
		}
		$visible = DashboardRows::responseFormIds($forms, $ids === [] ? [] : $this->folderForms->forForms($userId, $ids), $hidden);
		if ($visible === []) {
			return [];
		}

		$entries = $this->entries->findRecent($visible, $sinceId, DashboardRows::limit($limit));
		$seen = $this->seen->forForms($userId, array_values(array_unique(array_map(static fn ($entry): int => $entry->getFormId(), $entries))));
		$rows = [];
		foreach ($entries as $entry) {
			$rows[] = [
				'entryId' => $entry->getId(),
				'formId' => $entry->getFormId(),
				'title' => $titles[$entry->getFormId()] ?? '',
				'submittedAt' => $entry->getSubmittedAt(),
				'isNew' => DashboardRows::isNew($entry->getSubmittedAt(), $seen[$entry->getFormId()] ?? null),
				'waiting' => $entry->isWaitlisted(),
			];
		}
		return $rows;
	}

	/**
	 * The forms the person pinned, in their order, each with what its row says and opens (section 26.2). A pin
	 * of a form they can no longer open, or that is archived, is skipped, not removed.
	 *
	 * @return list<array{formId: int, title: string, open: string, label: string, count: int, at: int|null, address: string|null}>
	 *         `address` is the form's custom address or its link token, for the widget to turn into a URL
	 */
	public function pinnedForms(string $userId, int $limit): array {
		$pins = $this->pins->findByUser($userId);
		if ($pins === []) {
			return [];
		}
		$accessible = [];
		foreach ($this->access->accessible($userId) as $item) {
			$accessible[$item['form']->getId()] = $item;
		}
		$chosen = [];
		foreach ($pins as $pin) {
			$item = $accessible[$pin->getFormId()] ?? null;
			if ($item === null || $item['form']->isArchived()) {
				continue;
			}
			$chosen[] = [$pin, $item['form'], $item['role']];
			if (count($chosen) >= max(1, $limit)) {
				break;
			}
		}
		if ($chosen === []) {
			return [];
		}

		$ids = array_map(static fn (array $row): int => $row[1]->getId(), $chosen);
		$counts = $this->entries->countByForms($ids);
		$waiting = $this->entries->countWaitlistedByForms($ids);
		$new = $this->entries->countNewForUser($userId, $ids);
		$versionIds = [];
		foreach ($chosen as [, $form]) {
			if ($form->getLatestVersionId() !== null) {
				$versionIds[] = $form->getLatestVersionId();
			}
		}
		$versions = $this->versions->findByIds($versionIds);
		$cap = $this->policy->settings()->maxResponsesPerForm();

		$rows = [];
		foreach ($chosen as [$pin, $form, $role]) {
			$responses = $counts[$form->getId()] ?? 0;
			$waitlisted = $waiting[$form->getId()] ?? 0;
			$settings = [];
			$state = null;
			$opensAt = null;
			$latest = $versions[$form->getLatestVersionId() ?? 0] ?? null;
			if ($latest !== null) {
				$definition = $latest->getDefinitionArray()['settings'] ?? [];
				$settings = is_array($definition) ? $definition : [];
				$availability = Availability::of($settings, $this->time->getTime(), $responses - $waitlisted, $cap, $responses);
				$state = $availability['state'];
				$opensAt = $availability['opensAt'];
			}
			$address = $form->getSlug() ?: $form->getPublicToken();
			$row = DashboardRows::pinnedRow(
				$pin->getTarget(),
				$role->atLeast(Role::EDITOR),
				self::statusName($form->getStatus()),
				$state,
				Availability::waitsWhenFull($settings),
				$address !== null && $address !== '',
				$new[$form->getId()] ?? 0,
				$responses,
				$opensAt,
			);
			$rows[] = ['formId' => $form->getId(), 'title' => $form->getTitle(), 'address' => $address ?: null] + $row;
		}
		return $rows;
	}

	private static function statusName(int $status): string {
		return match ($status) {
			Form::STATUS_PUBLISHED => 'published',
			Form::STATUS_CLOSED => 'closed',
			default => 'draft',
		};
	}
}
