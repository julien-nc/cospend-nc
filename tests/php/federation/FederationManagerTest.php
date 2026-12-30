<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Cospend\Federation;

use OCA\Cospend\Db\Invitation;
use OCA\Cospend\Db\InvitationMapper;
use OCA\Cospend\Service\FederatedProjectService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Federation\Exceptions\ProviderCouldNotAddShareException;
use OCP\Federation\ICloudId;
use OCP\Federation\ICloudIdManager;
use OCP\IUser;
use OCP\Notification\IManager;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
class FederationManagerTest extends TestCase {

	private InvitationMapper&MockObject $invitationMapper;
	private BackendNotifier&MockObject $backendNotifier;
	private IManager&MockObject $notificationManager;
	private ICloudIdManager&MockObject $cloudIdManager;
	private RestrictionValidator&MockObject $restrictionValidator;
	private FederatedProjectService&MockObject $federatedProjectService;

	private FederationManager $federationManager;

	protected function setUp(): void {
		$this->invitationMapper = $this->createMock(InvitationMapper::class);
		$this->backendNotifier = $this->createMock(BackendNotifier::class);
		$this->notificationManager = $this->createMock(IManager::class);
		$this->cloudIdManager = $this->createMock(ICloudIdManager::class);
		$this->restrictionValidator = $this->createMock(RestrictionValidator::class);
		$this->federatedProjectService = $this->createMock(FederatedProjectService::class);

		$this->federationManager = new FederationManager(
			$this->invitationMapper,
			$this->backendNotifier,
			$this->notificationManager,
			$this->cloudIdManager,
			$this->restrictionValidator,
			$this->federatedProjectService,
		);
	}

	private function makeUser(): IUser&MockObject {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('recipient');
		$user->method('getDisplayName')->willReturn('Recipient');
		return $user;
	}

	public function testAddRemoteProjectInsertsNewInvitation(): void {
		$this->invitationMapper->expects($this->once())
			->method('getByRemoteProjectIdAndRemoteServer')
			->with('recipient', 'proj1', 'remote.example.com')
			->willThrowException(new DoesNotExistException('no invitation yet'));
		$this->invitationMapper->expects($this->once())
			->method('insert')
			->with($this->callback(function (Invitation $invitation) {
				return $invitation->getUserId() === 'recipient'
					&& $invitation->getState() === Invitation::STATE_PENDING
					&& $invitation->getAccessToken() === 'secret1'
					&& $invitation->getRemoteProjectId() === 'proj1'
					&& $invitation->getRemoteServerUrl() === 'remote.example.com'
					&& $invitation->getInviterCloudId() === 'inviter@remote.example.com';
			}));
		$this->invitationMapper->expects($this->never())->method('update');
		$this->backendNotifier->expects($this->never())->method('sendShareAccepted');

		$invitation = $this->federationManager->addRemoteProject(
			$this->makeUser(), 'proj1', 'My remote project', 'https://remote.example.com', 'secret1', 'inviter@remote.example.com', 'Inviter',
		);
		$this->assertSame('secret1', $invitation->getAccessToken());
	}

	public function testAddRemoteProjectUpdatesExistingPendingInvitation(): void {
		$invitation = new Invitation();
		$invitation->setId(42);
		$invitation->setUserId('recipient');
		$invitation->setState(Invitation::STATE_PENDING);
		$invitation->setAccessToken('old-secret');
		$invitation->setRemoteProjectId('proj1');
		$invitation->setRemoteServerUrl('remote.example.com');
		$invitation->setInviterCloudId('other@remote.example.com');

		$this->invitationMapper->method('getByRemoteProjectIdAndRemoteServer')->willReturn($invitation);
		$this->invitationMapper->expects($this->never())->method('insert');
		$this->invitationMapper->expects($this->once())
			->method('update')
			->with($this->callback(function (Invitation $invitation) {
				return $invitation->getAccessToken() === 'old-secret'
					&& $invitation->getState() === Invitation::STATE_PENDING
					&& $invitation->getInviterCloudId() === 'inviter@remote.example.com';
			}));
		$this->backendNotifier->expects($this->never())->method('sendShareAccepted');

		// a legitimate re-invite from the host carries the same secret
		$this->federationManager->addRemoteProject(
			$this->makeUser(), 'proj1', 'My remote project', 'https://remote.example.com', 'old-secret', 'inviter@remote.example.com', 'Inviter',
		);
	}

