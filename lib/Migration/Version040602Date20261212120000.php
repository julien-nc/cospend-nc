<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Cospend\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use OCP\Security\IHasher;

/**
 * Link share passwords used to be stored in plain text. Make the column
 * long enough for a hash and replace the stored passwords by their hash.
 */
class Version040602Date20261212120000 extends SimpleMigrationStep {

	/**
	 * IHasher::hash() returns at most 255 characters
	 */
	private const PASSWORD_COLUMN_LENGTH = 255;

	public function __construct(
		private IDBConnection $connection,
		private IHasher $hasher,
	) {
	}

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if (!$schema->hasTable('cospend_shares')) {
			return null;
		}
		$column = $schema->getTable('cospend_shares')->getColumn('password');
		if ($column->getLength() >= self::PASSWORD_COLUMN_LENGTH) {
			return null;
		}
		$column->setLength(self::PASSWORD_COLUMN_LENGTH);
		return $schema;
	}

	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$qb = $this->connection->getQueryBuilder();
		$qb->select('id', 'password')
			->from('cospend_shares')
			->where($qb->expr()->isNotNull('password'));
		$result = $qb->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();

		$qbUpdate = $this->connection->getQueryBuilder();
		$qbUpdate->update('cospend_shares')
			->set('password', $qbUpdate->createParameter('password'))
			->where($qbUpdate->expr()->eq('id', $qbUpdate->createParameter('id')));

		$nbHashed = 0;
		foreach ($rows as $row) {
			$password = (string)$row['password'];
			if ($this->isHash($password)) {
				continue;
			}
			$qbUpdate->setParameter('password', $this->hasher->hash($password), IQueryBuilder::PARAM_STR);
			$qbUpdate->setParameter('id', (int)$row['id'], IQueryBuilder::PARAM_INT);
			$qbUpdate->executeStatement();
			$nbHashed++;
		}

		if ($nbHashed > 0) {
			$output->info('Cospend: hashed ' . $nbHashed . ' link share password(s)');
		}
	}

	/**
	 * Hashes produced by IHasher start with their version, e.g. "3|$argon2id$...".
	 * Checking the prefix avoids taking a plain text password of 40 or 60
	 * characters for a legacy hash, which IHasher::validate() would accept.
	 */
	private function isHash(string $value): bool {
		return preg_match('/^[1-9]\|/', $value) === 1 && $this->hasher->validate($value);
	}
}
