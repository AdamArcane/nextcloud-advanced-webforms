<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 ArcaneX
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Webforms\Dashboard;

use OCP\IURLGenerator;

/**
 * The addresses the Dashboard widgets need from the server (docs/SCHEMA.md section 26): the app and its icon. The rows'
 * own links are made in the browser (src/dashboard/rows.ts).
 */
class DashboardLinks {
	public function __construct(
		private readonly IURLGenerator $urls,
	) {
	}

	public function app(): string {
		return $this->urls->linkToRouteAbsolute('webforms.page.index');
	}

	/**
	 * The header icon. The Dashboard draws it as an image and inverts it in the dark theme, so it has to be the black
	 * one: `app-black.svg` is black and `app.svg` (the menu icon, which Nextcloud draws on a dark circle) is white, and a white one turned black on a dark Dashboard.
	 */
	public function icon(): string {
		return $this->urls->getAbsoluteURL($this->urls->imagePath('webforms', 'app-black.svg'));
	}
}
