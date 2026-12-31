<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Cospend\Migration;

use Closure;
use OCA\Cospend\Db\Share;
use OCP\DB\ISchemaWrapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\DB\Types;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Remove pre-existing duplicate federated shares and invitations so that the
 * following migration can safely add unique indexes on the same column sets.
 * Duplicates are detected the way the database itself will compare the unique
 * index columns, otherwise rows considered distinct here could still make the
 * index creation fail.
 *
 * Instances which ran the original Version020001Date20240901171117 have the
 * legacy federation schema it shipped with: cospend_shares has remote_user_id
 * but no user_cloud_id or state, and cospend_invitations has token but no
 * access_token, remote_project_name or inviter columns. Those columns were
 * never written because the 3.0.0 code could not use them, so only the
 * structure needs to be repaired before the dedupe and index creation.
 */
class Version040400Date20261130093001 extends SimpleMigrationStep {

	public function __construct(
		private IDBConnection $connection,
	) {
	}

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		$schemaChanged = false;

		if ($schema->hasTable('cospend_shares')) {
			$table = $schema->getTable('cospend_shares');
			if (!$table->hasColumn('user_cloud_id')) {
				$table->addColumn('user_cloud_id', Types::STRING, [
					'notnull' => false,
					'default' => null,
					'length' => 255,
				]);
				$schemaChanged = true;
			}
			if (!$table->hasColumn('state')) {
				$table->addColumn('state', Types::SMALLINT, [
					'notnull' => false,
					'length' => 5,
					'unsigned' => true,
					'default' => null,
				]);
				$schemaChanged = true;
			}
		}

		if ($schema->hasTable('cospend_invitations')) {
			$table = $schema->getTable('cospend_invitations');
			if (!$table->hasColumn('access_token')) {
				$table->addColumn('access_token', Types::STRING, [
					'notnull' => false,
					'default' => null,
					'length' => 64,
				]);
				$schemaChanged = true;
			}
			if (!$table->hasColumn('remote_project_name')) {
				$table->addColumn('remote_project_name', Types::STRING, [
					'notnull' => false,
					'default' => null,
					'length' => 300,
				]);
				$schemaChanged = true;
			}
			if (!$table->hasColumn('inviter_cloud_id')) {
				$table->addColumn('inviter_cloud_id', Types::STRING, [
					'notnull' => false,
					'default' => null,
					'length' => 255,
				]);
				$schemaChanged = true;
			}
			if (!$table->hasColumn('inviter_display_name')) {
				$table->addColumn('inviter_display_name', Types::STRING, [
					'notnull' => false,
					'default' => null,
					'length' => 255,
				]);
				$schemaChanged = true;
			}
		}

		return $schemaChanged ? $schema : null;
	}

	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options) {
		$sharesRemoved = $this->removeDuplicates('cospend_shares', ['project_id', 'user_cloud_id'], ['type' => Share::TYPE_FEDERATION]);
		$invitationsRemoved = $this->removeDuplicates('cospend_invitations', ['user_id', 'remote_server_url', 'remote_project_id'], []);

		if ($sharesRemoved > 0 || $invitationsRemoved > 0) {
			$output->info('Cospend federation cleanup: removed ' . $sharesRemoved . ' duplicate share(s) and ' . $invitationsRemoved . ' duplicate invitation(s)');
		}
	}

	/**
	 * Delete all but the oldest row of each group of duplicate rows
	 *
	 * @param string $tableName
	 * @param string[] $keyColumns columns identifying a duplicate group
	 * @param array<string, string> $where exact-match filters applied to the selection
	 * @return int number of deleted rows
	 */
	private function removeDuplicates(string $tableName, array $keyColumns, array $where): int {
		$caseInsensitive = $this->isComparisonCaseInsensitive($tableName);

		$qb = $this->connection->getQueryBuilder();
		$qb->select('id', ...$keyColumns)
			->from($tableName)
			// keep the first row of each group, oldest id first
			->orderBy('id', 'ASC');
		foreach ($where as $column => $value) {
			$qb->where($qb->expr()->eq($column, $qb->createNamedParameter($value, IQueryBuilder::PARAM_STR)));
		}
		$result = $qb->executeQuery();

		$seen = [];
		$idsToDelete = [];
		while ($row = $result->fetch()) {
			$keyValues = [];
			foreach ($keyColumns as $column) {
				$keyValues[$column] = $row[$column];
			}
			if (in_array(null, $keyValues, true)) {
				continue;
			}
			if ($caseInsensitive) {
				$keyValues = array_map('mb_strtolower', $keyValues);
			}
			$key = json_encode($keyValues);
			if (isset($seen[$key])) {
				$idsToDelete[] = (int)$row['id'];
			} else {
				$seen[$key] = true;
			}
		}
		$result->closeCursor();

		if ($idsToDelete === []) {
			return 0;
		}

		$qbDelete = $this->connection->getQueryBuilder();
		$qbDelete->delete($tableName)
			->where($qbDelete->expr()->in('id', $qbDelete->createNamedParameter($idsToDelete, IQueryBuilder::PARAM_INT_ARRAY)));
		return $qbDelete->executeStatement();
	}

	/**
	 * Whether the database compares strings of this table case-insensitively,
	 * which is what the unique index created afterwards will rely on.
	 * PostgreSQL and SQLite unique indexes always compare case-sensitively.
	 * On MySQL and MariaDB, comparisons follow the table collation: standard
	 * Nextcloud setups use utf8mb4_bin (case-sensitive), but a table with a
	 * collation like utf8mb4_general_ci would treat values differing only by
	 * case as equal.
	 */
	private function isComparisonCaseInsensitive(string $tableName): bool {
		$provider = $this->connection->getDatabaseProvider();
		if ($provider !== IDBConnection::PLATFORM_MYSQL && $provider !== IDBConnection::PLATFORM_MARIADB) {
			return false;
		}
		$result = $this->connection->executeQuery(
			'SELECT TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
			[$tableName]
		);
		$collation = $result->fetchOne();
		return is_string($collation) && str_ends_with($collation, '_ci');
	}
}
