<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 ArcaneX
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Webforms\Dashboard;

use OCA\Webforms\Service\DashboardService;
use OCP\Dashboard\IAPIWidgetV2;
use OCP\Dashboard\IButtonWidget;
use OCP\Dashboard\IIconWidget;
use OCP\Dashboard\IReloadableWidget;
use OCP\Dashboard\Model\WidgetButton;
use OCP\Dashboard\Model\WidgetItem;
use OCP\Dashboard\Model\WidgetItems;
use OCP\IDateTimeFormatter;
use OCP\IL10N;

/**
 * The latest responses on every form the person can open (docs/SCHEMA.md section 26.1). A row names the form and
 * the time and opens that response. It never carries an answer or who gave it.
 */
class RecentResponsesWidget implements IAPIWidgetV2, IIconWidget, IButtonWidget, IReloadableWidget {
	public function __construct(
		private readonly IL10N $l,
		private readonly IDateTimeFormatter $time,
		private readonly DashboardService $service,
		private readonly DashboardLinks $links,
	) {
	}

	public function getId(): string {
		return 'webforms_recent_responses';
	}

	public function getTitle(): string {
		return $this->l->t('Recent form responses');
	}

	public function getOrder(): int {
		return 40;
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
		$rows = $this->service->recentResponses($userId, $since !== null && ctype_digit($since) ? (int)$since : null, $limit);
		$items = [];
		foreach ($rows as $row) {
			$parts = [];
			if ($row['isNew']) {
				$parts[] = $this->l->t('New');
			}
			if ($row['waiting']) {
				$parts[] = $this->l->t('Waiting list');
			}
			$parts[] = $this->time->formatTimeSpan($row['submittedAt'], null, $this->l);
			$items[] = new WidgetItem(
				$row['title'],
				implode(' · ', $parts),
				$this->links->response($row['formId'], $row['entryId']),
				$this->links->icon(),
				(string)$row['entryId'],
			);
		}
		return new WidgetItems($items, $this->l->t('No responses yet'));
	}
}
