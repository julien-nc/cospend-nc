<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Cospend\Migration;

use OCP\IConfig;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

/**
 * Migrations copying rows with an explicit id into a table with an
 * autoincrement id do not advance the id sequence on PostgreSQL. When the
 * sequence ends up below the max id, the next automatic insert fails with a
 * primary key violation, making it impossible to create new rows
 * (categories, payment modes, bills...).
 * See https://github.com/julien-nc/cospend-nc/issues/103
 *
 * Only Cospend tables are inspected, so a Cospend repair step never touches
 * core tables or other apps' tables.
 */
class FixAutoincrementSequences implements IRepairStep {

	public function __construct(
		private IDBConnection $connection,
		private IConfig $config,
	) {
	}

	public function getName(): string {
		return 'Fix Cospend autoincrement sequences that are below the max id';
	}

	public function run(IOutput $output): void {
		$schema = $this->connection->createSchema();
		$fixed = [];
		foreach ($schema->getTables() as $table) {
			if (!str_starts_with($table->getName(), $this->getTablePrefix() . 'cospend_')) {
				continue;
			}
			foreach ($table->getColumns() as $column) {
				if (!$column->getAutoincrement()) {
					continue;
				}
				$maxId = $this->getMaxId($table->getName(), $column->getName());
				$nextValue = $this->getNextAutoincrementValue($table->getName(), $column->getName());
				if ($nextValue !== null && $nextValue <= $maxId) {
					$this->setNextAutoincrementValue($table->getName(), $column->getName(), $maxId + 1);
					$fixed[] = $table->getName() . '.' . $column->getName();
				}
			}
		}
		if (empty($fixed)) {
			$output->info('No Cospend autoincrement sequence to fix');
		} else {
			$output->info('Fixed ' . count($fixed) . ' Cospend autoincrement sequence(s) below the max id: ' . implode(', ', $fixed));
		}
	}

	private function getTablePrefix(): string {
		return $this->config->getSystemValueString('dbtableprefix', 'oc_');
	}

	/**
	 * @return int the highest id currently stored in the table, 0 if the table is empty
	 */
	private function getMaxId(string $tableName, string $columnName): int {
		$result = $this->connection->executeQuery(
			'SELECT COALESCE(MAX(' . $this->quoteIdentifier($columnName) . '), 0) FROM ' . $this->quoteIdentifier($tableName)
		);
		return (int)$result->fetchOne();
	}

	/**
	 * Quote an identifier from the database schema, not from user input
	 */
	private function quoteIdentifier(string $identifier): string {
		if ($this->connection->getDatabaseProvider() === IDBConnection::PLATFORM_MYSQL
			|| $this->connection->getDatabaseProvider() === IDBConnection::PLATFORM_MARIADB) {
			return '`' . $identifier . '`';
		}
		return '"' . $identifier . '"';
	}

	/**
	 * @return int|null the value the next automatic insert would use, null if it cannot be determined
	 */
	private function getNextAutoincrementValue(string $tableName, string $columnName): ?int {
		return match ($this->connection->getDatabaseProvider()) {
			IDBConnection::PLATFORM_MYSQL, IDBConnection::PLATFORM_MARIADB => $this->getMysqlNextAutoincrementValue($tableName),
			IDBConnection::PLATFORM_POSTGRES => $this->getPostgresNextAutoincrementValue($tableName, $columnName),
			IDBConnection::PLATFORM_SQLITE => $this->getSqliteNextAutoincrementValue($tableName),
			default => null,
		};
	}

	private function getMysqlNextAutoincrementValue(string $tableName): ?int {
		$result = $this->connection->executeQuery(
			'SELECT AUTO_INCREMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
			[$tableName]
		);
		$value = $result->fetchOne();
		return $value === null ? null : (int)$value;
	}

	private function getPostgresNextAutoincrementValue(string $tableName, string $columnName): ?int {
		$sequenceName = $this->connection->executeQuery(
			'SELECT pg_get_serial_sequence(?, ?)',
			[$tableName, $columnName]
		)->fetchOne();
		if (!is_string($sequenceName) || $sequenceName === '') {
			return null;
		}
		$row = $this->connection->executeQuery('SELECT last_value, is_called FROM ' . $sequenceName)->fetchAssociative();
		if ($row === false) {
			return null;
		}
		// when is_called is true, last_value was already used, so the next value is last_value + 1
		return (int)$row['last_value'] + ($this->isTrue($row['is_called']) ? 1 : 0);
	}

	private function getSqliteNextAutoincrementValue(string $tableName): ?int {
		$exists = $this->connection->executeQuery(
			"SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'sqlite_sequence'"
		)->fetchOne();
		if ((int)$exists === 0) {
			return null;
		}
		$result = $this->connection->executeQuery(
			'SELECT seq FROM sqlite_sequence WHERE name = ?',
			[$tableName]
		);
		$value = $result->fetchOne();
		// the next automatic insert uses seq + 1
		return $value === null ? null : (int)$value + 1;
	}

	/**
	 * Make sure the next automatic insert in the table uses $nextValue
	 */
	private function setNextAutoincrementValue(string $tableName, string $columnName, int $nextValue): void {
		switch ($this->connection->getDatabaseProvider()) {
			case IDBConnection::PLATFORM_MYSQL:
			case IDBConnection::PLATFORM_MARIADB:
				$this->connection->executeStatement(
					'ALTER TABLE ' . $this->quoteIdentifier($tableName) . ' AUTO_INCREMENT = ' . $nextValue
				);
				break;
			case IDBConnection::PLATFORM_POSTGRES:
				$sequenceName = $this->connection->executeQuery(
					'SELECT pg_get_serial_sequence(?, ?)',
					[$tableName, $columnName]
				)->fetchOne();
				// with is_called = false, the next value is the one we set
				$this->connection->executeStatement(
					'SELECT setval(?::regclass, ?, false)',
					[$sequenceName, $nextValue]
				);
				break;
			case IDBConnection::PLATFORM_SQLITE:
				$this->connection->executeStatement(
					'UPDATE sqlite_sequence SET seq = ? WHERE name = ?',
					[$nextValue - 1, $tableName]
				);
				break;
		}
	}

	private function isTrue(mixed $value): bool {
		return $value === true || $value === 't' || $value === '1';
	}
}
