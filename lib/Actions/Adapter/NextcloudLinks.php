<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 ArcaneX
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Webforms\Actions\Adapter;

use OCA\Webforms\Actions\Ports\LinkPort;
use OCP\IURLGenerator;

/**
 * The same address the Flow entity gives for a response, built from the server's own URL settings. A
 * background job has no request, so the address comes from `overwrite.cli.url`.
 */
final class NextcloudLinks implements LinkPort {
	public function __construct(private readonly IURLGenerator $urls) {
	}

	public function responseUrl(int $formId, int $entryId): string {
		return $this->urls->linkToRouteAbsolute('webforms.page.index') . '#/f/' . $formId . '/responses/' . $entryId;
	}
}
