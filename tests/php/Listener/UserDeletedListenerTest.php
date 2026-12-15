<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Cospend\Listener;

use OCA\Cospend\AppInfo\Application;
use OCA\Cospend\Db\MemberMapper;
use OCA\Cospend\Db\ShareMapper;
use OCA\Cospend\Federation\FederationManager;
use OCA\Cospend\Service\LocalProjectService;
use OCP\EventDispatcher\Event;
use OCP\IUser;
use OCP\IUserManager;
use OCP\User\Events\UserDeletedEvent;
use PHPUnit\Framework\TestCase;

class UserDeletedListenerTest extends TestCase {

	private const PROJECT_ID = 'userdeletedproj';
	private const OWNER = 'cospend-owner';
	private const DELETED_USER = 'cospend-deleted';
	private const OTHER_USER = 'cospend-other';

	private IUserManager $userManager;
	private LocalProjectService $localProjectService;

	protected function setUp(): void {
		$c = (new Application())->getContainer();
		$this->userManager = $c->get(IUserManager::class);
		$this->localProjectService = $c->get(LocalProjectService::class);

		$this->cleanUp();
		foreach ([self::OWNER, self::DELETED_USER, self::OTHER_USER] as $userId) {
			$this->userManager->createUser($userId, 'T0T0T0');
		}
	}

	protected function tearDown(): void {
		$this->cleanUp();
	}

	private function cleanUp(): void {
		// in case there was a failure and something was not deleted
		try {
			$this->localProjectService->deleteProject(self::PROJECT_ID);
		} catch (\Throwable) {
		}
		foreach ([self::OWNER, self::DELETED_USER, self::OTHER_USER] as $userId) {
			$this->userManager->get($userId)?->delete();
		}
	}

	/**
	 * Delete a real user so that the registration of the listener is covered too
	 */
	public function testUserDeletionUnlinksMemberAndRemovesShares(): void {
		$this->localProjectService->createProject('User deleted proj', self::PROJECT_ID, null, self::OWNER);
		$deletedMember = $this->localProjectService->createMember(self::PROJECT_ID, 'Deleted', 2.0, userId: self::DELETED_USER);
		$otherMember = $this->localProjectService->createMember(self::PROJECT_ID, 'Other', userId: self::OTHER_USER);
		$this->localProjectService->createBill(
			self::PROJECT_ID, null, 'Dinner', $deletedMember['id'], $deletedMember['id'] . ',' . $otherMember['id'],
			30.0, Application::FREQUENCY_NO, timestamp: 1705276800,
		);
		foreach ([self::DELETED_USER, self::OTHER_USER] as $userId) {
			$share = $this->localProjectService->createUserShare(self::PROJECT_ID, $userId, self::OWNER);
			$this->assertArrayHasKey('id', $share);
		}

		$this->assertTrue($this->userManager->get(self::DELETED_USER)->delete());

		$members = array_column($this->localProjectService->getMembers(self::PROJECT_ID), null, 'name');
		// the member and its bills stay, only the link to the account is removed
		$this->assertCount(2, $members);
		$this->assertNull($members['Deleted']['userid']);
		$this->assertEquals(2, $members['Deleted']['weight']);
		$this->assertSame(self::OTHER_USER, $members['Other']['userid']);
		$bills = $this->localProjectService->getBills(self::PROJECT_ID)['bills'];
		$this->assertCount(1, $bills);
		$this->assertSame($deletedMember['id'], $bills[0]['payer_id']);

		$shareMapper = (new Application())->getContainer()->get(ShareMapper::class);
		$this->assertSame([], $shareMapper->getSharesForUser(self::DELETED_USER));
		$this->assertCount(1, $shareMapper->getSharesForUser(self::OTHER_USER));
	}

	public function testInvitationsOfDeletedUserAreDeleted(): void {
		$user = $this->createStub(IUser::class);
		$user->method('getUID')->willReturn('alice');

		$memberMapper = $this->createMock(MemberMapper::class);
		$memberMapper->expects($this->once())->method('unsetMemberUserId')->with('alice');
		$shareMapper = $this->createMock(ShareMapper::class);
		$shareMapper->expects($this->once())->method('deleteSharesToUser')->with('alice');
		$federationManager = $this->createMock(FederationManager::class);
		$federationManager->expects($this->once())->method('deleteInvitationsForUser')->with('alice');

		$listener = new UserDeletedListener($memberMapper, $shareMapper, $federationManager);
		$listener->handle(new UserDeletedEvent($user));
	}

	public function testOtherEventsAreIgnored(): void {
		$memberMapper = $this->createMock(MemberMapper::class);
		$memberMapper->expects($this->never())->method($this->anything());
		$shareMapper = $this->createMock(ShareMapper::class);
		$shareMapper->expects($this->never())->method($this->anything());
		$federationManager = $this->createMock(FederationManager::class);
		$federationManager->expects($this->never())->method($this->anything());

		$listener = new UserDeletedListener($memberMapper, $shareMapper, $federationManager);
		$listener->handle(new Event());
	}
}
