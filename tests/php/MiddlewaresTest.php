<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Cospend;

use OCA\Cospend\Activity\ActivityManager;
use OCA\Cospend\AppInfo\Application;
use OCA\Cospend\Controller\ApiController;
use OCA\Cospend\Controller\PublicApiController;
use OCA\Cospend\Db\BillMapper;
use OCA\Cospend\Db\Invitation;
use OCA\Cospend\Db\ProjectMapper;
use OCA\Cospend\Db\Share;
use OCA\Cospend\Db\ShareMapper;
use OCA\Cospend\Exception\CospendPublicAuthNotValidException;
use OCA\Cospend\Exception\CospendUserPermissionsException;
use OCA\Cospend\Middleware\PublicAuthMiddleware;
use OCA\Cospend\Middleware\UserPermissionMiddleware;
use OCA\Cospend\Service\CospendService;
use OCA\Cospend\Service\LocalProjectService;
use OCA\Cospend\Service\SharePasswordService;
use OCA\Cospend\Service\UserService;
use OCP\Activity\IManager;
use OCP\AppFramework\Http;
use OCP\Files\IRootFolder;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\Server;
use OCP\Share\IManager as IShareManager;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

#[AllowMockObjectsWithoutExpectations]
class MiddlewaresTest extends TestCase {

	private ApiController $apiController;
	private ApiController $apiController2;
	private IRequest|\PHPUnit\Framework\MockObject\MockObject $request;
	private ProjectMapper $projectMapper;
	private UserPermissionMiddleware $userPermissionMiddleware;
	private PublicAuthMiddleware $publicAuthMiddleware;
	private BillMapper $billMapper;
	private LocalProjectService $projectService;
	private PublicApiController $publicApiController;
	private CospendService $cospendService;
	private ShareMapper $shareMapper;

	public static function setUpBeforeClass(): void {
		// clear test users
		$userManager = Server::get(IUserManager::class);
		$user = $userManager->get('test');
		if ($user !== null) {
			$user->delete();
		}
		$user = $userManager->get('test2');
		if ($user !== null) {
			$user->delete();
		}

		// CREATE DUMMY USERS
		$u1 = $userManager->createUser('test', 'T0T0T0');
		$u1->setSystemEMailAddress('toto@toto.net');
		$u2 = $userManager->createUser('test2', 'T0T0T0');
		$groupManager = Server::get(IGroupManager::class);
		$groupManager->createGroup('group1test');
		$groupManager->get('group1test')->addUser($u1);
		$groupManager->createGroup('group2test');
		$groupManager->get('group2test')->addUser($u2);
	}

	protected function setUp(): void {
		$appName = Application::APP_ID;
		$this->request = $this->createMock(IRequest::class);

		$app = new Application();
		$c = $app->getContainer();

		$l10n = $c->get(IL10N::class);
		$this->billMapper = Server::get(BillMapper::class);
		$this->projectMapper = Server::get(ProjectMapper::class);

		$activityManager = new ActivityManager(
			Server::get(IManager::class),
			new UserService(
				$this->projectMapper,
				Server::get(IGroupManager::class),
				Server::get(IDBConnection::class),
			),
			$this->projectMapper,
			$this->billMapper,
			$l10n,
			Server::get(LoggerInterface::class),
			Server::get(IURLGenerator::class),
			'test'
		);

		$activityManager2 = new ActivityManager(
			Server::get(IManager::class),
			new UserService(
				$this->projectMapper,
				Server::get(IGroupManager::class),
				Server::get(IDBConnection::class),
			),
			$this->projectMapper,
			$this->billMapper,
			$l10n,
			Server::get(LoggerInterface::class),
			Server::get(IURLGenerator::class),
			'test2'
		);

		$this->projectService = Server::get(LocalProjectService::class);
		$this->cospendService = Server::get(CospendService::class);
		$this->shareMapper = Server::get(ShareMapper::class);

		$this->apiController = new ApiController(
			$appName,
			$this->request,
			Server::get(IShareManager::class),
			$l10n,
			$this->billMapper,
			$this->projectMapper,
			$this->projectService,
			$this->cospendService,
			$activityManager,
			Server::get(IRootFolder::class),
			'test'
		);

		$this->apiController2 = new ApiController(
			$appName,
			$this->request,
			Server::get(IShareManager::class),
			$l10n,
			$this->billMapper,
			$this->projectMapper,
			$this->projectService,
			$this->cospendService,
			$activityManager2,
			Server::get(IRootFolder::class),
			'test2'
		);

		$this->publicApiController = new PublicApiController(
			$appName,
			$this->request,
			$l10n,
			$this->billMapper,
			$this->shareMapper,
			$this->projectService,
			$activityManager,
		);

		$this->userPermissionMiddleware = new UserPermissionMiddleware(
			$this->projectService,
			$this->request,
			$l10n,
			Server::get(LoggerInterface::class),
		);

		$this->publicAuthMiddleware = new PublicAuthMiddleware(
			Server::get(ShareMapper::class),
			$this->request,
			$l10n,
			Server::get(LoggerInterface::class),
			Server::get(IConfig::class),
			Server::get(SharePasswordService::class),
		);
	}

