<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Cospend\Service;

use OCA\Cospend\Db\Invitation;
use OCA\Cospend\Db\InvitationMapper;
use OCA\Cospend\Exception\CospendBasicException;
use OCP\App\IAppManager;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IConfig;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
class FederatedProjectServiceTest extends TestCase {

	private FederatedProjectService $federatedProjectService;
	private InvitationMapper&MockObject $invitationMapper;
	private IClient&MockObject $client;

	protected function setUp(): void {
		$this->invitationMapper = $this->createMock(InvitationMapper::class);
		$this->client = $this->createMock(IClient::class);

		$clientService = $this->createMock(IClientService::class);
		$clientService->method('newClient')->willReturn($this->client);
		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('getAppVersion')->willReturn('1.0.0');
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValueBool')->willReturn(false);

		$this->federatedProjectService = new FederatedProjectService(
			$clientService,
			$appManager,
			$config,
			$this->invitationMapper,
		);
		$this->federatedProjectService->userId = 'recipient';
	}

	private function makeInvitation(): Invitation {
		$invitation = new Invitation();
		$invitation->setId(42);
		$invitation->setUserId('recipient');
		$invitation->setState(Invitation::STATE_ACCEPTED);
		$invitation->setAccessToken('secret1');
		$invitation->setRemoteProjectId('proj1');
		$invitation->setRemoteProjectName('My remote project');
		$invitation->setRemoteServerUrl('remote.example.com');
		$invitation->setInviterCloudId('inviter@remote.example.com');
		return $invitation;
	}

	private function makeResponse(string $body, int $statusCode = 200): IResponse&MockObject {
		$response = $this->createMock(IResponse::class);
		$response->method('getBody')->willReturn($body);
		$response->method('getStatusCode')->willReturn($statusCode);
		return $response;
	}

	public function testParseFederatedProjectId(): void {
		$this->assertSame(['proj1', 'remote.example.com'], FederatedProjectService::parseFederatedProjectId('proj1@remote.example.com'));
	}

	public function testParseFederatedProjectIdWithAtInProjectId(): void {
		// project IDs hosted on old cospend versions may contain '@'
		$this->assertSame(['my@project', 'remote.example.com'], FederatedProjectService::parseFederatedProjectId('my@project@remote.example.com'));
	}

	public function testParseFederatedProjectIdWithoutAt(): void {
		$this->assertSame(['proj1'], FederatedProjectService::parseFederatedProjectId('proj1'));
	}

	public function testGetProjectInfoWithAccessLevelReturnsFederatedInfo(): void {
		$this->invitationMapper->method('getByRemoteProjectIdAndRemoteServer')->willReturn($this->makeInvitation());
		$this->client->method('get')->willReturn($this->makeResponse(json_encode([
			'ocs' => ['meta' => [], 'data' => ['name' => 'My remote project', 'members' => []]],
		])));

		$info = $this->federatedProjectService->getProjectInfoWithAccessLevel('proj1@remote.example.com', 'recipient');

		$this->assertSame('proj1@remote.example.com', $info['id']);
		$this->assertTrue($info['federated']);
		$this->assertSame('My remote project', $info['name']);
		$this->assertSame(42, $info['federation']['invitation_id']);
	}

	public function testRequestPassesVerifyOption(): void {
		$this->invitationMapper->method('getByRemoteProjectIdAndRemoteServer')->willReturn($this->makeInvitation());
		$this->client->expects($this->once())
			->method('get')
			->with($this->anything(), $this->callback(function (array $options) {
				return ($options['verify'] ?? null) === true
					&& ($options['timeout'] ?? null) === FederatedProjectService::REMOTE_TIMEOUT;
			}))
			->willReturn($this->makeResponse(json_encode([
				'ocs' => ['meta' => [], 'data' => ['name' => 'My remote project']],
			])));

		$this->federatedProjectService->getProjectInfoWithAccessLevel('proj1@remote.example.com', 'recipient');
	}

	public function testGetProjectInfoThrowsOnUnexpectedResponseBody(): void {
		$this->invitationMapper->method('getByRemoteProjectIdAndRemoteServer')->willReturn($this->makeInvitation());
		$this->client->method('get')->willReturn($this->makeResponse('<html>not json</html>'));

		$this->expectException(CospendBasicException::class);
		$this->federatedProjectService->getProjectInfoWithAccessLevel('proj1@remote.example.com', 'recipient');
	}

	public function testEditProjectThrowsOnUnexpectedResponseBody(): void {
		$this->invitationMapper->method('getByRemoteProjectIdAndRemoteServer')->willReturn($this->makeInvitation());
		$this->client->method('put')->willReturn($this->makeResponse(''));

		$this->expectException(CospendBasicException::class);
		$this->federatedProjectService->editProject('proj1@remote.example.com', 'New name');
	}

	public function testGetProjectInfoThrowsWhenInvitationIsMissing(): void {
		$this->invitationMapper->method('getByRemoteProjectIdAndRemoteServer')
			->willThrowException(new \OCP\AppFramework\Db\DoesNotExistException('none'));

		$this->expectException(\Exception::class);
		$this->federatedProjectService->getProjectInfoWithAccessLevel('proj1@remote.example.com', 'recipient');
	}

	public function testUserProxyAvatarRejectsPlainHttpRemote(): void {
		$this->client->expects($this->never())->method('get');

		$this->expectException(\Exception::class);
		$this->expectExceptionMessage('Unexpected remote server address');
		$this->federatedProjectService->getUserProxyAvatar('http://127.0.0.1:9001', 'bob', 44, false);
	}

	public function testUserProxyAvatarRejectsQueryAndFragmentInRemote(): void {
		$this->client->expects($this->never())->method('get');

		$this->expectException(\Exception::class);
		$this->expectExceptionMessage('Unexpected remote server address');
		$this->federatedProjectService->getUserProxyAvatar('https://remote.example.com/?x=1', 'bob', 44, false);
	}

	public function testUserProxyAvatarRejectsNonImageContent(): void {
		$this->client->method('get')->willReturn($this->makeResponse('<html>fake login page</html>'));

		$this->expectException(\Exception::class);
		$this->expectExceptionMessage('Unexpected avatar content type');
		$this->federatedProjectService->getUserProxyAvatar('https://remote.example.com', 'bob', 44, false);
	}

	public function testUserProxyAvatarReturnsImageContent(): void {
		// 1x1 transparent PNG
		$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', true);
		$this->client->expects($this->once())
			->method('get')
			->with('https://remote.example.com/index.php/avatar/bob%2F..%2F..%2Fadmin/44')
			->willReturn($this->makeResponse($png));

		$response = $this->federatedProjectService->getUserProxyAvatar('https://remote.example.com', 'bob/../../admin', 44, false);
		$this->assertSame('image/png', $response->getHeaders()['Content-Type']);
	}
}
