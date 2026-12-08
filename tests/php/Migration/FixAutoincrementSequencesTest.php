<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Cospend\Migration;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use OCA\Cospend\AppInfo\Application;
use OCP\DB\Types;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;

class FixAutoincrementSequencesTest extends TestCase {
	private const TABLE_NAME = 'cospend_repair_step_test';
	private const LAST_COPIED_ID = 5;
	private const FOREIGN_TABLE_NAME = 'notcospend_repair_step_test';

	private IDBConnection $connection;
	private AbstractPlatform $platform;
	private string $tableName;
	private string $foreignTableName;
	private FixAutoincrementSequences $repair;

	protected function setUp(): void {
		$app = new Application();
		$c = $app->getContainer();
		$this->connection = $c->get(IDBConnection::class);
		$this->platform = $this->connection->getDatabasePlatform();
		$prefix = $c->get(IConfig::class)->getSystemValueString('dbtableprefix', 'oc_');
		$this->tableName = $prefix . self::TABLE_NAME;
		$this->foreignTableName = $prefix . self::FOREIGN_TABLE_NAME;
		$this->repair = new FixAutoincrementSequences($this->connection, $c->get(IConfig::class));
		$this->dropTable();
		$this->dropForeignTable();
		$this->createTableWithCopiedRows();
	}

	protected function tearDown(): void {
		$this->dropTable();
		$this->dropForeignTable();
	}

	/**
	 * Simulate the state after a migration copied rows with explicit ids
	 * without raising the autoincrement sequence (issue #103)
	 */
	public function testFixesSequenceBelowMaxId(): void {
		$this->lowerSequenceBelowMaxId();

		$this->repair->run($this->getOutput());

		$id = $this->insertRowWithoutId();
		self::assertSame(self::LAST_COPIED_ID + 1, $id);
	}

	public function testLeavesHealthySequenceUnchanged(): void {
		$this->repair->run($this->getOutput());

		$id = $this->insertRowWithoutId();
		self::assertSame(self::LAST_COPIED_ID + 1, $id);
	}

	/**
	 * The repair step must only touch Cospend tables, never the ones of
	 * another app or of the core, even when they have the same broken sequence
	 */
	public function testDoesNotFixOtherAppsTables(): void {
		if ($this->connection->getDatabaseProvider() === IDBConnection::PLATFORM_MYSQL
			|| $this->connection->getDatabaseProvider() === IDBConnection::PLATFORM_MARIADB) {
			// MySQL cannot be put in this state with SQL statements,
			// the broken sequence is only simulated on the other platforms
			self::markTestSkipped('The broken sequence state cannot be created on MySQL');
		}

		$this->createForeignTableWithCopiedRows();
		$this->lowerForeignSequence();

		$this->repair->run($this->getOutput());

		self::assertSame(2, $this->getForeignNextValue());
	}

	private function createTableWithCopiedRows(): void {
		$schema = $this->connection->createSchema();
		$table = $schema->createTable($this->tableName);
		$table->addColumn('id', Types::INTEGER, [
			'autoincrement' => true,
			'notnull' => true,
		]);
		$table->addColumn('name', Types::STRING, [
			'notnull' => true,
			'length' => 64,
		]);
		$table->setPrimaryKey(['id']);
		$this->connection->migrateToSchema($schema);

		$idColumn = $this->platform->quoteIdentifier('id');
		$nameColumn = $this->platform->quoteIdentifier('name');
		$quotedTable = $this->platform->quoteIdentifier($this->tableName);
		for ($i = 1; $i <= self::LAST_COPIED_ID; $i++) {
			$this->connection->executeStatement(
				"INSERT INTO $quotedTable ($idColumn, $nameColumn) VALUES (?, ?)",
				[$i, 'row' . $i]
			);
		}
	}

	private function dropTable(): void {
		// NC's migrateToSchema() never drops tables, do it manually
		$this->connection->executeStatement(
			'DROP TABLE IF EXISTS ' . $this->platform->quoteIdentifier($this->tableName)
		);
	}

	/**
	 * Same as createTableWithCopiedRows() but the table does not belong to Cospend
	 */
	private function createForeignTableWithCopiedRows(): void {
		$schema = $this->connection->createSchema();
		$table = $schema->createTable($this->foreignTableName);
		$table->addColumn('id', Types::INTEGER, [
			'autoincrement' => true,
			'notnull' => true,
		]);
		$table->addColumn('name', Types::STRING, [
			'notnull' => true,
			'length' => 64,
		]);
		$table->setPrimaryKey(['id']);
		$this->connection->migrateToSchema($schema);

		$idColumn = $this->platform->quoteIdentifier('id');
		$nameColumn = $this->platform->quoteIdentifier('name');
		$quotedTable = $this->platform->quoteIdentifier($this->foreignTableName);
		for ($i = 1; $i <= self::LAST_COPIED_ID; $i++) {
			$this->connection->executeStatement(
				"INSERT INTO $quotedTable ($idColumn, $nameColumn) VALUES (?, ?)",
				[$i, 'row' . $i]
			);
		}
	}

