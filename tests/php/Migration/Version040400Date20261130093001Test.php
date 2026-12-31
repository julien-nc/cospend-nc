<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Cospend\Migration;

use Closure;
use Doctrine\DBAL\Schema\Schema;
use OCA\Cospend\AppInfo\Application;
use OCA\Cospend\Db\Invitation;
use OCA\Cospend\Db\InvitationMapper;
use OCA\Cospend\Db\Share;
use OCA\Cospend\Db\ShareMapper;
use OCP\DB\Types;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;

/**
 * The dedupe migration must keep exactly one row per unique index key so the
 * following migration can create the unique indexes
 */
class Version040400Date20261130093001Test extends TestCase {
	private const PROJECT_ID = 'dedupmigrationtestproject';
	private const USER_ID = 'dedupmigrationtestuser';
	private const REMOTE_SERVER = 'example.test';

	private IDBConnection $connection;
	private ShareMapper $shareMapper;
	private InvitationMapper $invitationMapper;
	private Version040400Date20261130093001 $migration;
	private string $sharesTable;
	private string $invitationsTable;

	protected function setUp(): void {
		$c = (new Application())->getContainer();
		$this->connection = $c->get(IDBConnection::class);
		$this->shareMapper = $c->get(ShareMapper::class);
		$this->invitationMapper = $c->get(InvitationMapper::class);
		$this->migration = new Version040400Date20261130093001($this->connection);
		// unlike the migration schema closure, createSchema() returns real table names
		$prefix = $c->get(\OCP\IConfig::class)->getSystemValueString('dbtableprefix', 'oc_');
		$this->sharesTable = $prefix . 'cospend_shares';
		$this->invitationsTable = $prefix . 'cospend_invitations';
		// simulate the pre-upgrade state in which the unique indexes do not exist yet
		$this->dropUniqueIndexes();
	}

	protected function tearDown(): void {
		$this->deleteTestShares();
		$this->deleteTestInvitations();
		$this->restoreUniqueIndexes();
	}

	public function testKeepsOnlyTheOldestOfEachDuplicateFederatedShare(): void {
		$first = $this->insertFederatedShare('user1@' . self::REMOTE_SERVER);
		$second = $this->insertFederatedShare('user1@' . self::REMOTE_SERVER);
		$otherCloudId = $this->insertFederatedShare('user2@' . self::REMOTE_SERVER);

		$this->migration->postSchemaChange($this->getOutput(), function (): void {
		}, []);

		$remaining = $this->getTestShareCloudIds();
		self::assertCount(2, $remaining, 'the duplicate share must be removed, the distinct ones kept');
		self::assertArrayHasKey($first, $remaining, 'the oldest of the duplicates must be kept');
		self::assertArrayNotHasKey($second, $remaining, 'the newest of the duplicates must be removed');
		self::assertArrayHasKey($otherCloudId, $remaining);
	}

	public function testKeepsOnlyTheOldestOfEachDuplicateInvitation(): void {
		$first = $this->insertInvitation();
		$second = $this->insertInvitation();

		$this->migration->postSchemaChange($this->getOutput(), function (): void {
		}, []);

		$remaining = $this->getTestInvitationTokens();
		self::assertCount(1, $remaining, 'the duplicate invitation must be removed');
		self::assertArrayHasKey($first, $remaining, 'the oldest of the duplicates must be kept');
		self::assertArrayNotHasKey($second, $remaining, 'the newest of the duplicates must be removed');
	}

	public function testRepairsLegacySchemaFromOriginal020001Migration(): void {
		$legacySchema = $this->getLegacySchema();

		$repaired = $this->migration->changeSchema($this->getOutput(), function () use ($legacySchema) {
			return new \OC\DB\SchemaWrapper($this->getRawConnection(), $legacySchema);
		}, []);

		self::assertNotNull($repaired, 'the legacy schema must be repaired');

		$shares = $repaired->getTable('cospend_shares');
		self::assertTrue($shares->hasColumn('user_cloud_id'), 'cospend_shares.user_cloud_id must be added');
		self::assertTrue($shares->hasColumn('state'), 'cospend_shares.state must be added');

		$invitations = $repaired->getTable('cospend_invitations');
		foreach (['access_token', 'remote_project_name', 'inviter_cloud_id', 'inviter_display_name'] as $column) {
			self::assertTrue($invitations->hasColumn($column), 'cospend_invitations.' . $column . ' must be added');
		}
	}

