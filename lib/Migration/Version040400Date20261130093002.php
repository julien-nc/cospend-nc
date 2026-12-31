<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Cospend\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Add indexes for the federation lookup paths.
 * The unique indexes are safe because Version040400Date20261130093001
 * removed the pre-existing duplicate rows and repaired the legacy schema
 * left by the original Version020001Date20240901171117.
 */
class Version040400Date20261130093002 extends SimpleMigrationStep {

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

		if ($schema->hasTable('cospend_shares')) {
			$table = $schema->getTable('cospend_shares');
			if (!$table->hasIndex('cospend_shares_federated')) {
				// NULL cloud IDs (public link shares) are considered distinct by the DB
				$table->addUniqueIndex(['project_id', 'user_cloud_id'], 'cospend_shares_federated');
				$schemaChanged = true;
			}
		}

		if ($schema->hasTable('cospend_invitations')) {
			$table = $schema->getTable('cospend_invitations');
			if (!$table->hasIndex('cospend_invitations_project')) {
				$table->addUniqueIndex(['user_id', 'remote_server_url', 'remote_project_id'], 'cospend_invitations_project');
				$schemaChanged = true;
			}
			if (!$table->hasIndex('cospend_invitations_token')) {
				$table->addIndex(['remote_server_url', 'remote_project_id', 'access_token'], 'cospend_invitations_token');
				$schemaChanged = true;
			}
		}

		return $schemaChanged ? $schema : null;
	}
}