	private function dropForeignTable(): void {
		$this->connection->executeStatement(
			'DROP TABLE IF EXISTS ' . $this->platform->quoteIdentifier($this->foreignTableName)
		);
	}

	/**
	 * Lower the foreign table's autoincrement sequence, same as lowerSequenceBelowMaxId()
	 */
	private function lowerForeignSequence(): void {
		switch ($this->connection->getDatabaseProvider()) {
			case IDBConnection::PLATFORM_MYSQL:
			case IDBConnection::PLATFORM_MARIADB:
				$this->connection->executeStatement(
					'ALTER TABLE ' . $this->platform->quoteIdentifier($this->foreignTableName) . ' AUTO_INCREMENT = 1'
				);
				break;
			case IDBConnection::PLATFORM_POSTGRES:
				$sequenceName = $this->connection->executeQuery(
					'SELECT pg_get_serial_sequence(?, ?)',
					[$this->foreignTableName, 'id']
				)->fetchOne();
				// next value would be 2 while the max id is 5
				$this->connection->executeStatement('SELECT setval(?::regclass, 1, true)', [$sequenceName]);
				break;
			case IDBConnection::PLATFORM_SQLITE:
				// next value would be 2 while the max id is 5
				$this->connection->executeStatement(
					'UPDATE sqlite_sequence SET seq = 1 WHERE name = ?',
					[$this->foreignTableName]
				);
				break;
		}
	}

	/**
	 * @return int the value the next automatic insert in the foreign table would use
	 */
	private function getForeignNextValue(): int {
		switch ($this->connection->getDatabaseProvider()) {
			case IDBConnection::PLATFORM_MYSQL:
			case IDBConnection::PLATFORM_MARIADB:
				$value = $this->connection->executeQuery(
					'SELECT AUTO_INCREMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
					[$this->foreignTableName]
				)->fetchOne();
				return (int)$value;
			case IDBConnection::PLATFORM_POSTGRES:
				$sequenceName = $this->connection->executeQuery(
					'SELECT pg_get_serial_sequence(?, ?)',
					[$this->foreignTableName, 'id']
				)->fetchOne();
				$row = $this->connection->executeQuery('SELECT last_value, is_called FROM ' . $sequenceName)->fetchAssociative();
				return (int)$row['last_value'] + ($row['is_called'] ? 1 : 0);
			case IDBConnection::PLATFORM_SQLITE:
				$value = $this->connection->executeQuery(
					'SELECT seq FROM sqlite_sequence WHERE name = ?',
					[$this->foreignTableName]
				)->fetchOne();
				return (int)$value + 1;
			default:
				return 0;
		}
	}

	/**
	 * Force the autoincrement sequence to produce ids below the max id.
	 * MySQL cannot be put in this state with SQL statements (it raises the
	 * counter above the max id on explicit id inserts and ignores lower
	 * values), there the repair is only checked on a healthy sequence.
	 */
	private function lowerSequenceBelowMaxId(): void {
		switch ($this->connection->getDatabaseProvider()) {
			case IDBConnection::PLATFORM_MYSQL:
			case IDBConnection::PLATFORM_MARIADB:
				$this->connection->executeStatement(
					'ALTER TABLE ' . $this->platform->quoteIdentifier($this->tableName) . ' AUTO_INCREMENT = 1'
				);
				break;
			case IDBConnection::PLATFORM_POSTGRES:
				$sequenceName = $this->connection->executeQuery(
					'SELECT pg_get_serial_sequence(?, ?)',
					[$this->tableName, 'id']
				)->fetchOne();
				// next value would be 2 while the max id is 5
				$this->connection->executeStatement('SELECT setval(?::regclass, 1, true)', [$sequenceName]);
				break;
			case IDBConnection::PLATFORM_SQLITE:
				// next value would be 2 while the max id is 5
				$this->connection->executeStatement(
					'UPDATE sqlite_sequence SET seq = 1 WHERE name = ?',
					[$this->tableName]
				);
				break;
		}
	}

	private function insertRowWithoutId(): int {
		$quotedTable = $this->platform->quoteIdentifier($this->tableName);
		$nameColumn = $this->platform->quoteIdentifier('name');
		$this->connection->executeStatement("INSERT INTO $quotedTable ($nameColumn) VALUES (?)", ['newrow']);
		return (int)$this->connection->executeQuery(
			'SELECT MAX(' . $this->platform->quoteIdentifier('id') . ") FROM $quotedTable"
		)->fetchOne();
	}

	private function getOutput(): IOutput {
		return new class implements IOutput {
			public function info($message) {
			}

			public function warning($message) {
			}

			public function debug(string $message): void {
			}

			public function startProgress($max = 0) {
			}

			public function advance($step = 1, $description = '') {
			}

			public function finishProgress(): void {
			}
		};
	}
}