	public static function tearDownAfterClass(): void {
		$app = new Application();
		$c = $app->getContainer();
		$userManager = Server::get(IUserManager::class);
		$user = $userManager->get('test');
		$user->delete();
		$user = $userManager->get('test2');
		$user->delete();
		$groupManager = Server::get(IGroupManager::class);
		$groupManager->get('group1test')->delete();
		$groupManager->get('group2test')->delete();
	}

	protected function tearDown(): void {
		// in case there was a failure and something was not deleted
		$this->apiController->deleteProject('superproj');
		$this->apiController->deleteProject('projtodel');
		$this->apiController->deleteProject('original');
		$this->apiController->deleteProject('newproject');
		$this->apiController->deleteProject('fed-test-proj');
		$this->apiController->deleteProject('throttle-meta-proj');
		$this->apiController->deleteProject('autosetlproj');
		$this->apiController->deleteProject('headerpass');
	}

	public function testAutoSettlementRequiresParticipantLevel() {
		$projectId = 'autosetlproj';
		// CREATE PROJECT owned by test
		$resp = $this->apiController->createProject($projectId, 'AutoSettlementProj');
		$this->assertEquals(Http::STATUS_OK, $resp->getStatus());

		$this->request
			->expects($this->any())
			->method('getParam')
			->with('projectId')
			->willReturn($projectId);

		// share with a viewer-level user: auto-settlement creates bills,
		// so it must require more than viewer access
		$resp = $this->apiController->createUserShare($projectId, 'test2', Application::ACCESS_LEVEL_VIEWER);
		$this->assertEquals(Http::STATUS_OK, $resp->getStatus());
		try {
			$this->userPermissionMiddleware->beforeController($this->apiController2, 'autoSettlement');
			$this->assertTrue(false, 'autoSettlement should be denied to viewer-level users');
		} catch (\Exception $e) {
			$this->assertInstanceOf(CospendUserPermissionsException::class, $e);
		}

		// participant level is enough (same level as createBill)
		$shareId = $this->apiController->getProjectInfo($projectId)
			->getData()['shares'][0]['id'];
		$resp = $this->apiController->editSharedAccessLevel($projectId, $shareId, Application::ACCESS_LEVEL_PARTICIPANT);
		$this->assertEquals(Http::STATUS_OK, $resp->getStatus());
		$this->userPermissionMiddleware->beforeController($this->apiController2, 'autoSettlement');
	}

	public function testUserPermission() {
		$projectId = 'superproj';
		// CREATE PROJECT owned by test
		$resp = $this->apiController->createProject($projectId, 'SuperProj');
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);
		$data = $resp->getData();
		$this->assertEquals($projectId, $data['id']);

		$this->request
			->expects($this->any())
			->method('getParam')
			->with('projectId')
			->willReturn($projectId);

		// owner
		$this->userPermissionMiddleware->beforeController($this->apiController, 'getProjectInfo');
		// other user with no access
		try {
			$this->userPermissionMiddleware->beforeController($this->apiController2, 'getProjectInfo');
			$this->assertTrue(false, 'Permission check should fail with apiController2');
		} catch (\Exception $e) {
			$this->assertInstanceOf(CospendUserPermissionsException::class, $e);
		}

