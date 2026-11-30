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
use OCP\Federation\ICloudIdManager;
use OCP\IAppConfig;
use OCP\ICacheFactory;
use OCP\IConfig;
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

	protected function setUp(): void {
		$this->invitationMapper = $this->createMock(InvitationMapper::class);
		$this->shareMapper = $this->createMock(ShareMapper::class);

		$this->provider = new CloudFederationProviderCospend(
			$this->createMock(ICloudIdManager::class),
			$this->createMock(IUserManager::class),
			$this->createMock(AddressHandler::class),
			$this->createMock(FederationManager::class),
			$this->shareMapper,
			$this->createMock(IConfig::class),
			$this->createMock(IAppConfig::class),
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
}