	public function testChangeSchemaReturnsNullWhenSchemaIsUpToDate(): void {
		$schema = $this->getUpToDateSchema();

		$repaired = $this->migration->changeSchema($this->getOutput(), function () use ($schema) {
			return new \OC\DB\SchemaWrapper($this->getRawConnection(), $schema);
		}, []);

		self::assertNull($repaired, 'an up-to-date schema must not be changed');
	}

	/**
	 * The schema shipped by cospend 3.0.0, where the original
	 * Version020001Date20240901171117 added remote_user_id and token
	 * instead of user_cloud_id, state and access_token
	 */
	private function getRawConnection(): \OC\DB\Connection {
		$connection = $this->connection;
		if ($connection instanceof \OC\DB\ConnectionAdapter) {
			$connection = $connection->getInner();
		}
		return $connection;
	}

	private function getLegacySchema(): Schema {
		$prefix = $this->getRawConnection()->getPrefix();
		$schema = new Schema();
		$shares = $schema->createTable($prefix . 'cospend_shares');
		$shares->addColumn('id', Types::BIGINT);
		$shares->addColumn('project_id', Types::STRING);
		$shares->addColumn('user_id', Types::STRING);
		$shares->addColumn('type', Types::STRING);
		$shares->addColumn('access_level', Types::INTEGER);
		$shares->addColumn('remote_user_id', Types::STRING);
		$shares->addColumn('remote_server_url', Types::STRING);
		$invitations = $schema->createTable($prefix . 'cospend_invitations');
		$invitations->addColumn('id', Types::BIGINT);
		$invitations->addColumn('user_id', Types::STRING);
		$invitations->addColumn('state', Types::SMALLINT);
		$invitations->addColumn('token', Types::STRING);
		$invitations->addColumn('remote_project_id', Types::STRING);
		$invitations->addColumn('remote_server_url', Types::STRING);
		return $schema;
	}

	private function getUpToDateSchema(): Schema {
		$prefix = $this->getRawConnection()->getPrefix();
		$schema = new Schema();
		$shares = $schema->createTable($prefix . 'cospend_shares');
		$shares->addColumn('id', Types::BIGINT);
		$shares->addColumn('project_id', Types::STRING);
		$shares->addColumn('user_id', Types::STRING);
		$shares->addColumn('type', Types::STRING);
		$shares->addColumn('access_level', Types::INTEGER);
		$shares->addColumn('user_cloud_id', Types::STRING);
		$shares->addColumn('state', Types::SMALLINT);
		$invitations = $schema->createTable($prefix . 'cospend_invitations');
		$invitations->addColumn('id', Types::BIGINT);
		$invitations->addColumn('user_id', Types::STRING);
		$invitations->addColumn('state', Types::SMALLINT);
		$invitations->addColumn('access_token', Types::STRING);
		$invitations->addColumn('remote_project_id', Types::STRING);
		$invitations->addColumn('remote_project_name', Types::STRING);
		$invitations->addColumn('remote_server_url', Types::STRING);
		$invitations->addColumn('inviter_cloud_id', Types::STRING);
		$invitations->addColumn('inviter_display_name', Types::STRING);
		return $schema;
	}

	/**
	 * @return int the inserted share id
	 */
	private function insertFederatedShare(string $cloudId): int {
		$share = new Share();
		$share->setProjectId(self::PROJECT_ID);
		$share->setUserId('sharetoken' . random_int(1000000, 9999999));
		$share->setType(Share::TYPE_FEDERATION);
		$share->setAccessLevel(Application::ACCESS_LEVEL_PARTICIPANT);
		$share->setManuallyAdded(0);
		$share->setState(Invitation::STATE_PENDING);
		$share->setUserCloudId($cloudId);
		return $this->shareMapper->insert($share)->getId();
	}

