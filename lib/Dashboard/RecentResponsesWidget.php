<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 ArcaneX
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Webforms\Dashboard;

use OCA\Webforms\AppInfo\Application;
use OCP\Dashboard\IButtonWidget;
use OCP\Dashboard\IIconWidget;
use OCP\Dashboard\IWidget;
use OCP\Dashboard\Model\WidgetButton;
use OCP\IL10N;
use OCP\Util;

/**
 * The latest responses on every form the person can open (docs/SCHEMA.md section 26.1). The widget draws its own
 * rows (src/dashboard.ts), because the Dashboard's own item list opens every link in a new tab. A row names the
 * form and the time and opens that response, and never carries an answer or who gave it.
 */
class RecentResponsesWidget implements IWidget, IIconWidget, IButtonWidget {
	public function __construct(
		private readonly IL10N $l,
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
		Util::addScript(Application::APP_ID, Application::APP_ID . '-dashboard');
		Util::addStyle(Application::APP_ID, Application::APP_ID . '-dashboard');
	}

	/**
	 * @return list<WidgetButton>
	 */
	public function getWidgetButtons(string $userId): array {
		return [new WidgetButton(WidgetButton::TYPE_MORE, $this->links->app(), $this->l->t('Open Forms'))];
	}
}
