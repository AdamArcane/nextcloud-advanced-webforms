<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 ArcaneX
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Webforms\Actions\Ports;

/**
 * Addresses inside the app, for text that goes to other places (docs/SCHEMA.md section 25).
 */
interface LinkPort {
	/** The page that shows one response, as an absolute address. Only people who may read the form can open it. */
	public function responseUrl(int $formId, int $entryId): string;
}
