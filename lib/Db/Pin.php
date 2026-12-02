<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 ArcaneX
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Webforms\Db;

use OCP\AppFramework\Db\Entity;

/**
 * A form one person pinned to their Dashboard, and what a click on it does (docs/SCHEMA.md section 26.2).
 *
 * @method string getUserId()
 * @method void setUserId(string $userId)
 * @method int getFormId()
 * @method void setFormId(int $formId)
 * @method string getTarget()
 * @method void setTarget(string $target)
 * @method int getPosition()
 * @method void setPosition(int $position)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 */
class Pin extends Entity {
	/** A click opens the form's responses. */
	public const TARGET_RESPONSES = 'responses';
	/** A click opens the form itself, for quick entry. */
	public const TARGET_FORM = 'form';

	// No starting values on purpose: an Entity only writes the properties that were changed, and setting one to the
	// value it already holds is not a change, so a default of 'responses' left `target` out of the insert.
	protected $userId;
	protected $formId;
	protected $target;
	protected $position;
	protected $createdAt;

	public function __construct() {
		$this->addType('userId', 'string');
		$this->addType('formId', 'integer');
		$this->addType('target', 'string');
		$this->addType('position', 'integer');
		$this->addType('createdAt', 'integer');
	}

	public static function isTarget(string $target): bool {
		return $target === self::TARGET_RESPONSES || $target === self::TARGET_FORM;
	}
}
