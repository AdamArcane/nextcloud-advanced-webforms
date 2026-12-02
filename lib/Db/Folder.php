<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 ArcaneX
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Webforms\Db;

use OCP\AppFramework\Db\Entity;

/**
 * One person's folder in their list of forms (docs/SCHEMA.md section 24).
 *
 * @method string getUserId()
 * @method void setUserId(string $userId)
 * @method string getName()
 * @method void setName(string $name)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 * @method int getDashboard()
 * @method void setDashboard(int $dashboard)
 */
class Folder extends Entity {
	protected $userId;
	protected $name;
	protected $createdAt;
	/** 1 when its forms show in the Recent responses widget (docs/SCHEMA.md section 26.3), 0 when the person opted out. */
	protected $dashboard = 1;

	public function __construct() {
		$this->addType('userId', 'string');
		$this->addType('name', 'string');
		$this->addType('createdAt', 'integer');
		$this->addType('dashboard', 'integer');
	}

	public function onDashboard(): bool {
		return $this->getDashboard() === 1;
	}
}
