<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Cospend\Migration;

use OCA\Cospend\AppInfo\Application;
use OCA\Cospend\Db\Share;
use OCA\Cospend\Db\ShareMapper;
use OCP\DB\ISchemaWrapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\DB\Schema\IColumn;
use OCP\DB\Schema\ITable;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Security\IHasher;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

/**
 * The migration must replace plain text link share passwords by their hash
 */
#[AllowMockObjectsWithoutExpectations]
class Version040602Date20261212120000Test extends TestCase {
	private const PROJECT_ID = 'pwhashmigrationtestproject';

	private IDBConnection $connection;
	private ShareMapper $shareMapper;
	private IHasher $hasher;
	private Version040602Date20261212120000 $migration;

	protected function setUp(): void {
		$c = (new Application())->getContainer();
		$this->connection = $c->get(IDBConnection::class);
		$this->shareMapper = $c->get(ShareMapper::class);
		$this->hasher = $c->get(IHasher::class);
		$this->migration = new Version040602Date20261212120000($this->connection, $this->hasher);
		$this->deleteTestShares();
	}

	protected function tearDown(): void {
		$this->deleteTestShares();
	}

	public function testPlainTextPasswordsAreHashed(): void {
		// 60 characters, the length of a legacy bcrypt hash without version prefix
		$bcryptLengthPassword = str_repeat('p', 60);
		$plain = $this->insertShare('secret');
		$plainBcryptLength = $this->insertShare($bcryptLengthPassword);
		$noPassword = $this->insertShare(null);
		$existingHash = $this->hasher->hash('already hashed');
		$alreadyHashed = $this->insertShare($existingHash);

		$this->runMigration();

		$this->assertTrue($this->hasher->verify('secret', $this->getPassword($plain)));
		$this->assertNotSame('secret', $this->getPassword($plain));
		$this->assertTrue($this->hasher->verify($bcryptLengthPassword, $this->getPassword($plainBcryptLength)));
		$this->assertNull($this->getPassword($noPassword));
		$this->assertSame($existingHash, $this->getPassword($alreadyHashed), 'existing hashes must not be hashed again');
	}

	public function testRunningTwiceDoesNotHashTwice(): void {
		$plain = $this->insertShare('secret');

		$this->runMigration();
		$hashAfterFirstRun = $this->getPassword($plain);
		$this->runMigration();

		$this->assertSame($hashAfterFirstRun, $this->getPassword($plain));
		$this->assertTrue($this->hasher->verify('secret', $hashAfterFirstRun));
	}

	public function testPasswordColumnIsWidened(): void {
		$length = 64;
		$column = $this->createMock(IColumn::class);
		$column->method('getLength')->willReturnCallback(static function () use (&$length): int {
			return $length;
		});
		$column->method('setLength')->willReturnCallback(static function (?int $newLength) use (&$length, $column): IColumn {
			$length = $newLength;
			return $column;
		});
		$table = $this->createMock(ITable::class);
		$table->method('getColumn')->with('password')->willReturn($column);
		$schema = $this->createMock(ISchemaWrapper::class);
		$schema->method('hasTable')->willReturn(true);
		$schema->method('getTable')->willReturn($table);
		$schemaClosure = static fn () => $schema;

		$this->assertSame($schema, $this->migration->changeSchema($this->createMock(IOutput::class), $schemaClosure, []));
		$this->assertSame(255, $length);
		// nothing left to change on a second run
		$this->assertNull($this->migration->changeSchema($this->createMock(IOutput::class), $schemaClosure, []));
	}

	private function runMigration(): void {
		$this->migration->postSchemaChange($this->createMock(IOutput::class), static function (): void {
		}, []);
	}

	private function insertShare(?string $password): int {
		$share = new Share();
		$share->setProjectId(self::PROJECT_ID);
		$share->setUserId(bin2hex(random_bytes(16)));
		$share->setType(Share::TYPE_PUBLIC_LINK);
		$share->setAccessLevel(Application::ACCESS_LEVEL_PARTICIPANT);
		$share->setPassword($password);
		return $this->shareMapper->insert($share)->getId();
	}

	private function getPassword(int $shareId): ?string {
		$qb = $this->connection->getQueryBuilder();
		$qb->select('password')
			->from('cospend_shares')
			->where($qb->expr()->eq('id', $qb->createNamedParameter($shareId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$password = $result->fetchOne();
		$result->closeCursor();
		return $password === false ? null : $password;
	}

	private function deleteTestShares(): void {
		$qb = $this->connection->getQueryBuilder();
		$qb->delete('cospend_shares')
			->where($qb->expr()->eq('project_id', $qb->createNamedParameter(self::PROJECT_ID, IQueryBuilder::PARAM_STR)));
		$qb->executeStatement();
	}
}
