<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 ArcaneX
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Webforms\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Dashboard widgets (docs/SCHEMA.md section 26): each person's pinned forms, and a switch on a folder for
 * whether its forms show in the Recent responses widget.
 */
class Version001400Date20261202000000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 * @param array<string, mixed> $options
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		$changed = false;

		if (!$schema->hasTable('advforms_form_pins')) {
			$table = $schema->createTable('advforms_form_pins');
			$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'length' => 20]);
			$table->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$table->addColumn('form_id', Types::BIGINT, ['notnull' => true, 'length' => 20]);
			$table->addColumn('target', Types::STRING, ['notnull' => true, 'length' => 16]);
			$table->addColumn('position', Types::INTEGER, ['notnull' => true, 'default' => 0]);
			$table->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'length' => 20]);
			$table->setPrimaryKey(['id']);
			$table->addUniqueIndex(['user_id', 'form_id'], 'advforms_pin_pair');
			$table->addIndex(['user_id'], 'advforms_pin_user');
			$table->addIndex(['form_id'], 'advforms_pin_form');
			$changed = true;
		}

		if ($schema->hasTable('advforms_folders')) {
			$folders = $schema->getTable('advforms_folders');
			if (!$folders->hasColumn('dashboard')) {
				// On for every folder that exists: a person opts out, nothing disappears by itself.
				$folders->addColumn('dashboard', Types::SMALLINT, ['notnull' => true, 'default' => 1]);
				$changed = true;
			}
		}
		return $changed ? $schema : null;
	}
}