		// other user
		$resp = $this->apiController->createUserShare($projectId, 'test2', Application::ACCESS_LEVEL_PARTICIPANT);
		$shareId = $resp->getData()['id'];
		// other user with enough access level
		$this->userPermissionMiddleware->beforeController($this->apiController2, 'getProjectInfo');
		// other user with insufficient access level
		try {
			$this->userPermissionMiddleware->beforeController($this->apiController2, 'editMember');
			$this->assertTrue(false, 'Permission check should fail with apiController2');
		} catch (\Exception $e) {
			$this->assertInstanceOf(CospendUserPermissionsException::class, $e);
		}
		// other user after changing share access level
		$this->apiController->editSharedAccessLevel($projectId, $shareId, Application::ACCESS_LEVEL_MAINTAINER);
		$this->userPermissionMiddleware->beforeController($this->apiController2, 'editMember');
		// after deleting shared access
		$this->apiController->deleteUserShare($projectId, $shareId);
		try {
			$this->userPermissionMiddleware->beforeController($this->apiController2, 'getProjectInfo');
			$this->assertTrue(false, 'Permission check should fail with apiController2');
		} catch (\Exception $e) {
			$this->assertInstanceOf(CospendUserPermissionsException::class, $e);
		}

		// other user member of a group with which the project is shared
		$resp = $this->apiController->createGroupShare($projectId, 'group2test', Application::ACCESS_LEVEL_PARTICIPANT);
		$shareId = $resp->getData()['id'];
		$this->userPermissionMiddleware->beforeController($this->apiController2, 'getProjectInfo');
		try {
			$this->userPermissionMiddleware->beforeController($this->apiController2, 'editMember');
			$this->assertTrue(false, 'Permission check should fail with apiController2');
		} catch (\Exception $e) {
			$this->assertInstanceOf(CospendUserPermissionsException::class, $e);
		}
		$this->apiController->editSharedAccessLevel($projectId, $shareId, Application::ACCESS_LEVEL_MAINTAINER);
		$this->userPermissionMiddleware->beforeController($this->apiController2, 'editMember');
		$this->apiController->deleteGroupShare($projectId, $shareId);
		try {
			$this->userPermissionMiddleware->beforeController($this->apiController2, 'getProjectInfo');
			$this->assertTrue(false, 'Permission check should fail with apiController2');
		} catch (\Exception $e) {
			$this->assertInstanceOf(CospendUserPermissionsException::class, $e);
		}
	}

	public function testUserPermissionWithAtInLocalProjectId(): void {
		// legacy local project ids may contain '@' and must not bypass the permission check
		$projectId = 'proj@todel';
		$this->projectMapper->createProject('ProjAt', $projectId, null, [], [], 'test');
		try {
			$this->request
				->expects($this->any())
				->method('getParam')
				->with('projectId')
				->willReturn($projectId);

			// owner passes
			$this->userPermissionMiddleware->beforeController($this->apiController, 'getProjectInfo');

			// a user with no access must be rejected (bypass regression test)
			try {
				$this->userPermissionMiddleware->beforeController($this->apiController2, 'getProjectInfo');
				$this->assertTrue(false, 'Permission check should fail for a local project id containing @');
			} catch (\Exception $e) {
				$this->assertInstanceOf(CospendUserPermissionsException::class, $e);
			}

			// a federated-style id which is not a local project is skipped
			// (its permissions are checked by FederationMiddleware)
			$this->request
				->expects($this->any())
				->method('getParam')
				->with('projectId')
				->willReturn('someproject@remote.example');
			$this->userPermissionMiddleware->beforeController($this->apiController, 'getProjectInfo');
		} finally {
			$dbProject = $this->projectMapper->find($projectId);
			if ($dbProject !== null) {
				$this->projectMapper->delete($dbProject);
			}
		}
	}

	public function testUserPermissionWithMissingProjectIdParam(): void {
		// a missing projectId cannot be permission-checked: deny by default
		// (previously crashed with a str_contains(null) deprecation + TypeError)
		$this->request
			->expects($this->any())
			->method('getParam')
			->with('projectId')
			->willReturn(null);
		$this->expectException(CospendUserPermissionsException::class);
		$this->userPermissionMiddleware->beforeController($this->apiController, 'getProjectInfo');
	}

	public function testPublicAuth() {
		$projectId = 'projtodel';
		// CREATE PROJECT owned by test
		$resp = $this->apiController->createProject($projectId, 'whatever');
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);
		$data = $resp->getData();
		$this->assertEquals($projectId, $data['id']);

		// create public share
		$resp = $this->apiController->createPublicShare($projectId);
		$data = $resp->getData();
		$shareId = $data['id'];
		$shareToken = $data['userid'];
		$requestResponse = [
			'token' => $shareToken,
			'password' => 'no-password',
		];

		$this->request
			->expects($this->any())
			->method('getParam')
			->willReturnCallback(static function ($key) use (&$requestResponse) {
				return $key === 'token'
					? $requestResponse['token']
					: $requestResponse['password'];
			});

		// success
		$this->publicAuthMiddleware->beforeController($this->publicApiController, 'publicGetProjectInfo');

		// should work with any password
		$requestResponse['token'] = $shareToken;
		$requestResponse['password'] = 'any password';
		$this->publicAuthMiddleware->beforeController($this->publicApiController, 'publicGetProjectInfo');

		// not enough permissions
		try {
			$this->publicAuthMiddleware->beforeController($this->publicApiController, 'publicEditMember');
			$this->assertTrue(false, 'Permission check should fail');
		} catch (\Exception $e) {
			$this->assertInstanceOf(CospendPublicAuthNotValidException::class, $e);
		}
		// enough permissions
		$this->apiController->editSharedAccessLevel($projectId, $shareId, Application::ACCESS_LEVEL_MAINTAINER);
		$this->publicAuthMiddleware->beforeController($this->publicApiController, 'publicEditMember');

		// wrong token
		$requestResponse['token'] = 'wrong token';
		$requestResponse['password'] = 'any password';

		try {
			$this->publicAuthMiddleware->beforeController($this->publicApiController, 'publicGetProjectInfo');
			$this->assertTrue(false, 'Permission check should fail');
		} catch (\Exception $e) {
			$this->assertInstanceOf(CospendPublicAuthNotValidException::class, $e);
		}

		// set password
		$this->apiController->editSharedAccess($projectId, $shareId, null, 'new password');
		$requestResponse['token'] = $shareToken;
		$requestResponse['password'] = 'new password';
		$this->publicAuthMiddleware->beforeController($this->publicApiController, 'publicGetProjectInfo');
		$requestResponse['token'] = $shareToken;
		$requestResponse['password'] = 'wrong password';
		try {
			$this->publicAuthMiddleware->beforeController($this->publicApiController, 'publicGetProjectInfo');
			$this->assertTrue(false, 'Permission check should fail');
		} catch (\Exception $e) {
			$this->assertInstanceOf(CospendPublicAuthNotValidException::class, $e);
		}
	}

	public function testPublicAuthHeaderPassword(): void {
		$projectId = 'headerpass';
		$resp = $this->apiController->createProject($projectId, 'HeaderPass');
		$this->assertEquals(Http::STATUS_OK, $resp->getStatus());
		$resp = $this->apiController->createPublicShare($projectId);
		$shareId = $resp->getData()['id'];
		$shareToken = $resp->getData()['userid'];
		$this->apiController->editSharedAccess($projectId, $shareId, null, 'secret pass');

		$requestResponse = [
			'token' => $shareToken,
			'password' => 'wrong path password',
			'header' => '',
		];
		$this->request
			->expects($this->any())
			->method('getParam')
			->willReturnCallback(static function ($key) use (&$requestResponse) {
				return $key === 'token' ? $requestResponse['token'] : $requestResponse['password'];
			});
		$this->request
			->expects($this->any())
			->method('getHeader')
			->willReturnCallback(static function ($key) use (&$requestResponse) {
				return $key === 'X-Cospend-Password' ? $requestResponse['header'] : '';
			});

		// without the header, the path password is used (legacy clients)
		try {
			$this->publicAuthMiddleware->beforeController($this->publicApiController, 'publicGetProjectInfo');
			$this->assertTrue(false, 'Wrong path password should be refused');
		} catch (\Exception $e) {
			$this->assertInstanceOf(CospendPublicAuthNotValidException::class, $e);
		}

		// with the header, it takes precedence over the path password
		$requestResponse['header'] = 'secret pass';
		$this->publicAuthMiddleware->beforeController($this->publicApiController, 'publicGetProjectInfo');

		// a wrong header password is refused as well
		$requestResponse['header'] = 'wrong';
		try {
			$this->publicAuthMiddleware->beforeController($this->publicApiController, 'publicGetProjectInfo');
			$this->assertTrue(false, 'Wrong header password should be refused');
		} catch (\Exception $e) {
			$this->assertInstanceOf(CospendPublicAuthNotValidException::class, $e);
		}
	}

	public function testPublicAuthThrottleMetadataDoesNotContainCredentials(): void {
		$projectId = 'throttle-meta-proj';
		$resp = $this->apiController->createProject($projectId, 'ThrottleMeta');
		$this->assertEquals(Http::STATUS_OK, $resp->getStatus());

		$resp = $this->apiController->createPublicShare($projectId);
		$data = $resp->getData();
		$shareId = $data['id'];
		$shareToken = $data['userid'];
		$this->apiController->editSharedAccess($projectId, $shareId, null, 'correct password');

		$wrongPassword = 'almost correct password';
		$requestResponse = ['token' => $shareToken, 'password' => $wrongPassword];
		$this->request
			->expects($this->any())
			->method('getParam')
			->willReturnCallback(static function ($key) use (&$requestResponse) {
				return $key === 'token' ? $requestResponse['token'] : $requestResponse['password'];
			});

		// force throttling regardless of the debug mode of the test instance
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValueBool')->willReturn(false);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$middleware = new PublicAuthMiddleware(
			Server::get(ShareMapper::class),
			$this->request,
			$l10n,
			Server::get(LoggerInterface::class),
			$config,
			Server::get(SharePasswordService::class),
		);

		$exception = null;
		try {
			$middleware->beforeController($this->publicApiController, 'publicGetProjectInfo');
			$this->fail('Wrong password should be rejected');
		} catch (CospendPublicAuthNotValidException $e) {
			$exception = $e;
		}
		$this->assertFalse(property_exists($exception, 'password'));

		$response = $middleware->afterException($this->publicApiController, 'publicGetProjectInfo', $exception);
		$this->assertEquals(Http::STATUS_UNAUTHORIZED, $response->getStatus());
		$this->assertTrue($response->isThrottled());
		$metadata = $response->getThrottleMetadata();
		$this->assertArrayNotHasKey('password', $metadata);
		$this->assertNotContains($wrongPassword, $metadata);
		$this->assertStringNotContainsString($wrongPassword, json_encode($metadata, JSON_THROW_ON_ERROR));
		// the token of the share is valid here, it must not be stored either
		$this->assertArrayNotHasKey('token', $metadata);
		$this->assertStringNotContainsString($shareToken, json_encode($metadata, JSON_THROW_ON_ERROR));
		$this->assertFalse(property_exists($exception, 'token'));
		$this->assertSame('invalid link password', $metadata['reason']);
	}

	public function testPublicAuthFederatedShare(): void {
		$projectId = 'fed-test-proj';
		$resp = $this->apiController->createProject($projectId, 'FedTest');
		$this->assertEquals(Http::STATUS_OK, $resp->getStatus());

		// Insert a federation share directly in PENDING state
		$shareToken = str_repeat('a', 64);
		$share = new Share();
		$share->setProjectId($projectId);
		$share->setUserId($shareToken);
		$share->setType(Share::TYPE_FEDERATION);
		$share->setAccessLevel(Application::ACCESS_LEVEL_PARTICIPANT);
		$share->setUserCloudId('remoteuser@remote.example.com');
		$share->setState(Invitation::STATE_PENDING);
		$insertedShare = $this->shareMapper->insert($share);

		$requestResponse = ['token' => $shareToken, 'password' => ''];
		$this->request
			->expects($this->any())
			->method('getParam')
			->willReturnCallback(static function ($key) use (&$requestResponse) {
				return $key === 'token' ? $requestResponse['token'] : $requestResponse['password'];
			});

		// Pending federation share must NOT grant access
		try {
			$this->publicAuthMiddleware->beforeController($this->publicApiController, 'publicGetProjectInfo');
			$this->assertTrue(false, 'Pending federation share should be rejected');
		} catch (\Exception $e) {
			$this->assertInstanceOf(CospendPublicAuthNotValidException::class, $e);
		}

		// Accept the share and verify access is now granted
		$insertedShare->setState(Invitation::STATE_ACCEPTED);
		$this->shareMapper->update($insertedShare);
		$this->publicAuthMiddleware->beforeController($this->publicApiController, 'publicGetProjectInfo');

		// Cleanup
		$this->shareMapper->delete($insertedShare);
		$this->apiController->deleteProject($projectId);
	}
}
