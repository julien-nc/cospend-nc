<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Cospend\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Schema\ColumnType;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Enlarge the bill comment column to store longer text.
 * The app layer enforces a hard limit of Application::MAX_COMMENT_LENGTH characters.
 */
class Version040402Date20261206100000 extends SimpleMigrationStep {

	/**
	 * @param IOutput $output
	 * @param Closure $schemaClosure The `\Closure` returns a `ISchemaWrapper`
	 * @param array $options
	 * @return null|ISchemaWrapper
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		$schemaChanged = false;

		if ($schema->hasTable('cospend_bills')) {
			$commentColumn = $schema->getTable('cospend_bills')->getColumn('comment');
			if ($commentColumn->getType() !== ColumnType::Text) {
				$commentColumn->setType(ColumnType::Text)
					->setNotnull(false)
					->setLength(null)
					->setDefault(null);
				$schemaChanged = true;
			}
		}

		return $schemaChanged ? $schema : null;
	}
}