	/**
	 * @return int the inserted invitation id
	 */
	private function insertInvitation(): int {
		$invitation = new Invitation();
		$invitation->setUserId(self::USER_ID);
		$invitation->setAccessToken('accesstoken' . random_int(1000000, 9999999));
		$invitation->setRemoteProjectId(self::PROJECT_ID);
		$invitation->setRemoteProjectName('dedup migration test project');
		$invitation->setRemoteServerUrl(self::REMOTE_SERVER);
		$invitation->setInviterCloudId('inviter@' . self::REMOTE_SERVER);
		$invitation->setInviterDisplayName('Inviter');
		return $this->invitationMapper->insert($invitation)->getId();
	}

	/**
	 * @return array<int, string> share id => user cloud id
	 */
	private function getTestShareCloudIds(): array {
		$qb = $this->connection->getQueryBuilder();
		$qb->select('id', 'user_cloud_id')
			->from('cospend_shares')
			->where($qb->expr()->eq('project_id', $qb->createNamedParameter(self::PROJECT_ID)));
		$result = $qb->executeQuery();
		$cloudIds = [];
		while ($row = $result->fetch()) {
			$cloudIds[(int)$row['id']] = (string)$row['user_cloud_id'];
		}
		$result->closeCursor();
		return $cloudIds;
	}

	/**
	 * @return array<int, string> invitation id => access token
	 */
	private function getTestInvitationTokens(): array {
		$qb = $this->connection->getQueryBuilder();
		$qb->select('id', 'access_token')
			->from('cospend_invitations')
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter(self::USER_ID)))
			->andWhere($qb->expr()->eq('remote_project_id', $qb->createNamedParameter(self::PROJECT_ID)))
			->andWhere($qb->expr()->eq('remote_server_url', $qb->createNamedParameter(self::REMOTE_SERVER)));
		$result = $qb->executeQuery();
		$tokens = [];
		while ($row = $result->fetch()) {
			$tokens[(int)$row['id']] = (string)$row['access_token'];
		}
		$result->closeCursor();
		return $tokens;
	}

	private function deleteTestShares(): void {
		$qb = $this->connection->getQueryBuilder();
		$qb->delete('cospend_shares')
			->where($qb->expr()->eq('project_id', $qb->createNamedParameter(self::PROJECT_ID)));
		$qb->executeStatement();
	}

	private function deleteTestInvitations(): void {
		$qb = $this->connection->getQueryBuilder();
		$qb->delete('cospend_invitations')
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter(self::USER_ID)));
		$qb->executeStatement();
	}

	private function dropUniqueIndexes(): void {
		$schema = $this->connection->createSchema();
		$schemaChanged = false;
		if ($schema->hasTable($this->sharesTable)
			&& $schema->getTable($this->sharesTable)->hasIndex('cospend_shares_federated')) {
			$schema->getTable($this->sharesTable)->dropIndex('cospend_shares_federated');
			$schemaChanged = true;
		}
		if ($schema->hasTable($this->invitationsTable)
			&& $schema->getTable($this->invitationsTable)->hasIndex('cospend_invitations_project')) {
			$schema->getTable($this->invitationsTable)->dropIndex('cospend_invitations_project');
			$schemaChanged = true;
		}
		if ($schemaChanged) {
			$this->connection->migrateToSchema($schema);
		}
	}

	private function restoreUniqueIndexes(): void {
		$schema = $this->connection->createSchema();
		$schemaChanged = false;
		if ($schema->hasTable($this->sharesTable)
			&& !$schema->getTable($this->sharesTable)->hasIndex('cospend_shares_federated')) {
			$schema->getTable($this->sharesTable)->addUniqueIndex(['project_id', 'user_cloud_id'], 'cospend_shares_federated');
			$schemaChanged = true;
		}
		if ($schema->hasTable($this->invitationsTable)
			&& !$schema->getTable($this->invitationsTable)->hasIndex('cospend_invitations_project')) {
			$schema->getTable($this->invitationsTable)->addUniqueIndex(['user_id', 'remote_server_url', 'remote_project_id'], 'cospend_invitations_project');
			$schemaChanged = true;
		}
		if ($schemaChanged) {
			$this->connection->migrateToSchema($schema);
		}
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
