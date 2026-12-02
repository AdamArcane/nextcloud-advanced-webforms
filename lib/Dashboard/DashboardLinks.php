<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 ArcaneX
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Webforms\Dashboard;

use OCP\IURLGenerator;

/**
 * The addresses the Dashboard rows open (docs/SCHEMA.md section 26): pages of the app, and a form's own link.
 */
class DashboardLinks {
	public function __construct(
		private readonly IURLGenerator $urls,
	) {
	}

	public function app(): string {
		return $this->urls->linkToRouteAbsolute('webforms.page.index');
	}

	public function responses(int $formId): string {
		return $this->app() . '#/f/' . $formId . '/responses';
	}

	public function response(int $formId, int $entryId): string {
		return $this->app() . '#/f/' . $formId . '/responses/' . $entryId;
	}

	public function builder(int $formId): string {
		return $this->app() . '#/f/' . $formId;
	}

	/**
	 * The form itself, filled in inside the Forms app so the person stays in Nextcloud's own page
	 * (docs/SCHEMA.md section 26.7). It is not the public link: asking the router for the public page by name
	 * answered the site's front page, and the public page has no Nextcloud header anyway.
	 */
	public function fill(int $formId): string {
		return $this->app() . '#/f/' . $formId . '/fill';
	}

	public function icon(): string {
		return $this->urls->getAbsoluteURL($this->urls->imagePath('webforms', 'app-dark.svg'));
	}
}
