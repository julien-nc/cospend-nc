<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Cospend\Federation;

use OCA\Cospend\Db\Invitation;
use OCA\Cospend\Db\InvitationMapper;
use OCA\Cospend\Db\Share;
use OCA\Cospend\Db\ShareMapper;
use OCA\FederatedFileSharing\AddressHandler;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Federation\Exceptions\BadRequestException;
use OCP\Federation\ICloudIdManager;
use OCP\IAppConfig;
use OCP\ICacheFactory;
use OCP\IUserManager;
use OCP\Notification\IManager;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

#[AllowMockObjectsWithoutExpectations]
class CloudFederationProviderCospendTest extends TestCase {

	private CloudFederationProviderCospend $provider;
	private InvitationMapper&MockObject $invitationMapper;
	private ShareMapper&MockObject $shareMapper;
	private IAppConfig&MockObject $appConfig;

	protected function setUp(): void {
		$this->invitationMapper = $this->createMock(InvitationMapper::class);
		$this->shareMapper = $this->createMock(ShareMapper::class);
		$this->appConfig = $this->createMock(IAppConfig::class);

		$this->provider = new CloudFederationProviderCospend(
			$this->createMock(ICloudIdManager::class),
			$this->createMock(IUserManager::class),
			$this->createMock(AddressHandler::class),
			$this->createMock(FederationManager::class),
			$this->shareMapper,
			$this->appConfig,
			$this->createMock(IManager::class),
			$this->invitationMapper,
			$this->createMock(LoggerInterface::class),
			$this->createMock(ICacheFactory::class),
		);
	}

	public function testGetFederationIdFromSharedSecretReturnsInviterFromInvitation(): void {
		$invitation = new Invitation();
		$invitation->setInviterCloudId('alice@nextcloud.local');
		$this->invitationMapper->expects($this->once())
			->method('getByRemoteServerAndAccessToken')
			->with('nextcloud.local', 'secret1')
			->willReturn($invitation);
		$this->shareMapper->expects($this->never())->method('getFederatedShareByToken');

		$this->assertSame('alice@nextcloud.local', $this->provider->getFederationIdFromSharedSecret('secret1', [
			'remoteServerUrl' => 'https://nextcloud.local',
		]));
	}

	public function testGetFederationIdFromSharedSecretFallsBackToShareToken(): void {
		$this->invitationMapper->method('getByRemoteServerAndAccessToken')
			->willThrowException(new DoesNotExistException('not an invitation'));

		$share = new Share();
		$share->setUserCloudId('bob@nextcloud2.local');
		$this->shareMapper->expects($this->once())
			->method('getFederatedShareByToken')
			->with('secret1')
			->willReturn($share);

		$this->assertSame('bob@nextcloud2.local', $this->provider->getFederationIdFromSharedSecret('secret1', [
			'remoteServerUrl' => 'https://nextcloud2.local',
		]));
	}

	public function testGetFederationIdFromSharedSecretReturnsEmptyWhenUnknown(): void {
		$this->invitationMapper->method('getByRemoteServerAndAccessToken')
			->willThrowException(new DoesNotExistException('not an invitation'));
		$this->shareMapper->method('getFederatedShareByToken')
			->willThrowException(new DoesNotExistException('not a share'));

		$this->assertSame('', $this->provider->getFederationIdFromSharedSecret('secret1', [
			'remoteServerUrl' => 'https://nextcloud.local',
		]));
	}

	public function testGetFederationIdFromSharedSecretReturnsEmptyWithoutSecret(): void {
		$this->invitationMapper->expects($this->never())->method('getByRemoteServerAndAccessToken');
		$this->shareMapper->expects($this->never())->method('getFederatedShareByToken');

		$this->assertSame('', $this->provider->getFederationIdFromSharedSecret('', [
			'remoteServerUrl' => 'https://nextcloud.local',
		]));
	}

	private function enableFederation(): void {
		$this->appConfig->method('getValueString')->willReturn('1');
	}

	public function testNotificationReceivedShareAcceptedUpdatesShare(): void {
		$this->enableFederation();
		$share = new Share();
		$this->shareMapper->method('getFederatedShareByProjectIdAndUserCloudId')
			->with('projectId', 'user@remote.example.com', 'secret')
			->willReturn($share);
		$this->shareMapper->expects($this->once())->method('update')->with($share);
		$this->shareMapper->expects($this->never())->method('delete');

		$result = $this->provider->notificationReceived(
			FederationManager::NOTIFICATION_SHARE_ACCEPTED,
			'projectId',
			['sharedSecret' => 'secret', 'cloudId' => 'user@remote.example.com'],
		);
		$this->assertSame([], $result);
		$this->assertSame(Invitation::STATE_ACCEPTED, $share->getState());
	}

	public function testNotificationReceivedShareDeclinedDeletesShare(): void {
		$this->enableFederation();
		$share = new Share();
		$this->shareMapper->method('getFederatedShareByProjectIdAndUserCloudId')->willReturn($share);
		$this->shareMapper->expects($this->once())->method('delete')->with($share);
		$this->shareMapper->expects($this->never())->method('update');

		$result = $this->provider->notificationReceived(
			FederationManager::NOTIFICATION_SHARE_DECLINED,
			'projectId',
			['sharedSecret' => 'secret', 'cloudId' => 'user@remote.example.com'],
		);
		$this->assertSame([], $result);
	}

	public function testNotificationReceivedShareUnsharedDeletesInvitation(): void {
		$this->enableFederation();
		$invitation = new Invitation();
		$this->invitationMapper->method('getByRemoteAndToken')
			->with('projectId', 'remote.example.com', 'secret')
			->willReturn($invitation);
		$this->invitationMapper->expects($this->once())->method('delete')->with($invitation);

		$result = $this->provider->notificationReceived(
			FederationManager::NOTIFICATION_SHARE_UNSHARED,
			'projectId',
			['sharedSecret' => 'secret', 'remoteServerUrl' => 'https://remote.example.com'],
		);
		$this->assertSame([], $result);
	}

	public function testNotificationReceivedUnknownTypeThrows(): void {
		$this->shareMapper->expects($this->never())->method('update');
		$this->shareMapper->expects($this->never())->method('delete');
		$this->invitationMapper->expects($this->never())->method('delete');

		$this->expectException(BadRequestException::class);
		$this->provider->notificationReceived('UNKNOWN_TYPE', 'projectId', []);
	}
}
