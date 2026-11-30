<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Cospend\Migration;

use Closure;
use OCA\Cospend\Db\Share;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Remove pre-existing duplicate federated shares and invitations so that the
 * following migration can safely add unique indexes on the same column sets.
 */
class Version040400Date20261130093001 extends SimpleMigrationStep {

	public function __construct(
		private IDBConnection $connection,
	) {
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
		$qb = $this->connection->getQueryBuilder();
		$qb->select('id', ...$keyColumns)
			->from($tableName);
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
}
