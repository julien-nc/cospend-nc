<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Cospend\Migration;

use Closure;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Remove duplicated bill ower rows: a member must be listed at most once
 * among the owers of a bill. Creating such bills is now rejected, this
 * cleans up the rows created before that rule existed. All but the oldest
 * row of each (bill_id, member_id) group are deleted.
 */
class Version040601Date20261209100000 extends SimpleMigrationStep {

	public function __construct(
		private IDBConnection $connection,
	) {
	}

	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options) {
		$qb = $this->connection->getQueryBuilder();
		$qb->select('id', 'bill_id', 'member_id')
			->from('cospend_bill_owers')
			// keep the first row of each group, oldest id first
			->orderBy('id', 'ASC');
		$result = $qb->executeQuery();

		$seen = [];
		$idsToDelete = [];
		while ($row = $result->fetch()) {
			$key = $row['bill_id'] . ':' . $row['member_id'];
			if (isset($seen[$key])) {
				$idsToDelete[] = (int)$row['id'];
			} else {
				$seen[$key] = true;
			}
		}
		$result->closeCursor();

		if ($idsToDelete === []) {
			return;
		}

		$qbDelete = $this->connection->getQueryBuilder();
		$nbDeleted = 0;
		foreach (array_chunk($idsToDelete, IQueryBuilder::MAX_IN_PARAMETERS) as $chunk) {
			$qbDelete->delete('cospend_bill_owers')
				->where($qbDelete->expr()->in('id', $qbDelete->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
			$nbDeleted += $qbDelete->executeStatement();
		}

		$output->info('Cospend bill owers cleanup: removed ' . $nbDeleted . ' duplicated ower row(s)');
	}
}