	public function testAddRemoteProjectRefusesDifferentSecretOnPendingInvitation(): void {
		$invitation = new Invitation();
		$invitation->setId(42);
		$invitation->setUserId('recipient');
		$invitation->setState(Invitation::STATE_PENDING);
		$invitation->setAccessToken('original-secret');
		$invitation->setRemoteProjectId('proj1');
		$invitation->setRemoteServerUrl('remote.example.com');
		$invitation->setInviterCloudId('original@remote.example.com');

		$this->invitationMapper->method('getByRemoteProjectIdAndRemoteServer')->willReturn($invitation);
		$this->invitationMapper->expects($this->never())->method('update');
		$this->invitationMapper->expects($this->never())->method('insert');
		$this->backendNotifier->expects($this->never())->method('sendShareAccepted');

		$this->expectException(ProviderCouldNotAddShareException::class);
		$this->federationManager->addRemoteProject(
			$this->makeUser(), 'proj1', 'Hijacked name', 'https://remote.example.com', 'different-secret', 'attacker@evil.example.com', 'Attacker',
		);
	}

	public function testAddRemoteProjectConfirmsAcceptedInvitationWithHost(): void {
		$invitation = new Invitation();
		$invitation->setId(42);
		$invitation->setUserId('recipient');
		$invitation->setState(Invitation::STATE_ACCEPTED);
		$invitation->setAccessToken('old-secret');

		$this->invitationMapper->method('getByRemoteProjectIdAndRemoteServer')->willReturn($invitation);

		$cloudId = $this->createMock(ICloudId::class);
		$cloudId->method('getId')->willReturn('recipient@local.example.com');
		$this->cloudIdManager->method('getCloudId')->willReturn($cloudId);

		$this->backendNotifier->expects($this->once())
			->method('sendShareAccepted')
			->with('remote.example.com', 'proj1', 'new-secret', 'Recipient', 'recipient@local.example.com')
			->willReturn(true);
		$this->invitationMapper->expects($this->never())->method('insert');
		$this->invitationMapper->expects($this->once())
			->method('update')
			->with($this->callback(function (Invitation $invitation) {
				return $invitation->getAccessToken() === 'new-secret'
					&& $invitation->getState() === Invitation::STATE_ACCEPTED;
			}));

		$this->federationManager->addRemoteProject(
			$this->makeUser(), 'proj1', 'My remote project', 'https://remote.example.com', 'new-secret', 'inviter@remote.example.com', 'Inviter',
		);
	}

	public function testAddRemoteProjectFailsWhenHostCannotBeConfirmed(): void {
		$invitation = new Invitation();
		$invitation->setId(42);
		$invitation->setState(Invitation::STATE_ACCEPTED);

		$this->invitationMapper->method('getByRemoteProjectIdAndRemoteServer')->willReturn($invitation);

		$cloudId = $this->createMock(ICloudId::class);
		$cloudId->method('getId')->willReturn('recipient@local.example.com');
		$this->cloudIdManager->method('getCloudId')->willReturn($cloudId);

		$this->backendNotifier->method('sendShareAccepted')->willReturn(false);
		$this->invitationMapper->expects($this->never())->method('update');
		$this->invitationMapper->expects($this->never())->method('insert');

		$this->expectException(ProviderCouldNotAddShareException::class);
		$this->federationManager->addRemoteProject(
			$this->makeUser(), 'proj1', 'My remote project', 'https://remote.example.com', 'new-secret', 'inviter@remote.example.com', 'Inviter',
		);
	}
}
