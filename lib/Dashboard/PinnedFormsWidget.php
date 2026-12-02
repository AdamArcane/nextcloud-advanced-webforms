<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 ArcaneX
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Webforms\Dashboard;

use OCA\Webforms\Forms\DashboardRows;
use OCA\Webforms\Service\DashboardService;
use OCP\Dashboard\IAPIWidgetV2;
use OCP\Dashboard\IButtonWidget;
use OCP\Dashboard\IIconWidget;
use OCP\Dashboard\IReloadableWidget;
use OCP\Dashboard\Model\WidgetButton;
use OCP\Dashboard\Model\WidgetItem;
use OCP\Dashboard\Model\WidgetItems;
use OCP\IDateTimeFormatter;
use OCP\IDateTimeZone;
use OCP\IL10N;

/**
 * The forms the person pinned (docs/SCHEMA.md section 26.2). Each pin opens either the form's responses or the form
 * itself for quick entry, as the person chose, and never a link that leads nowhere.
 */
class PinnedFormsWidget implements IAPIWidgetV2, IIconWidget, IButtonWidget, IReloadableWidget {
	public function __construct(
		private readonly IL10N $l,
		private readonly IDateTimeFormatter $time,
		private readonly IDateTimeZone $zone,
		private readonly DashboardService $service,
		private readonly DashboardLinks $links,
	) {
	}

	public function getId(): string {
		return 'webforms_pinned_forms';
	}

	public function getTitle(): string {
		return $this->l->t('Pinned forms');
	}

	public function getOrder(): int {
		return 41;
	}

	public function getIconClass(): string {
		return 'icon-webforms';
	}

	public function getIconUrl(): string {
		return $this->links->icon();
	}

	public function getUrl(): ?string {
		return $this->links->app();
	}

	public function load(): void {
		// Nothing to load: the Dashboard draws the rows itself.
	}

	public function getReloadInterval(): int {
		return 60;
	}

	/**
	 * @return list<WidgetButton>
	 */
	public function getWidgetButtons(string $userId): array {
		return [new WidgetButton(WidgetButton::TYPE_MORE, $this->links->app(), $this->l->t('Open Forms'))];
	}

	public function getItemsV2(string $userId, ?string $since = null, int $limit = 7): WidgetItems {
		$items = [];
		foreach ($this->service->pinnedForms($userId, $limit) as $row) {
			$link = match (true) {
				$row['open'] === DashboardRows::OPEN_FORM && $row['address'] !== null => $this->links->form($row['address']),
				$row['open'] === DashboardRows::OPEN_BUILDER => $this->links->builder($row['formId']),
				default => $this->links->responses($row['formId']),
			};
			$items[] = new WidgetItem($row['title'], $this->subtitle($row), $link, $this->links->icon(), (string)$row['formId']);
		}
		return new WidgetItems($items, $this->l->t('Nothing pinned yet'));
	}

	/**
	 * @param array{label: string, count: int, at: int|null} $row
	 */
	private function subtitle(array $row): string {
		return match ($row['label']) {
			DashboardRows::LABEL_NEW => $this->l->n('%n new response', '%n new responses', $row['count']),
			DashboardRows::LABEL_RESPONSES => $this->l->n('%n response', '%n responses', $row['count']),
			DashboardRows::LABEL_FILL_IN => $this->l->t('Fill in'),
			DashboardRows::LABEL_DRAFT => $this->l->t('Draft'),
			DashboardRows::LABEL_CLOSED => $this->l->t('Closed'),
			DashboardRows::LABEL_FULL => $this->l->t('Full'),
			DashboardRows::LABEL_OPENS => $row['at'] === null
				? $this->l->t('Not open yet')
				: $this->l->t('Opens %s', [$this->time->formatDateTime($row['at'], 'long', 'short', $this->zone->getTimeZone(), $this->l)]),
			default => '',
		};
	}
}
