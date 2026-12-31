<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Cospend\Service;

use OCA\Cospend\Activity\ActivityManager;
use OCA\Cospend\AppInfo\Application;
use OCA\Cospend\Controller\ApiController;
use OCA\Cospend\Controller\OldApiController;
use OCA\Cospend\Controller\PublicApiController;
use OCA\Cospend\Db\Bill;
use OCA\Cospend\Db\BillMapper;
use OCA\Cospend\Db\BillOwer;
use OCA\Cospend\Db\BillOwerMapper;
use OCA\Cospend\Db\MemberMapper;
use OCA\Cospend\Db\ProjectMapper;
use OCA\Cospend\Db\Share;
use OCA\Cospend\Db\ShareMapper;
use OCA\Cospend\Exception\CospendBasicException;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\OCS\OCSBadRequestException;
use OCP\Files\IRootFolder;
use OCP\IAppConfig;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserManager;
use OCP\Security\IHasher;
use OCP\Share\IManager;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
class LocalProjectServiceTest extends TestCase {

	private LocalProjectService $localProjectService;
	private BillMapper $billMapper;
	private MemberMapper $memberMapper;
	private ApiController $apiController;
	private ApiController $apiController2;

	public static function setUpBeforeClass(): void {
		$app = new Application();
		$c = $app->getContainer();

		// clear test users
		$userManager = $c->get(IUserManager::class);
		$user = $userManager->get('test');
		if ($user !== null) {
			$user->delete();
		}
		$user = $userManager->get('test2');
		if ($user !== null) {
			$user->delete();
		}
		$user = $userManager->get('test3');
		if ($user !== null) {
			$user->delete();
		}

		// CREATE DUMMY USERS
		$u1 = $userManager->createUser('test', 'T0T0T0');
		$u1->setSystemEMailAddress('toto@toto.net');
		$u2 = $userManager->createUser('test2', 'T0T0T0');
		$u3 = $userManager->createUser('test3', 'T0T0T0');
		$groupManager = $c->get(IGroupManager::class);
		$groupManager->createGroup('group1test');
		$groupManager->get('group1test')->addUser($u1);
		$groupManager->createGroup('group2test');
		$groupManager->get('group2test')->addUser($u2);
	}

	protected function setUp(): void {
		$appName = Application::APP_ID;
		$request = $this->getMockBuilder('\OCP\IRequest')
			->disableOriginalConstructor()
			->getMock();

		$app = new Application();
		$c = $app->getContainer();
		$this->billMapper = $c->get(BillMapper::class);
		$this->memberMapper = $c->get(MemberMapper::class);
		$this->localProjectService = $c->get(LocalProjectService::class);
		$this->apiController = new ApiController(
			$appName,
			$request,
			$c->get(IManager::class),
			$c->get(IL10N::class),
			$this->billMapper,
			$c->get(ProjectMapper::class),
			$this->localProjectService,
			$c->get(CospendService::class),
			$c->get(ActivityManager::class),
			$c->get(IRootFolder::class),
			'test'
		);

		$this->apiController2 = new ApiController(
			$appName,
			$request,
			$c->get(IManager::class),
			$c->get(IL10N::class),
			$this->billMapper,
			$c->get(ProjectMapper::class),
			$this->localProjectService,
			$c->get(CospendService::class),
			$c->get(ActivityManager::class),
			$c->get(IRootFolder::class),
			'test2'
		);

		$this->deleteTestProjects();
	}

	public static function tearDownAfterClass(): void {
		$app = new Application();
		$c = $app->getContainer();
		$userManager = $c->get(IUserManager::class);
		$user = $userManager->get('test');
		$user->delete();
		$user = $userManager->get('test2');
		$user->delete();
		$user = $userManager->get('test3');
		$user->delete();
		$groupManager = $c->get(IGroupManager::class);
		$groupManager->get('group1test')->delete();
		$groupManager->get('group2test')->delete();
	}

	protected function tearDown(): void {
		$this->deleteTestProjects();
	}

	private function deleteTestProjects(): void {
		// in case there was a failure and something was not deleted
		$projIds = [
			'superproj',
			'projtodel',
			'original',
			'newproject',
			'superprojS',
			'tsl',
			'tdm',
			'tdmt',
			'testGetSettlement',
			'tpbo',
			'123456',
			'fedproj',
			'delforb',
			'trashforb',
			'circleshare',
			'catcolor',
			'limitcap',
			'memberuser',
			'finitenum',
			'billleni',
			'commentlen',
			'tdupow',
			'tmemorder',
			'tmemcolor',
		];
		foreach ($projIds as $projId) {
			try {
				$this->localProjectService->deleteProject($projId);
			} catch (\Throwable $t) {
			}
		}
	}

	public function testPage() {
		// CREATE PROJECT
		$result = $this->localProjectService->createProject('SuperProj', 'superproj', null, 'toto');
		$this->assertEquals('superproj', $result['id']);

		$this->expectException(\OCP\DB\Exception::class);
		$this->localProjectService->createProject('SuperProj', 'superproj', null, 'toto');

		$this->expectException(CospendBasicException::class);
		$resp = $this->localProjectService->createProject('super/proj', 'SuperProj', 'toto');

		// get project names
		$res = $this->localProjectService->getProjectNames(null);
		$this->assertEquals(0, count($res));

		// create members
		$member = $this->localProjectService->createMember('superproj', 'bobby', 1, true, '', null);
		$idMember1 = $member['id'];

		$member = $this->localProjectService->createMember('superproj', 'robert');
		$idMember2 = $member['id'];

		$resp = $this->apiController->createMember('superproj', 'robert3');
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);
		$data = $resp->getData();
		$idMember3 = $data['id'];

		// get members
		$members = $this->localProjectService->getMembers('superproj', 'name', 0);
		$this->assertEquals(3, count($members));
		$members = $this->localProjectService->getMembers('superproj', 'name', 2147483646);
		$this->assertEquals(0, count($members));

		// already exists
		$res = $this->localProjectService->createMember('superproj', 'robert3');
		$this->assertTrue(isset($res['error']));
		$this->assertFalse(isset($res['id']));

		// invalid name
		$res = $this->localProjectService->createMember('superproj', 'robert/4');
		$this->assertTrue(isset($res['error']));
		$this->assertFalse(isset($res['id']));

		$res = $this->localProjectService->createMember('superproj', '');
		$this->assertTrue(isset($res['error']));
		$this->assertFalse(isset($res['id']));

		// invalid weight
		$res = $this->localProjectService->createMember('superproj', 'robert4', -1.0);
		$this->assertTrue(isset($res['error']));
		$this->assertFalse(isset($res['id']));

		// weight 0 is valid
		$res = $this->localProjectService->createMember('superproj', 'zerow', 0.0);
		$this->assertFalse(isset($res['error']));
		$this->assertTrue(isset($res['id']));
		$this->assertEquals(0.0, $res['weight']);
		$this->localProjectService->deleteMember('superproj', $res['id']);

		// delete the member
		$resp = $this->apiController->editMember('superproj', $idMember3, null, null, false);
		$this->assertNull($resp->getData());
		$this->assertNull($this->localProjectService->getMemberById('superproj', $idMember3));

		$resp = $this->apiController->createMember('superproj', 'robert4', 'test', 1.2, 0, '#123456');
		$status = $resp->getStatus();
		$data = $resp->getData();
		$this->assertEquals(Http::STATUS_OK, $status, json_encode($data));
		$idMember4 = $data['id'];

		$member = $this->localProjectService->getMemberByUserid('superproj', 'test');
		$this->assertNotNull($member);
		$this->assertTrue(isset($member['name']));
		$this->assertEquals('robert4', $member['name']);

		$this->localProjectService->editMember('superproj', $idMember4, null, null, null, null, '');
		$member = $this->localProjectService->getMemberByUserid('superproj', 'test');
		$this->assertNotNull($member['color']);

		// delete the member
		$this->localProjectService->deleteMember('superproj', $idMember4);
		$this->assertNull($this->localProjectService->getMemberById('superproj', $idMember4));

		try {
			$this->localProjectService->deleteMember('superproj', -1);
			$this->assertFalse(true);
		} catch (CospendBasicException $e) {
		}

		// create member with unauthorized user
		$resp = $this->apiController2->createMember('superproj', 'bobby');
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_BAD_REQUEST, $status);

		// create member with invalid color
		$resp = $this->apiController->createMember('superproj', 'jojo', null, 1.2, 1, '#zz');
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_BAD_REQUEST, $status);

		// add categories and payment modes
		$resp = $this->apiController->createCategory('superproj', 'cat1', 'i', '#123465', 2);
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);
		$idCat1 = $resp->getData();
		$resp = $this->apiController->createCategory('superproj', 'cat2', 'a', '#456789', 3);
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);
		$idCat2 = $resp->getData();
		$resp = $this->apiController->createCategory('superproj', 'cat3', 'a', '#456789', 4);
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);
		$idCat3 = $resp->getData();

		// delete category
		$this->localProjectService->deleteCategory('superproj', $idCat3);
		try {
			$cat3 = $this->localProjectService->getCategory('superproj', $idCat3);
			$this->assertFalse(true);
		} catch (CospendBasicException $e) {
		}

		try {
			$this->localProjectService->deleteCategory('superproj', -1);
			$this->assertFalse(true);
		} catch (DoesNotExistException $e) {
		}

		// check cat values
		$cat2 = $this->localProjectService->getCategory('superproj', $idCat2);
		$this->assertNotNull($cat2);
		$this->assertEquals('cat2', $cat2['name']);
		$this->assertEquals('a', $cat2['icon']);
		$this->assertEquals('#456789', $cat2['color']);

		$res = $this->localProjectService->editCategory('superproj', $idCat2, 'cat2_renamed', 'b', '#987654');
		$this->assertFalse(isset($res['message']));
		$res = $this->localProjectService->editCategory('superproj', $idCat2, '', 'b', '#987654');
		$this->assertTrue(isset($res['message']));
		$res = $this->localProjectService->editCategory('superproj', -1, 'cat2_renamed', 'b', '#987654');
		$this->assertTrue(isset($res['message']));
		$cat2 = $this->localProjectService->getCategory('superproj', $idCat2);
		$this->assertNotNull($cat2);
		$this->assertEquals('cat2_renamed', $cat2['name']);
		$this->assertEquals('b', $cat2['icon']);
		$this->assertEquals('#987654', $cat2['color']);

		$resp = $this->apiController->createPaymentMode('superproj', 'pm1', 'i', '#123465', 2);
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);
		$idPm1 = $resp->getData();
		$resp = $this->apiController->createPaymentMode('superproj', 'pm2', 'a', '#456789', 3);
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);
		$idPm2 = $resp->getData();
		$resp = $this->apiController->createPaymentMode('superproj', 'pm3', 'a', '#456789', 4);
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);
		$idPm3 = $resp->getData();

		// delete pm
		$this->localProjectService->deletePaymentMode('superproj', $idPm3);
		try {
			$pm3 = $this->localProjectService->getPaymentMode('superproj', $idPm3);
			$this->assertFalse(true);
		} catch (CospendBasicException $e) {
		}

		try {
			$this->localProjectService->deletePaymentMode('superproj', -1);
			$this->assertFalse(true);
		} catch (DoesNotExistException $e) {
		}

		// check pm values
		$pm2 = $this->localProjectService->getPaymentMode('superproj', $idPm2);
		$this->assertNotNull($pm2);
		$this->assertEquals('pm2', $pm2['name']);
		$this->assertEquals('a', $pm2['icon']);
		$this->assertEquals('#456789', $pm2['color']);

		$res = $this->localProjectService->editPaymentMode('superproj', $idPm2, 'pm2_renamed', 'b', '#987654');
		$this->assertFalse(isset($res['message']));
		$res = $this->localProjectService->editPaymentMode('superproj', $idPm2, '', 'b', '#987654');
		$this->assertTrue(isset($res['message']));
		$res = $this->localProjectService->editPaymentMode('superproj', -1, 'pm2_renamed', 'b', '#987654');
		$this->assertTrue(isset($res['message']));
		$pm2 = $this->localProjectService->getPaymentMode('superproj', $idPm2);
		$this->assertNotNull($pm2);
		$this->assertEquals('pm2_renamed', $pm2['name']);
		$this->assertEquals('b', $pm2['icon']);
		$this->assertEquals('#987654', $pm2['color']);

		// create project with no contact email
		$result = $this->localProjectService->createProject('dummy proj', 'dummyproj', null, 'test');
		$this->assertTrue(isset($result['id']));
		$this->assertEquals('dummyproj', $result['id']);
		// delete this project
		$this->localProjectService->deleteProject('dummyproj');
		// delete unexisting project
		try {
			$this->localProjectService->deleteProject('dummyproj2');
			$this->assertFalse(true);
		} catch (CospendBasicException $e) {
		}

		// get members
		$resp = $this->apiController->getLocalProjects();
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);
		$data = $resp->getData();
		//var_dump($data);
		$this->assertEquals(1, count($data));
		$this->assertEquals(2, count($data[0]['members']));

		// get project info
		$resp = $this->apiController->getProjectInfo('superproj');
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);
		$data = $resp->getData();
		$this->assertEquals('superproj', $data['id']);
		$this->assertEquals('SuperProj', $data['name']);
		$this->assertEquals('test', $data['userid']);
		foreach ($data['balance'] as $mid => $balance) {
			$this->assertEquals(0, $balance);
		}
		foreach ($data['members'] as $mid => $memberInfo) {
			$this->assertTrue(in_array($memberInfo['name'], ['robert', 'bobby']));
		}

		// TODO find a way to register the user permission middleware
		//		$resp = $this->apiController->getProjectInfo('superprojdoesnotexist');
		//		$status = $resp->getStatus();
		//		$this->assertEquals(Http::STATUS_UNAUTHORIZED, $status);

		// edit member
		$resp = $this->apiController->editMember('superproj', $idMember1, 'roberto', 1.2, true, '#112233', 'test');
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);
		$data = $resp->getData();
		$this->assertFalse(isset($data['message']));
		$this->assertTrue(isset($data['id']));
		$this->assertEquals('test', $data['userid']);
		$this->assertEquals('roberto', $data['name']);
		$this->assertEquals(1.2, $data['weight']);
		$this->assertTrue($data['activated']);
		$resp = $this->apiController->editMember('superproj', $idMember1, 'roberto', 1, true, '', '');
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);
		$data = $resp->getData();
		$this->assertEquals(null, $data['userid']);

		//		$resp = $this->apiController->editMember('superprojdoesnotexist', $idMember1, 'roberto', 1, true);
		//		$status = $resp->getStatus();
		//		$this->assertEquals(Http::STATUS_UNAUTHORIZED, $status);
		//		$data = $resp->getData();
		//		$this->assertTrue(isset($data['message']));
		//		$this->assertFalse(isset($data['id']));

		// member does not exist
		$resp = $this->apiController->editMember('superproj', -1, 'roberto', 1, true);
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_BAD_REQUEST, $status);
		$data = $resp->getData();
		$this->assertTrue(isset($data['name']));
		$this->assertFalse(isset($data['id']));

		// name the user like an existing user
		$resp = $this->apiController->editMember('superproj', $idMember1, 'robert', 1, true);
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_BAD_REQUEST, $status);
		$data = $resp->getData();
		$this->assertTrue(isset($data['name']));
		$this->assertFalse(isset($data['id']));

		// invalid name
		$resp = $this->apiController->editMember('superproj', $idMember1, 'robert/invalid', 1, true);
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_BAD_REQUEST, $status);
		$data = $resp->getData();
		$this->assertTrue(isset($data['name']));
		$this->assertFalse(isset($data['id']));

		// invalid color
		$resp = $this->apiController->editMember('superproj', $idMember1, 'robertvalid', 1, true, '#zz');
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_BAD_REQUEST, $status);
		$data = $resp->getData();
		$this->assertTrue(isset($data['color']));
		$this->assertFalse(isset($data['id']));

		// invalid weight
		$resp = $this->apiController->editMember('superproj', $idMember1, 'robert3', -1, true);
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_BAD_REQUEST, $status);
		$data = $resp->getData();
		$this->assertTrue(isset($data['weight']));
		$this->assertFalse(isset($data['id']));

		// weight 0 is valid
		$resp = $this->apiController->editMember('superproj', $idMember1, null, 0, true);
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status, json_encode($resp->getData()));
		$data = $resp->getData();
		$this->assertEquals(0, $data['weight']);
		// restore the weight, later balance assertions rely on it
		$resp = $this->apiController->editMember('superproj', $idMember1, null, 1, true);
		$this->assertEquals(Http::STATUS_OK, $resp->getStatus(), json_encode($resp->getData()));

		// create bills
		$resp = $this->apiController->createBill(
			'superproj', '2019-01-22', 'boomerang', $idMember1,
			$idMember1 . ',' . $idMember2, 22.5, Application::FREQUENCY_NO, null, $idPm1, $idCat1,
			0, '2049-01-01'
		);
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);
		$data = $resp->getData();
		$idBill1 = $data;

		// check bill values
		$bill = $this->billMapper->getBill('superproj', $idBill1);
		$this->assertNotNull($bill);
		$this->assertEquals('boomerang', $bill['what']);
		$this->assertEquals('2019-01-22', $bill['date']);
		$this->assertEquals($idMember1, $bill['payer_id']);
		$this->assertEquals(22.5, $bill['amount']);
		$this->assertEquals(Application::FREQUENCY_NO, $bill['repeat']);
		$this->assertEquals('n', $bill['paymentmode']);
		$this->assertEquals($idPm1, $bill['paymentmodeid']);
		$this->assertEquals($idCat1, $bill['categoryid']);
		$this->assertEquals(0, $bill['repeatallactive']);
		$this->assertEquals('2049-01-01', $bill['repeatuntil']);
		$this->assertEquals(1, $bill['repeatfreq']);
		$this->assertEquals(null, $bill['comment']);
		$this->assertTrue(count($bill['owers']) === 2);
		$this->assertTrue($bill['owers'][0]['id'] === $idMember1 || $bill['owers'][0]['id'] === $idMember2);
		$this->assertTrue($bill['owers'][1]['id'] === $idMember1 || $bill['owers'][1]['id'] === $idMember2);
		$this->assertTrue(count($bill['owerIds']) === 2);
		$this->assertTrue(in_array($idMember1, $bill['owerIds']));
		$this->assertTrue(in_array($idMember2, $bill['owerIds']));

		$resp = $this->apiController->createBill('superproj', '2019-01-25', 'agua', $idMember2, $idMember1, 12.3, 'n');
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);
		$data = $resp->getData();
		$idBill2 = $data;

		// with null data
		$resp = $this->apiController->createBill(
			'superproj', '2019-01-25', null, $idMember2, $idMember1, 12.3, 'n',
			null, null, null, 0, ''
		);
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);
		$data = $resp->getData();
		$idBill3 = $data;

		$member2BillIds = $this->memberMapper->getBillIdsOfMember($idMember2);
		$this->assertTrue(in_array($idBill3, $member2BillIds));

		$this->localProjectService->deleteBill('superproj', $idBill3);

		// check payment mode old id is set when using one default payment mode
		// get a default payment mode
		$pms = $this->localProjectService->getCategoriesOrPaymentModes('superproj', false);
		$oneDefPm = null;
		foreach ($pms as $pm) {
			if (isset($pm['old_id']) && $pm['old_id'] !== null && $pm['old_id'] !== '') {
				$oneDefPm = $pm;
				break;
			}
		}
		$this->assertNotNull($oneDefPm);
		// add a bill with this payment mode
		$resp = $this->apiController->createBill(
			'superproj', '2019-01-22', 'boomerang', $idMember1,
			$idMember1 . ',' . $idMember2, 22.5, Application::FREQUENCY_NO, null, $oneDefPm['id'], $idCat1,
			0, '2049-01-01'
		);
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);
		$data = $resp->getData();
		$idBillPm = $data;

		$bill = $this->billMapper->getBill('superproj', $idBillPm);
		$this->assertNotNull($bill);
		$this->assertEquals($oneDefPm['old_id'], $bill['paymentmode']);
		$this->assertEquals($oneDefPm['id'], $bill['paymentmodeid']);

		// check the same with bill edition
		// get another default payment mode
		$otherDefPm = null;
		foreach ($pms as $pm) {
			if (isset($pm['old_id']) && $pm['old_id'] !== null && $pm['old_id'] !== '' && $pm['old_id'] !== $oneDefPm['old_id']) {
				$otherDefPm = $pm;
				break;
			}
		}
		$this->assertNotNull($otherDefPm);
		// edit a bill with this payment mode
		$resp = $this->apiController->editBill(
			'superproj', $idBillPm, '2019-01-22', 'boomerang', $idMember1,
			$idMember1 . ',' . $idMember2, 22.5, Application::FREQUENCY_NO, null, $otherDefPm['id'], $idCat1,
			0, '2049-01-01'
		);
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);
		$data = $resp->getData();
		$this->assertEquals($idBillPm, $data);

		$bill = $this->billMapper->getBill('superproj', $idBillPm);
		$this->assertNotNull($bill);
		$this->assertEquals($otherDefPm['old_id'], $bill['paymentmode']);
		$this->assertEquals($otherDefPm['id'], $bill['paymentmodeid']);

		$resp = $this->apiController->editBill(
			'superproj', $idBillPm, '2019-01-22', 'boomerang', $idMember1,
			$idMember1 . ',' . $idMember2, 22.5, Application::FREQUENCY_NO, $oneDefPm['old_id'], null, $idCat1,
			0, '2049-01-01'
		);
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);
		$data = $resp->getData();
		$this->assertEquals($idBillPm, $data);
		$bill = $this->billMapper->getBill('superproj', $idBillPm);
		$this->assertNotNull($bill);
		$this->assertEquals($oneDefPm['old_id'], $bill['paymentmode']);
		$this->assertEquals($oneDefPm['id'], $bill['paymentmodeid']);
		$this->localProjectService->deleteBill('superproj', $idBillPm);

		// add bill with old pm id, it should affect the matching default pm
		$resp = $this->apiController->createBill(
			'superproj', '2019-01-22', 'boomerang', $idMember1,
			$idMember1 . ',' . $idMember2, 22.5, Application::FREQUENCY_NO,
			'c', null, $idCat1,
			0, '2049-01-01'
		);
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);
		$data = $resp->getData();
		$idBillOldPmId = $data;
		$bill = $this->billMapper->getBill('superproj', $idBillOldPmId);
		$this->assertNotNull($bill);
		$this->assertEquals('c', $bill['paymentmode']);
		$this->assertTrue(isset($bill['paymentmodeid']));
		$pmId = $bill['paymentmodeid'];
		$pm = $this->localProjectService->getPaymentMode('superproj', $pmId);
		$this->assertNotNull($pm);
		$this->assertEquals('c', $pm['old_id']);
		$this->localProjectService->deleteBill('superproj', $idBillOldPmId);

		// more invalid data
		$resp = $this->apiController->createBill(
			'superproj', '2019-01-25', null, null, $idMember1, 12.3, 'n',
			null, null, null, 0, '',
		);
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_BAD_REQUEST, $status);

		$resp = $this->apiController->createBill(
			'superproj', '2019-01-25', null, $idMember2, $idMember1, null, 'n',
			null, null, null, 0, '',
		);
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_BAD_REQUEST, $status);

		//		$resp = $this->apiController->createBill('superprojdoesnotexist', '2019-01-20', 'lala', $idMember2, $idMember1, 12.3, 'n');
		//		$status = $resp->getStatus();
		//		$this->assertEquals(Http::STATUS_UNAUTHORIZED, $status);

		$resp = $this->apiController->createBill('superproj', 'aa-aa', 'lala', $idMember2, $idMember1, 12.3, 'n');
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_BAD_REQUEST, $status);
		$data = $resp->getData();
		$this->assertTrue(isset($data['error'], $data['error']['date']));
		$this->assertFalse(isset($data['inserted_id']));

		$resp = $this->apiController->createBill('superproj', '2019-01-20', 'lala', -1, $idMember1, 12.3, 'n');
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_BAD_REQUEST, $status);
		$data = $resp->getData();
		$this->assertTrue(isset($data['error'], $data['error']['payer']));
		$this->assertFalse(isset($data['inserted_id']));

		$resp = $this->apiController->createBill('superproj', '2019-01-20', 'lala', $idMember2, -1, 12.3, 'n');
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_BAD_REQUEST, $status);
		$data = $resp->getData();
		$this->assertTrue(isset($data['error'], $data['error']['payed_for']));
		$this->assertFalse(isset($data['inserted_id']));

		$resp = $this->apiController->createBill('superproj', '2019-01-20', 'lala', $idMember2, '', 12.3, 'n');
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_BAD_REQUEST, $status);
		$data = $resp->getData();
		$this->assertTrue(isset($data['error'], $data['error']['payed_for']));
		$this->assertFalse(isset($data['inserted_id']));

		$resp = $this->apiController->createBill('superproj', '2019-01-20', 'lala', $idMember2, $idMember1, 12.3, '');
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_BAD_REQUEST, $status);
		$data = $resp->getData();
		$this->assertTrue(isset($data['error'], $data['error']['repeat']));
		$this->assertFalse(isset($data['inserted_id']));

		$resp = $this->apiController->createBill('superproj', '2019-01-20', 'lala', $idMember2, $idMember1, 12.3, 'zzz');
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_BAD_REQUEST, $status);
		$data = $resp->getData();
		$this->assertTrue(isset($data['error'], $data['error']['repeat']));
		$this->assertFalse(isset($data['inserted_id']));

		$resp = $this->apiController->createBill('superproj', '', 'lala', $idMember2, $idMember1, 12.3, 'n');
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_BAD_REQUEST, $status);
		$data = $resp->getData();
		$this->assertTrue(isset($data['error'], $data['error']['message']));
		$this->assertFalse(isset($data['inserted_id']));

		$resp = $this->apiController->createBill('superproj', '2019-01-20', 'lala', $idMember2, $idMember1 . ',aa', 12.3, 'n');
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_BAD_REQUEST, $status);
		$data = $resp->getData();
		$this->assertTrue(isset($data['error'], $data['error']['payed_for']));
		$this->assertFalse(isset($data['inserted_id']));

		// get all bill ids
		$ids = $this->billMapper->getAllBillIds('superproj');
		$this->assertTrue(in_array($idBill1, $ids));

		// edit bill
		$resp = $this->apiController->editBill(
			'superproj', $idBill1, '2039-02-02', 'kangaroo', $idMember2,
			$idMember1 . ',' . $idMember2, 99, Application::FREQUENCY_MONTHLY, null,
			$idPm2, $idCat2, 1, '2021-09-10',
			null, 'newcom', 2
		);
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);

		// check bill values
		$bill = $this->billMapper->getBill('superproj', $idBill1);
		$this->assertNotNull($bill);
		$this->assertEquals('kangaroo', $bill['what']);
		$this->assertEquals('2039-02-02', $bill['date']);
		$this->assertEquals($idMember2, $bill['payer_id']);
		$this->assertEquals(99, $bill['amount']);
		$this->assertEquals(Application::FREQUENCY_MONTHLY, $bill['repeat']);
		$this->assertEquals('n', $bill['paymentmode']);
		$this->assertEquals($idPm2, $bill['paymentmodeid']);
		$this->assertEquals($idCat2, $bill['categoryid']);
		$this->assertEquals(1, $bill['repeatallactive']);
		$this->assertEquals('2021-09-10', $bill['repeatuntil']);
		$this->assertEquals(2, $bill['repeatfreq']);
		$this->assertEquals('newcom', $bill['comment']);
		$this->assertTrue(count($bill['owers']) === 2);
		$this->assertTrue($bill['owers'][0]['id'] === $idMember1 || $bill['owers'][0]['id'] === $idMember2);
		$this->assertTrue($bill['owers'][1]['id'] === $idMember1 || $bill['owers'][1]['id'] === $idMember2);
		$this->assertTrue(count($bill['owerIds']) === 2);
		$this->assertTrue(in_array($idMember1, $bill['owerIds']));
		$this->assertTrue(in_array($idMember2, $bill['owerIds']));

		// set cat/pm order
		$this->localProjectService->editProject(
			'superproj', 'proj', null,
			null, null, null,
			Application::SORT_ORDER_MOST_USED, Application::SORT_ORDER_MOST_USED
		);
		// check categories/pm
		$cats = $this->localProjectService->getCategoriesOrPaymentModes('superproj');
		$this->assertTrue(count($cats) === count($this->localProjectService->defaultCategories) + 2);
		$this->assertEquals(0, $cats[$idCat2]['order'], 'order of cat2 should be 0 but is ' . $cats[$idCat2]['order']);
		$pms = $this->localProjectService->getCategoriesOrPaymentModes('superproj', false);
		$this->assertTrue(count($pms) === count($this->localProjectService->defaultPaymentModes) + 2);
		$this->assertEquals(0, $pms[$idPm2]['order'], 'order of pm2 should be 0 but is ' . $pms[$idPm2]['order']);

		// set cat/pm order
		$this->localProjectService->editProject(
			'superproj', 'proj', null,
			null, null, null,
			Application::SORT_ORDER_RECENTLY_USED, Application::SORT_ORDER_RECENTLY_USED
		);
		// check categories/pm
		$cats = $this->localProjectService->getCategoriesOrPaymentModes('superproj');
		$this->assertEquals(count($this->localProjectService->defaultCategories) + 2, count($cats));
		$this->assertEquals(0, $cats[$idCat2]['order']);
		$pms = $this->localProjectService->getCategoriesOrPaymentModes('superproj', false);
		$this->assertEquals(count($this->localProjectService->defaultPaymentModes) + 2, count($pms));
		$this->assertEquals(0, $pms[$idPm2]['order']);

		$resp = $this->apiController->editBill(
			'superproj', $idBill1, null, 'boomerang', $idMember2,
			$idMember1 . ',' . $idMember2, 99, Application::FREQUENCY_MONTHLY, null,
			null, null, 1, '',
			123456789, 'newcom', 2
		);
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);
		// check bill values
		$bill = $this->billMapper->getBill('superproj', $idBill1);
		$this->assertNotNull($bill);
		$this->assertEquals(123456789, $bill['timestamp']);

		//		$resp = $this->apiController->editBill('superprojdoesnotexist', $idBill1, '2019-01-20', 'boomerang', $idMember1, $idMember1.','.$idMember2, 99, 'n');
		//		$status = $resp->getStatus();
		//		$this->assertEquals(Http::STATUS_UNAUTHORIZED, $status);

		$resp = $this->apiController->editBill('superproj', -1, '2019-01-20', 'boomerang', $idMember1, $idMember1 . ',' . $idMember2, 99, 'n');
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_BAD_REQUEST, $status);

		$resp = $this->apiController->editBill(
			'superproj', $idBill1, '2019-01-20', 'boomerang', $idMember1,
			$idMember1 . ',' . $idMember2, 99, Application::FREQUENCY_MONTHLY . 'wrong_value', null,
			null, null, null, null,
			null, 'newcom', 2
		);
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_BAD_REQUEST, $status);

		$resp = $this->apiController->editBill('superproj', $idBill1, '2019-01-20', '', $idMember1, $idMember1 . ',' . $idMember2, 99, 'n');
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);

		$resp = $this->apiController->editBill('superproj', $idBill1, '2019-01-20', 'boomerang', $idMember1, $idMember1 . ',' . $idMember2, 99, '');
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);

		// invalid date
		$resp = $this->apiController->editBill('superproj', $idBill1, 'aaa', 'boomerang', $idMember1, $idMember1 . ',' . $idMember2, 99, '');
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_BAD_REQUEST, $status);

		$resp = $this->apiController->editBill('superproj', $idBill1, '2019-01-20', 'boomerang', 0, $idMember1 . ',' . $idMember2, 99, 'n');
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_BAD_REQUEST, $status);

		$resp = $this->apiController->editBill('superproj', $idBill1, '2019-01-20', 'boomerang', $idMember1, '0,' . $idMember2, 99, 'n');
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_BAD_REQUEST, $status);

		$resp = $this->apiController->editBill('superproj', $idBill1, '2019-01-20', 'boomerang', $idMember1, 'aa', 99, 'n');
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_BAD_REQUEST, $status);

		// currencies
		$this->localProjectService->editProject('superproj', 'SuperProj', null, null, 'euro');
		$currencyId = $this->localProjectService->createCurrency('superproj', 'dollar', 1.5);
		$this->assertTrue($currencyId > 0);

		$currencyId2 = $this->localProjectService->createCurrency('superproj', 'dollar2', 1.5);
		$this->assertTrue($currencyId2 > 0);
		$res = $this->localProjectService->editCurrency('superproj', $currencyId2, 'dolrenamed', 2);
		$this->assertFalse(isset($res['message']));
		$this->assertEquals('dolrenamed', $res['name']);
		$this->assertEquals(2, $res['exchange_rate']);
		$this->assertEquals($currencyId2, $res['id']);
		try {
			$res = $this->localProjectService->editCurrency('superproj', $currencyId2, '', 0);
			$this->assertFalse(true);
		} catch (CospendBasicException) {
		}
		try {
			$res = $this->localProjectService->editCurrency('superproj', -1, 'dolrenamed', 2);
			$this->assertFalse(true);
		} catch (CospendBasicException) {
		}
		$this->localProjectService->deleteCurrency('superproj', $currencyId2);
		try {
			$this->localProjectService->deleteCurrency('superproj', -1);
			$this->assertFalse(true);
		} catch (CospendBasicException) {
		}

		// share link
		$res = $this->localProjectService->createPublicShare('superproj', 'test');
		$this->assertTrue(isset($res['userid'], $res['id']));
		$this->assertTrue($res['id'] > 0);
		$shareLinkId = $res['id'];
		$shareLinkToken = $res['userid'];
		$res = $this->localProjectService->createPublicShare('superproj', 'test');
		$this->assertTrue(isset($res['id'], $res['userid']));
		$this->assertTrue($res['id'] > 0);
		$shareLinkId2 = $res['id'];
		$res = $this->localProjectService->deletePublicShare('superproj', $shareLinkId2, 'test');
		$this->assertTrue(isset($res['success']));
		$res = $this->localProjectService->deletePublicShare('superproj', -1, 'test');
		$this->assertFalse(isset($res['success']));
		$this->assertTrue(isset($res['message']));

		$res = $this->localProjectService->editShareAccess('superproj', $shareLinkId, 'test', 'lala', 'passpass');
		$this->assertTrue(isset($res['success']));
		$this->assertFalse(isset($res['message']));
		$res = $this->localProjectService->editShareAccessLevel('superproj', $shareLinkId, 'test', Application::ACCESS_LEVEL_ADMIN);
		$this->assertTrue(isset($res['success']));
		$this->assertFalse(isset($res['message']));
		$res = $this->localProjectService->editShareAccess('superproj', -1, 'test', 'lala', 'passpass');
		$this->assertFalse(isset($res['success']));
		$this->assertTrue(isset($res['message']));
		$res = $this->localProjectService->editShareAccessLevel('superproj', -1, 'test', Application::ACCESS_LEVEL_ADMIN);
		$this->assertFalse(isset($res['success']));
		$this->assertTrue(isset($res['message']));
		$res = $this->localProjectService->getPublicShares('superproj');
		$this->assertEquals(1, count($res));
		$this->assertEquals($shareLinkToken, $res[0]['userid']);
		$this->assertEquals('lala', $res[0]['label']);
		$this->assertFalse(isset($res[0]['password']));
		$this->assertTrue($res[0]['hasPassword']);
		$this->assertEquals(Application::ACCESS_LEVEL_ADMIN, $res[0]['accesslevel']);
		$this->assertEquals($shareLinkId, $res[0]['id']);

		// get project stats

		//		$resp = $this->apiController->getProjectstatistics('superprojdoesnotexist');
		//		$status = $resp->getStatus();
		//		$this->assertEquals(Http::STATUS_UNAUTHORIZED, $status);

		$resp = $this->apiController->getProjectstatistics('superproj');
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);
		$data = $resp->getData();
		$stats = $data['stats'];
		// check member stats
		$id1Found = false;
		$id2Found = false;
		foreach ($stats as $stat) {
			if ($stat['member']['id'] === $idMember1) {
				$this->assertEquals((99 / 2 - 12.3), $stat['balance']);
				$this->assertEquals(99, $stat['paid']);
				$this->assertEquals((99 / 2 + 12.3), $stat['spent']);
				$id1Found = true;
			} elseif ($stat['member']['id'] === $idMember2) {
				$this->assertEquals((12.3 - 99 / 2), $stat['balance']);
				$this->assertEquals(12.3, $stat['paid']);
				$this->assertEquals(99 / 2, $stat['spent']);
				$id2Found = true;
			}
		}
		$this->assertTrue($id1Found);
		$this->assertTrue($id2Found);

		// stats with currency
		$resp = $this->apiController->getProjectstatistics(
			'superproj', null, null, null, null,
			null, null, '1', $currencyId
		);
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);

		// get project settlement plan

		//		$resp = $this->apiController->getProjectsettlement('superprojdoesnotexist');
		//		$status = $resp->getStatus();
		//		$this->assertEquals(Http::STATUS_UNAUTHORIZED, $status);

		$resp = $this->apiController->getProjectsettlement('superproj');
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);
		$respData = $resp->getData();
		$data = $respData['transactions'];
		$id1Found = false;
		foreach ($data as $transaction) {
			if ($transaction['from'] === $idMember2 && $transaction['to'] === $idMember1) {
				$this->assertEquals((99 / 2 - 12.3), $transaction['amount']);
				$id1Found = true;
			}
		}
		$this->assertTrue($id1Found);

		// auto settlement
		//		$resp = $this->apiController->autoSettlement('superprojdoesnotexist');
		//		$status = $resp->getStatus();
		//		$this->assertEquals(Http::STATUS_UNAUTHORIZED, $status);

		$resp = $this->apiController->autoSettlement('superproj');
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);
		$data = $resp->getData();
		$this->assertEquals('', $data);

		// check balances are back to zero
		$resp = $this->apiController->getProjectstatistics('superproj');
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);
		$data = $resp->getData();
		$stats = $data['stats'];
		// check member stats
		$id1Found = false;
		$id2Found = false;
		foreach ($stats as $stat) {
			if ($stat['member']['id'] === $idMember1) {
				$this->assertEquals(0, $stat['balance']);
				$this->assertEquals(99, $stat['paid']);
				$this->assertEquals((99 / 2 + 12.3) + (99 / 2 - 12.3), $stat['spent']);
				$id1Found = true;
			} elseif ($stat['member']['id'] === $idMember2) {
				$this->assertEquals(0, $stat['balance']);
				$this->assertEquals(12.3 + (99 / 2 - 12.3), $stat['paid']);
				$this->assertEquals(99 / 2, $stat['spent']);
				$id2Found = true;
			}
		}
		$this->assertTrue($id1Found);
		$this->assertTrue($id2Found);

		// check number of bills
		$resp = $this->apiController->getBills('superproj');
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);
		$data = $resp->getData();
		$nbBills = count($data['bills']);
		$this->assertTrue($nbBills > 0);

		// get bills with limit
		$resp = $this->apiController->getBills('superproj', null, null, $nbBills - 1);
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);
		$data = $resp->getData();
		$limitedNbBills = count($data['bills']);
		$this->assertTrue($limitedNbBills < $nbBills);
		$this->assertEquals($nbBills - 1, $limitedNbBills);

		// DELETE BILL
		$resp = $this->apiController->deleteBill('superproj', $idBill1);
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);
		$data = $resp->getData();
		$this->assertEquals('', $data);

		// delete bill that does not exist
		$resp = $this->apiController->deleteBill('superproj', -1);
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_NOT_FOUND, $status);

		// DELETE BILL of unexisting project
		//		$resp = $this->apiController->deleteBill('superprojLALA', $idBill1);
		//		$status = $resp->getStatus();
		//		$this->assertEquals(Http::STATUS_UNAUTHORIZED, $status);

		// delete bill when deletion is disabled
		$resp = $this->apiController->editProject(
			'superproj', null, null,
			null, true,
		);
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);
		// try to delete a bill
		$resp = $this->apiController->deleteBill('superproj', $idBill1);
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_FORBIDDEN, $status);
		$data = $resp->getData();
		$this->assertEquals('', $data);
		// reset bill deletion in project
		$resp = $this->apiController->editProject(
			'superproj', null, null,
			null, false,
		);
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);

		// check number of bills again
		$resp = $this->apiController->getBills('superproj');
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);
		$data = $resp->getData();
		$nbBills2 = count($data['bills']);
		$this->assertEquals($nbBills - 1, $nbBills2);

		//		$resp = $this->apiController->getBills('superprojLALA');
		//		$status = $resp->getStatus();
		//		$this->assertEquals(Http::STATUS_UNAUTHORIZED, $status);

		// EDIT PROJECT
		$resp = $this->apiController->editProject(
			'superproj', 'newname',
			Application::FREQUENCY_MONTHLY, '', false,
			Application::SORT_ORDER_MANUAL, Application::SORT_ORDER_MANUAL
		);
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);
		$data = $resp->getData();
		$this->assertEquals('', $data);

		// invalid email
		$resp = $this->apiController->editProject('superproj', 'newname', 'invalid email!');
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_BAD_REQUEST, $status);

		// user can't edit this project (test is not the owner of superprojLALA)
		//		$resp = $this->apiController->editProject('superprojLALA', 'newname');
		//		$status = $resp->getStatus();
		//		$this->assertEquals(Http::STATUS_UNAUTHORIZED, $status);

		// project does not exist
		//		$resp = $this->apiController->editProject('doesnotexit', 'newname');
		//		$status = $resp->getStatus();
		//		$this->assertEquals(Http::STATUS_UNAUTHORIZED, $status);

		try {
			$this->localProjectService->editProject('blabla', 'plop');
			$this->assertFalse(true);
		} catch (CospendBasicException) {
		}

		// invalid name
		$resp = $this->apiController->editProject('superproj', '');
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_BAD_REQUEST, $status);

		// invalid category sort
		$resp = $this->apiController->editProject(
			'superproj', 'newname',
			Application::FREQUENCY_MONTHLY, 'euro', null,
			'zzz', Application::SORT_ORDER_MANUAL
		);
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_BAD_REQUEST, $status);

		// invalid payment mode sort
		$resp = $this->apiController->editProject(
			'superproj', 'newname',
			Application::FREQUENCY_MONTHLY, 'euro', null,
			Application::SORT_ORDER_MANUAL, 'zzz'
		);
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_BAD_REQUEST, $status);

		// invalid auto export frequency
		$resp = $this->apiController->editProject(
			'superproj', 'newname',
			'zzz', 'euro', null,
			Application::SORT_ORDER_MANUAL, Application::SORT_ORDER_MANUAL
		);
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_BAD_REQUEST, $status);

		// repeat bills
		// bill with no enabled owers
		$resp = $this->apiController->editBill(
			'superproj', $idBill2, '2019-02-02', 'kangaroo', $idMember2,
			$idMember1 . ',' . $idMember2, 99, Application::FREQUENCY_YEARLY, null,
			$idPm2, $idCat2, 0, '2021-03-10',
			null, 'newcom', 1
		);
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);
		// disable users
		$resp = $this->apiController->editMember('superproj', $idMember1, null, null, false);
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);
		$data = $resp->getData();
		$this->assertFalse(isset($data['message']));
		$this->assertTrue(isset($data['id']));
		$resp = $this->apiController->editMember('superproj', $idMember2, null, null, false);
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);
		$data = $resp->getData();
		$this->assertFalse(isset($data['message']));
		$this->assertTrue(isset($data['id']));
		// repeat
		$repeated = $this->localProjectService->cronRepeatBills($idBill2);
		$this->assertEquals(0, count($repeated));
		// enable users
		$resp = $this->apiController->editMember('superproj', $idMember1, null, null, true);
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);
		$data = $resp->getData();
		$this->assertFalse(isset($data['message']));
		$this->assertTrue(isset($data['id']));
		$resp = $this->apiController->editMember('superproj', $idMember2, null, null, true);
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);
		$data = $resp->getData();
		$this->assertFalse(isset($data['message']));
		$this->assertTrue(isset($data['id']));

		// yearly
		$resp = $this->apiController->editBill(
			'superproj', $idBill2, '2019-02-02', 'kangaroo', $idMember2,
			$idMember1 . ',' . $idMember2, 99, Application::FREQUENCY_YEARLY, null,
			$idPm2, $idCat2, 0, '2021-03-10',
			null, 'newcom', 1
		);
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);

		$repeated = $this->localProjectService->cronRepeatBills($idBill2);
		// check repeated bill repeat value
		$repeatedBill = $this->billMapper->getBill('superproj', $idBill2);
		$this->assertNotNull($repeatedBill, 'repeated bill should not be null');
		$this->assertEquals(
			Application::FREQUENCY_NO,
			$repeatedBill['repeat'],
			'repeat should be "n" for the repeated bill, it is "' . $repeatedBill['repeat'] . '"'
		);

		$this->assertEquals(2, count($repeated));
		foreach ($repeated as $r) {
			$bill = $this->billMapper->getBill('superproj', $r['new_bill_id']);
			$this->assertNotNull($bill);
			$this->assertEquals('kangaroo', $bill['what']);
			$this->assertEquals($idMember2, $bill['payer_id']);
			$this->assertEquals($idCat2, $bill['categoryid']);
			$this->assertEquals($idPm2, $bill['paymentmodeid']);
			$this->assertEquals('newcom', $bill['comment']);
			$this->assertEquals(99, $bill['amount']);
			$this->localProjectService->deleteBill('superproj', $r['new_bill_id']);
		}

		// yearly freq 2
		$resp = $this->apiController->editBill(
			'superproj', $idBill2, '2019-02-02', 'kangaroo', $idMember2,
			$idMember1 . ',' . $idMember2, 99, Application::FREQUENCY_YEARLY, null,
			$idPm2, $idCat2, 1, '2021-03-10',
			null, 'newcom', 2
		);
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);

		$repeated = $this->localProjectService->cronRepeatBills($idBill2);
		// check repeated bill repeat value
		$repeatedBill = $this->billMapper->getBill('superproj', $idBill2);
		$this->assertNotNull($repeatedBill);
		$this->assertEquals(Application::FREQUENCY_NO, $repeatedBill['repeat']);

		$this->assertEquals(1, count($repeated));
		foreach ($repeated as $r) {
			$bill = $this->billMapper->getBill('superproj', $r['new_bill_id']);
			$this->assertNotNull($bill);
			$this->assertEquals('kangaroo', $bill['what']);
			$this->assertEquals($idMember2, $bill['payer_id']);
			$this->assertEquals($idCat2, $bill['categoryid']);
			$this->assertEquals($idPm2, $bill['paymentmodeid']);
			$this->assertEquals('newcom', $bill['comment']);
			$this->assertEquals(99, $bill['amount']);
			$this->localProjectService->deleteBill('superproj', $r['new_bill_id']);
		}

		// monthly
		$resp = $this->apiController->editBill(
			'superproj', $idBill2, '2019-02-02', 'kangaroo', $idMember2,
			$idMember1 . ',' . $idMember2, 99, Application::FREQUENCY_MONTHLY, null,
			$idPm2, $idCat2, 1, '2019-05-10',
			null, 'newcom', 1
		);
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);

		$repeated = $this->localProjectService->cronRepeatBills($idBill2);
		// check repeated bill repeat value
		$repeatedBill = $this->billMapper->getBill('superproj', $idBill2);
		$this->assertNotNull($repeatedBill);
		$this->assertEquals(Application::FREQUENCY_NO, $repeatedBill['repeat']);

		$this->assertEquals(3, count($repeated));
		foreach ($repeated as $r) {
			$bill = $this->billMapper->getBill('superproj', $r['new_bill_id']);
			$this->assertNotNull($bill);
			$this->assertEquals('kangaroo', $bill['what']);
			$this->assertEquals($idMember2, $bill['payer_id']);
			$this->assertEquals($idCat2, $bill['categoryid']);
			$this->assertEquals($idPm2, $bill['paymentmodeid']);
			$this->assertEquals('newcom', $bill['comment']);
			$this->assertEquals(99, $bill['amount']);
			$this->localProjectService->deleteBill('superproj', $r['new_bill_id']);
		}

		// monthly freq 2
		$resp = $this->apiController->editBill(
			'superproj', $idBill2, '2019-02-02', 'kangaroo', $idMember2,
			$idMember1 . ',' . $idMember2, 99, Application::FREQUENCY_MONTHLY, null,
			$idPm2, $idCat2, 1, '2019-06-10',
			null, 'newcom', 2
		);
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);

		$repeated = $this->localProjectService->cronRepeatBills($idBill2);
		// check repeated bill repeat value
		$repeatedBill = $this->billMapper->getBill('superproj', $idBill2);
		$this->assertNotNull($repeatedBill);
		$this->assertEquals(Application::FREQUENCY_NO, $repeatedBill['repeat']);

		$this->assertEquals(2, count($repeated));
		foreach ($repeated as $r) {
			$bill = $this->billMapper->getBill('superproj', $r['new_bill_id']);
			$this->assertNotNull($bill);
			$this->assertEquals('kangaroo', $bill['what']);
			$this->assertEquals($idMember2, $bill['payer_id']);
			$this->assertEquals($idCat2, $bill['categoryid']);
			$this->assertEquals($idPm2, $bill['paymentmodeid']);
			$this->assertEquals('newcom', $bill['comment']);
			$this->assertEquals(99, $bill['amount']);
			$this->localProjectService->deleteBill('superproj', $r['new_bill_id']);
		}

		// daily
		$resp = $this->apiController->editBill(
			'superproj', $idBill2, '2019-02-02', 'kangaroo', $idMember2,
			$idMember1 . ',' . $idMember2, 99, Application::FREQUENCY_DAILY, null,
			$idPm2, $idCat2, 1, '2019-02-12',
			null, 'newcom', 1
		);
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);

		$repeated = $this->localProjectService->cronRepeatBills($idBill2);
		// check repeated bill repeat value
		$repeatedBill = $this->billMapper->getBill('superproj', $idBill2);
		$this->assertNotNull($repeatedBill);
		$this->assertEquals(Application::FREQUENCY_NO, $repeatedBill['repeat']);

		$this->assertEquals(10, count($repeated));
		foreach ($repeated as $r) {
			$bill = $this->billMapper->getBill('superproj', $r['new_bill_id']);
			$this->assertNotNull($bill);
			$this->assertEquals('kangaroo', $bill['what']);
			$this->assertEquals($idMember2, $bill['payer_id']);
			$this->assertEquals($idCat2, $bill['categoryid']);
			$this->assertEquals($idPm2, $bill['paymentmodeid']);
			$this->assertEquals('newcom', $bill['comment']);
			$this->assertEquals(99, $bill['amount']);
			$this->localProjectService->deleteBill('superproj', $r['new_bill_id']);
		}

		// daily freq 2
		$resp = $this->apiController->editBill(
			'superproj', $idBill2, '2019-02-02', 'kangaroo', $idMember2,
			$idMember1 . ',' . $idMember2, 99, Application::FREQUENCY_DAILY, null,
			$idPm2, $idCat2, 1, '2019-02-12',
			null, 'newcom', 2
		);
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);

		$repeated = $this->localProjectService->cronRepeatBills($idBill2);
		// check repeated bill repeat value
		$repeatedBill = $this->billMapper->getBill('superproj', $idBill2);
		$this->assertNotNull($repeatedBill);
		$this->assertEquals(Application::FREQUENCY_NO, $repeatedBill['repeat']);

		$this->assertEquals(5, count($repeated));
		foreach ($repeated as $r) {
			$bill = $this->billMapper->getBill('superproj', $r['new_bill_id']);
			$this->assertNotNull($bill);
			$this->assertEquals('kangaroo', $bill['what']);
			$this->assertEquals($idMember2, $bill['payer_id']);
			$this->assertEquals($idCat2, $bill['categoryid']);
			$this->assertEquals($idPm2, $bill['paymentmodeid']);
			$this->assertEquals('newcom', $bill['comment']);
			$this->assertEquals(99, $bill['amount']);
			$this->localProjectService->deleteBill('superproj', $r['new_bill_id']);
		}

		// weekly
		$resp = $this->apiController->editBill(
			'superproj', $idBill2, '2019-03-02', 'kangaroo', $idMember2,
			$idMember1 . ',' . $idMember2, 99, Application::FREQUENCY_WEEKLY, null,
			$idPm2, $idCat2, 1, '2019-03-18',
			null, 'newcom', 1
		);
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);

		$repeated = $this->localProjectService->cronRepeatBills($idBill2);
		// check repeated bill repeat value
		$repeatedBill = $this->billMapper->getBill('superproj', $idBill2);
		$this->assertNotNull($repeatedBill);
		$this->assertEquals(Application::FREQUENCY_NO, $repeatedBill['repeat']);

		$this->assertEquals(2, count($repeated));
		foreach ($repeated as $r) {
			$bill = $this->billMapper->getBill('superproj', $r['new_bill_id']);
			$this->assertNotNull($bill);
			$this->assertEquals('kangaroo', $bill['what']);
			$this->assertEquals($idMember2, $bill['payer_id']);
			$this->assertEquals($idCat2, $bill['categoryid']);
			$this->assertEquals($idPm2, $bill['paymentmodeid']);
			$this->assertEquals('newcom', $bill['comment']);
			$this->assertEquals(99, $bill['amount']);
			$this->localProjectService->deleteBill('superproj', $r['new_bill_id']);
		}

		// weekly freq 2
		$resp = $this->apiController->editBill(
			'superproj', $idBill2, '2019-03-02', 'kangaroo', $idMember2,
			$idMember1 . ',' . $idMember2, 99, Application::FREQUENCY_WEEKLY, null,
			$idPm2, $idCat2, 1, '2019-03-18',
			null, 'newcom', 2
		);
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);

		$repeated = $this->localProjectService->cronRepeatBills($idBill2);
		// check repeated bill repeat value
		$repeatedBill = $this->billMapper->getBill('superproj', $idBill2);
		$this->assertNotNull($repeatedBill);
		$this->assertEquals(Application::FREQUENCY_NO, $repeatedBill['repeat']);

		$this->assertEquals(1, count($repeated));
		foreach ($repeated as $r) {
			$bill = $this->billMapper->getBill('superproj', $r['new_bill_id']);
			$this->assertNotNull($bill);
			$this->assertEquals('kangaroo', $bill['what']);
			$this->assertEquals($idMember2, $bill['payer_id']);
			$this->assertEquals($idCat2, $bill['categoryid']);
			$this->assertEquals($idPm2, $bill['paymentmodeid']);
			$this->assertEquals('newcom', $bill['comment']);
			$this->assertEquals(99, $bill['amount']);
			$this->localProjectService->deleteBill('superproj', $r['new_bill_id']);
		}

		// bi weekly
		$resp = $this->apiController->editBill(
			'superproj', $idBill2, '2019-03-02', 'kangaroo', $idMember2,
			$idMember1 . ',' . $idMember2, 99, Application::FREQUENCY_BI_WEEKLY, null,
			$idPm2, $idCat2, 1, '2019-04-03',
			null, 'newcom', 1
		);
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);

		$repeated = $this->localProjectService->cronRepeatBills($idBill2);
		// check repeated bill repeat value
		$repeatedBill = $this->billMapper->getBill('superproj', $idBill2);
		$this->assertNotNull($repeatedBill);
		$this->assertEquals(Application::FREQUENCY_NO, $repeatedBill['repeat']);

		$this->assertEquals(2, count($repeated));
		foreach ($repeated as $r) {
			$bill = $this->billMapper->getBill('superproj', $r['new_bill_id']);
			$this->assertNotNull($bill);
			$this->assertEquals('kangaroo', $bill['what']);
			$this->assertEquals($idMember2, $bill['payer_id']);
			$this->assertEquals($idCat2, $bill['categoryid']);
			$this->assertEquals($idPm2, $bill['paymentmodeid']);
			$this->assertEquals('newcom', $bill['comment']);
			$this->assertEquals(99, $bill['amount']);
			$this->localProjectService->deleteBill('superproj', $r['new_bill_id']);
		}

		// semi monthly
		$resp = $this->apiController->editBill(
			'superproj', $idBill2, '2019-03-02', 'kangaroo', $idMember2,
			$idMember1 . ',' . $idMember2, 99, Application::FREQUENCY_SEMI_MONTHLY, null,
			$idPm2, $idCat2, 1, '2019-04-14',
			null, 'newcom', 1
		);
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);

		$repeated = $this->localProjectService->cronRepeatBills($idBill2);
		// check repeated bill repeat value
		$repeatedBill = $this->billMapper->getBill('superproj', $idBill2);
		$this->assertNotNull($repeatedBill);
		$this->assertEquals(Application::FREQUENCY_NO, $repeatedBill['repeat']);

		$this->assertEquals(2, count($repeated));
		foreach ($repeated as $r) {
			$bill = $this->billMapper->getBill('superproj', $r['new_bill_id']);
			$this->assertNotNull($bill);
			$this->assertEquals('kangaroo', $bill['what']);
			$this->assertEquals($idMember2, $bill['payer_id']);
			$this->assertEquals($idCat2, $bill['categoryid']);
			$this->assertEquals($idPm2, $bill['paymentmodeid']);
			$this->assertEquals('newcom', $bill['comment']);
			$this->assertEquals(99, $bill['amount']);
			$this->localProjectService->deleteBill('superproj', $r['new_bill_id']);
		}

		// DELETE PROJECT
		$resp = $this->apiController->deleteProject('superproj');
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);
		$data = $resp->getData();
		$this->assertEquals('DELETED', $data['message'] ?? '');

		// DELETE PROJECT which does not exist
		//		$resp = $this->apiController->deleteProject('superprojdontexist');
		//		$status = $resp->getStatus();
		//		$this->assertEquals(Http::STATUS_UNAUTHORIZED, $status);

		// CREATE PROJECT to delete
		$resp = $this->apiController->createProject('projtodel', 'ProjToDel', 'weakpasswd');
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);
		$data = $resp->getData();
		$this->assertEquals('projtodel', $data['id']);

		// attempt to delete : wrong user
		//		$resp = $this->apiController2->deleteProject('projtodel');
		//		$status = $resp->getStatus();
		//		$this->assertEquals(Http::STATUS_UNAUTHORIZED, $status);

		// share the project with second user
		$resp = $this->apiController->createUserShare('projtodel', 'test2', Application::ACCESS_LEVEL_MAINTAINER);
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);
		$shareId2 = $resp->getData()['id'];
		// already shared
		$resp = $this->apiController->createUserShare('projtodel', 'test2', Application::ACCESS_LEVEL_MAINTAINER);
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_BAD_REQUEST, $status);
		$data = $resp->getData();
		$this->assertTrue(isset($data['message']));
		$this->assertFalse(isset($data['id']));
		// non-existing user
		$resp = $this->apiController->createUserShare('projtodel', 'test2_doesnotexist', Application::ACCESS_LEVEL_MAINTAINER);
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_BAD_REQUEST, $status);
		$data = $resp->getData();
		$this->assertTrue(isset($data['message']));
		$this->assertFalse(isset($data['id']));

		// share the project with owner
		$resp = $this->apiController->createUserShare('projtodel', 'test');
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_BAD_REQUEST, $status);
		$data = $resp->getData();
		$this->assertTrue(isset($data['message']));
		$this->assertFalse(isset($data['id']));

		$resp = $this->localProjectService->createUserShare('projtodel', 'test', 'test2');
		$this->assertTrue(isset($resp['message']));
		$this->assertFalse(isset($resp['id']));

		// make someone having shared access share to someone else with higher access level
		// in this case, test2 shares to test3 with admin access
		$res = $this->localProjectService->createUserShare('projtodel', 'test3', 'test2', Application::ACCESS_LEVEL_ADMIN);
		$this->assertTrue(isset($res['message']));
		$this->assertFalse(isset($res['id']));
		// but with equal access level, it's fine
		$res = $this->localProjectService->createUserShare('projtodel', 'test3', 'test2', Application::ACCESS_LEVEL_MAINTAINER);
		$this->assertFalse(isset($res['message']));
		$this->assertTrue(isset($res['id']));

		// get projects of second user
		$resp = $this->apiController2->getLocalProjects();
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);
		$data = $resp->getData();
		$this->assertEquals(1, count($data));
		$this->assertEquals('projtodel', $data[0]['id']);

		$resp = $this->apiController2->getProjectInfo('projtodel');
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);

		// delete the user share
		$resp = $this->apiController->deleteUserShare('projtodel', $shareId2);
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);

		//		$resp = $this->apiController2->getProjectInfo('projtodel');
		//		$status = $resp->getStatus();
		//		$this->assertEquals(Http::STATUS_UNAUTHORIZED, $status);

		// get projects of second user to check if access to project was removed
		$resp = $this->apiController2->getLocalProjects();
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);
		$data = $resp->getData();
		$this->assertEquals(0, count($data));

		// add a group share
		$resp = $this->apiController->createGroupShare('projtodel', 'group2test');
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);
		$groupShareId = $resp->getData()['id'];

		$resp = $this->apiController->createGroupShare('projtodel', 'group2test');
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_BAD_REQUEST, $status);

		$resp = $this->apiController->createGroupShare('projtodel', 'group2testLALA');
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_BAD_REQUEST, $status);

		// get projects of second user to see if access to shared project is possible
		$resp = $this->apiController2->getLocalProjects();
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);
		$data = $resp->getData();
		$this->assertEquals(1, count($data));
		$this->assertEquals('projtodel', $data[0]['id']);

		$resp = $this->apiController2->getProjectInfo('projtodel');
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);

		// delete the group share
		$resp = $this->apiController->deleteGroupShare('projtodel', $groupShareId);
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);

		$resp = $this->apiController->deleteGroupShare('projtodel', -7777);
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_BAD_REQUEST, $status);

		// then it should be ok to delete
		$resp = $this->apiController->deleteProject('projtodel');
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);
		$data = $resp->getData();
		$this->assertEquals('DELETED', $data['message'] ?? '');
	}

	public function testCreateBillLeniency(): void {
		$result = $this->localProjectService->createProject('BillLeni', 'billleni', null, 'toto');
		$this->assertEquals('billleni', $result['id']);
		$idMember1 = $this->localProjectService->createMember('billleni', 'bob')['id'];
		$idMember2 = $this->localProjectService->createMember('billleni', 'alice')['id'];

		// empty repeat value is accepted and means "never repeat"
		$idBill = $this->localProjectService->createBill(
			'billleni', '2026-12-06', 'diner', $idMember1, (string)$idMember2, 10.0, ''
		);
		$bill = $this->billMapper->getBill('billleni', $idBill);
		$this->assertEquals(Application::FREQUENCY_NO, $bill['repeat']);

		// millisecond timestamps are normalized to seconds on creation
		$seconds = 1765000000;
		$idBill = $this->localProjectService->createBill(
			'billleni', null, 'diner', $idMember1, (string)$idMember2, 10.0, 'n',
			null, null, null, 0, null, $seconds * 1000
		);
		$bill = $this->billMapper->getBill('billleni', $idBill);
		$this->assertEquals($seconds, $bill['timestamp']);

		// millisecond timestamps are normalized to seconds on edit
		$this->localProjectService->editBill(
			'billleni', $idBill, null, null, null, null, null, null,
			null, null, null, null, null, $seconds * 1000
		);
		$bill = $this->billMapper->getBill('billleni', $idBill);
		$this->assertEquals($seconds, $bill['timestamp']);

		// invalid repeat value error mentions the allowed values
		try {
			$this->localProjectService->createBill(
				'billleni', '2026-12-06', 'diner', $idMember1, (string)$idMember2, 10.0, 'zzz'
			);
			$this->fail('expected CospendBasicException');
		} catch (CospendBasicException $e) {
			$this->assertStringContainsString('Invalid repeat value', $e->getMessage());
			$this->assertStringContainsString(Application::FREQUENCY_NO, $e->getMessage());
		}

		// invalid date error mentions the expected format
		try {
			$this->localProjectService->createBill(
				'billleni', '22.12.2026', 'diner', $idMember1, (string)$idMember2, 10.0, 'n'
			);
			$this->fail('expected CospendBasicException');
		} catch (CospendBasicException $e) {
			$this->assertStringContainsString('YYYY-MM-DD', $e->getMessage());
		}

		// the controller maps bill validation errors to OCSBadRequestException,
		// the reason is then visible in the OCS meta message
		try {
			$this->apiController->createBill(
				'billleni', '22.12.2026', 'diner', $idMember1, (string)$idMember2, 10.0, 'n'
			);
			$this->fail('expected OCSBadRequestException');
		} catch (OCSBadRequestException $e) {
			$this->assertStringContainsString('YYYY-MM-DD', $e->getMessage());
		}
	}

	public function testGetLocalProjectsWithNumericalProjectId(): void {
		$result = $this->localProjectService->createProject('Numeric project', '123456', null, 'test');
		$this->assertEquals('123456', $result['id']);

		// numerical string project IDs become int array keys (PHP behavior),
		// but getLocalProjects must return them as strings
		$projects = $this->localProjectService->getLocalProjects('test');
		$this->assertCount(1, $projects);
		$this->assertSame('123456', $projects[0]['id']);
		$this->assertEquals('Numeric project', $projects[0]['name']);
	}

	public function testSearchBills() {
		$resp = $this->apiController->createProject('superprojS', 'SuperProj');
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);
		$data = $resp->getData();
		$this->assertEquals('superprojS', $data['id']);
		$resp = $this->apiController->createMember('superprojS', 'bobby');
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);
		$data = $resp->getData();
		$idMember1 = $data['id'];
		$resp = $this->apiController->createMember('superprojS', 'robert');
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);
		$data = $resp->getData();
		$idMember2 = $data['id'];

		// search bills
		$resp = $this->apiController->createBill(
			'superprojS', '2019-01-22', 'one', $idMember1,
			$idMember1 . ',' . $idMember2, 22.5, Application::FREQUENCY_NO, null, null, null,
			0, '2049-01-01', null, 'super comment 1'
		);
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);
		// $data = $resp->getData();
		// $idBillSearch1 = $data;
		$resp = $this->apiController->createBill(
			'superprojS', '2019-01-22', 'two', $idMember1,
			$idMember1 . ',' . $idMember2, 22.5, Application::FREQUENCY_NO, null, null, null,
			0, '2049-01-01', null, 'ultra comment 2'
		);
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);
		$data = $resp->getData();
		$idBillSearch2 = $data;
		$resp = $this->apiController->createBill(
			'superprojS', '2019-01-22', 'three', $idMember1,
			$idMember1 . ',' . $idMember2, 22.5, Application::FREQUENCY_NO, null, null, null,
			0, '2049-01-01', null, 'mega comment 3'
		);
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);
		$data = $resp->getData();
		$idBillSearch3 = $data;

		$bills = $this->billMapper->searchBills('superprojS', 'mega');
		$this->assertEquals(1, count($bills));
		$this->assertEquals($idBillSearch3, $bills[0]['id']);
		$bills = $this->billMapper->searchBills('superprojS', 'two');
		$this->assertEquals(1, count($bills));
		$this->assertEquals($idBillSearch2, $bills[0]['id']);

		$resp = $this->apiController->deleteProject('superprojS');
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);
	}

	public function testgetNbBills() {
		$resp = $this->apiController->createProject('superprojS', 'SuperProj');
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);
		$data = $resp->getData();
		$this->assertEquals('superprojS', $data['id']);
		$resp = $this->apiController->createMember('superprojS', 'bobby');
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);
		$data = $resp->getData();
		$idMember1 = $data['id'];
		$resp = $this->apiController->createMember('superprojS', 'robert');
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);
		$data = $resp->getData();
		$idMember2 = $data['id'];
		$resp = $this->apiController->createCategory('superprojS', 'cat1', 'i', '#123465', 2);
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);
		$idCat1 = $resp->getData();
		$resp = $this->apiController->createPaymentMode('superprojS', 'pm1', 'i', '#123465', 2);
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);
		$idPm1 = $resp->getData();

		// search bills
		$resp = $this->apiController->createBill(
			'superprojS', '2019-01-22', 'one', $idMember1,
			$idMember1 . ',' . $idMember2, 22.5, Application::FREQUENCY_NO, null, $idPm1, $idCat1,
			0, '2049-01-01', null, 'super comment 1'
		);
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);
		// $data = $resp->getData();
		// $idBill1 = $data;
		$resp = $this->apiController->createBill(
			'superprojS', '2019-01-22', 'two', $idMember2,
			$idMember1 . ',' . $idMember2, 22.5, Application::FREQUENCY_NO, null, null, $idCat1,
			0, '2049-01-01', null, 'ultra comment 2'
		);
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);
		// $data = $resp->getData();
		// $idBill2 = $data;
		$resp = $this->apiController->createBill(
			'superprojS', '2019-01-22', 'three', $idMember1,
			$idMember1 . ',' . $idMember2, 22.5, Application::FREQUENCY_NO, null, null, null,
			0, '2049-01-01', null, 'mega comment 3'
		);
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);
		// $data = $resp->getData();
		// $idBill3 = $data;

		$nbBills = $this->billMapper->countBills('superprojS', $idMember1);
		$this->assertEquals(2, $nbBills);
		$nbBills = $this->billMapper->countBills('superprojS', $idMember2);
		$this->assertEquals(1, $nbBills);
		$nbBills = $this->billMapper->countBills('superprojS', null, $idCat1);
		$this->assertEquals(2, $nbBills);
		$nbBills = $this->billMapper->countBills('superprojS', null, null, $idPm1);
		$this->assertEquals(1, $nbBills);

		$resp = $this->apiController->deleteProject('superprojS');
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);
	}

	public function createAndPopulateProject($projectId): ?array {
		$resp = $this->apiController->createProject($projectId, 'SuperProj');
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status, $projectId . ' :: ' . json_encode($resp->getData()));
		$data = $resp->getData();
		$this->assertEquals($projectId, $data['id']);
		$resp = $this->apiController->createMember($projectId, 'member1');
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);
		$data = $resp->getData();
		$idMember1 = $data['id'];
		$resp = $this->apiController->createMember($projectId, 'member2');
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);
		$data = $resp->getData();
		$idMember2 = $data['id'];
		$resp = $this->apiController->createMember($projectId, 'member3');
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);
		$data = $resp->getData();
		$idMember3 = $data['id'];
		$resp = $this->apiController->createMember($projectId, 'member4');
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);
		// $data = $resp->getData();
		// $idMember4 = $data['id'];
		$resp = $this->apiController->createCategory($projectId, 'cat1', 'i', '#123465', 2);
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);
		$idCat1 = $resp->getData();
		$resp = $this->apiController->createPaymentMode($projectId, 'pm1', 'i', '#123465', 2);
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);
		$idPm1 = $resp->getData();

		// search bills
		$resp = $this->apiController->createBill(
			$projectId, '2019-01-22', 'one', $idMember1,
			$idMember1 . ',' . $idMember2, 22.5, Application::FREQUENCY_NO, null, $idPm1, $idCat1,
			0, '2049-01-01', null, 'super comment 1'
		);
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);
		// $data = $resp->getData();
		// $idBill1 = $data;
		$resp = $this->apiController->createBill(
			$projectId, '2019-01-22', 'two', $idMember2,
			$idMember1 . ',' . $idMember3, 22.5, Application::FREQUENCY_NO, null, null, $idCat1,
			0, '2049-01-01', null, 'ultra comment 2'
		);
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);
		// $data = $resp->getData();
		// $idBill2 = $data;
		$resp = $this->apiController->createBill(
			$projectId, '2019-01-22', 'three', $idMember1,
			$idMember1 . ',' . $idMember2, 22.5, Application::FREQUENCY_NO, null, null, null,
			0, '2049-01-01', null, 'mega comment 3'
		);
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);
		// $data = $resp->getData();
		// $idBill3 = $data;

		return $this->localProjectService->getProjectInfo($projectId);
	}

	public function testAutoSettlementPassesPaidForMemberIdAsString(): void {
		$service = $this->getMockBuilder(LocalProjectService::class)
			->disableOriginalConstructor()
			->onlyMethods(['getProjectSettlement', 'getMembers', 'createBill'])
			->getMock();
		$l10n = $this->createStub(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		(new \ReflectionProperty(LocalProjectService::class, 'l10n'))->setValue($service, $l10n);

		$service->expects($this->once())
			->method('getProjectSettlement')
			->with('test-project', null, 2000000000)
			->willReturn([
				'transactions' => [
					['from' => 1, 'to' => 2, 'amount' => 12.345],
				],
			]);
		$service->expects($this->once())
			->method('getMembers')
			->with('test-project')
			->willReturn([
				['id' => 1, 'name' => 'Alice'],
				['id' => 2, 'name' => 'Bob'],
			]);
		$service->expects($this->once())
			->method('createBill')
			->with(
				'test-project',
				null,
				'Alice → Bob',
				1,
				'2',
				12.35,
				Application::FREQUENCY_NO,
				'n',
				0,
				Application::CATEGORY_REIMBURSEMENT,
				0,
				null,
				1999999999,
			)
			->willReturn(1);

		$service->autoSettlement('test-project', null, 2, 2000000000);
	}

	public function testGetSettlement() {
		$this->createAndPopulateProject('testGetSettlement');
		$this->localProjectService->getMemberByName('testGetSettlement', 'member1');
		// $idMember1 = $member1['id'];
		$this->localProjectService->getMemberByName('testGetSettlement', 'member2');
		// $idMember2 = $member2['id'];
		$member3 = $this->localProjectService->getMemberByName('testGetSettlement', 'member3');
		$idMember3 = $member3['id'];
		$member4 = $this->localProjectService->getMemberByName('testGetSettlement', 'member4');
		$idMember4 = $member4['id'];

		$resp = $this->apiController->getProjectsettlement('testGetSettlement', $idMember3);
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);
		$respData = $resp->getData();
		$data = $respData['transactions'];
		foreach ($data as $transaction) {
			$this->assertTrue($transaction['from'] === $idMember3 || $transaction['to'] === $idMember3);
		}

		// member who is not involved in any bill
		$resp = $this->apiController->getProjectsettlement('testGetSettlement', $idMember4);
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);
		$respData = $resp->getData();
		$data = $respData['transactions'];
		foreach ($data as $transaction) {
			$this->assertTrue($transaction['from'] === $idMember4 || $transaction['to'] === $idMember4);
		}

		$this->localProjectService->deleteProject('testGetSettlement');
	}

	public function testBalancePastBillsOnly() {
		$projectId = 'tpbo';
		$appConfig = \OCP\Server::get(IAppConfig::class);
		$previous = $appConfig->getValueString(Application::APP_ID, 'balance_past_bills_only', '0', lazy: true);

		$this->localProjectService->createProject('tpbo', $projectId, null, 'test');
		$m1 = $this->localProjectService->createMember($projectId, 'member1')['id'];
		$m2 = $this->localProjectService->createMember($projectId, 'member2')['id'];
		$future = time() + 30 * 24 * 60 * 60;
		// member1 paid 10 for both in the past: member1 +5
		$this->localProjectService->createBill(
			$projectId, null, 'past', $m1, $m1 . ',' . $m2, 10.0, Application::FREQUENCY_NO,
			'n', 0, 0, 0, null, time() - 24 * 60 * 60
		);
		// member2 pays 30 for both in a month: member1 -15
		$this->localProjectService->createBill(
			$projectId, null, 'future', $m2, $m1 . ',' . $m2, 30.0, Application::FREQUENCY_NO,
			'n', 0, 0, 0, null, $future
		);

		$getStatBalance = function () use ($projectId, $m1): float {
			$stats = $this->localProjectService->getStatistics($projectId)['stats'];
			foreach ($stats as $stat) {
				if ($stat['member']['id'] === $m1) {
					return (float)$stat['balance'];
				}
			}
			$this->fail('member1 missing from statistics');
		};

		try {
			// every balance a user sees has to agree on whether future bills count
			$appConfig->setValueString(Application::APP_ID, 'balance_past_bills_only', '1', lazy: true);
			$this->assertEqualsWithDelta(5.0, $this->localProjectService->getProjectInfo($projectId)['balance'][$m1], 0.001);
			$this->assertEqualsWithDelta(5.0, $this->localProjectService->getProjectSettlement($projectId)['balances'][$m1], 0.001);
			$this->assertEqualsWithDelta(5.0, $getStatBalance(), 0.001);
			// an explicit settlement date still wins
			$this->assertEqualsWithDelta(-10.0, $this->localProjectService->getProjectSettlement($projectId, null, $future + 1)['balances'][$m1], 0.001);

			$appConfig->setValueString(Application::APP_ID, 'balance_past_bills_only', '0', lazy: true);
			$this->assertEqualsWithDelta(-10.0, $this->localProjectService->getProjectInfo($projectId)['balance'][$m1], 0.001);
			$this->assertEqualsWithDelta(-10.0, $this->localProjectService->getProjectSettlement($projectId)['balances'][$m1], 0.001);
			$this->assertEqualsWithDelta(-10.0, $getStatBalance(), 0.001);
		} finally {
			$appConfig->setValueString(Application::APP_ID, 'balance_past_bills_only', $previous, lazy: true);
			$this->localProjectService->deleteProject($projectId);
		}
	}

	public function testZeroWeightMember() {
		$projectId = 'tzw';
		$this->localProjectService->createProject('tzw', $projectId, null, 'test');
		$m1 = $this->localProjectService->createMember($projectId, 'member1')['id'];
		$m2 = $this->localProjectService->createMember($projectId, 'member2')['id'];
		$m0 = $this->localProjectService->createMember($projectId, 'zeromember', 0.0)['id'];

		try {
			// the 0-weight member pays 90 for all three members including itself:
			// it is credited the whole bill and owes no share
			$this->localProjectService->createBill(
				$projectId, null, 'gift', $m0, $m0 . ',' . $m1 . ',' . $m2, 90.0, Application::FREQUENCY_NO,
				'n', 0, 0, 0, null, time()
			);
			$balances = $this->localProjectService->getProjectSettlement($projectId)['balances'];
			$this->assertEqualsWithDelta(90.0, $balances[$m0], 0.001);
			$this->assertEqualsWithDelta(-45.0, $balances[$m1], 0.001);
			$this->assertEqualsWithDelta(-45.0, $balances[$m2], 0.001);

			// the 0-weight member is the only ower: the fallback considers it
			// as a normal ower so the bill can still be split
			$this->localProjectService->createBill(
				$projectId, null, 'bank owes', $m1, (string)$m0, 30.0, Application::FREQUENCY_NO,
				'n', 0, 0, 0, null, time()
			);
			$balances = $this->localProjectService->getProjectSettlement($projectId)['balances'];
			$this->assertEqualsWithDelta(60.0, $balances[$m0], 0.001);
			$this->assertEqualsWithDelta(-15.0, $balances[$m1], 0.001);
			$this->assertEqualsWithDelta(-45.0, $balances[$m2], 0.001);
			$this->assertEqualsWithDelta(0.0, array_sum($balances), 0.001);

			// statistics reflect that the 0-weight member consumed no share of the gift bill
			$stats = $this->localProjectService->getStatistics($projectId)['stats'];
			foreach ($stats as $stat) {
				if ($stat['member']['id'] === $m0) {
					$this->assertEqualsWithDelta(90.0, $stat['paid'], 0.001);
					$this->assertEqualsWithDelta(30.0, $stat['spent'], 0.001);
				}
			}
		} finally {
			$this->localProjectService->deleteProject($projectId);
		}
	}

	public function testDuplicateOwerRows() {
		$projectId = 'tdupow';
		$this->localProjectService->createProject('tdupow', $projectId, null, 'test');
		$m1 = $this->localProjectService->createMember($projectId, 'member1')['id'];
		$m2 = $this->localProjectService->createMember($projectId, 'member2')['id'];

		try {
			// payed_for is not deduplicated on read and old data can contain duplicated
			// ower rows; create one such legacy bill directly to keep it handled correctly
			$billId = $this->localProjectService->createBill(
				$projectId, null, 'dup', $m1, $m1 . ',' . $m2, 30.0, Application::FREQUENCY_NO,
				'n', 0, 0, 0, null, time()
			);
			$c = (new Application())->getContainer();
			$billOwerMapper = $c->get(BillOwerMapper::class);
			$billOwer = new BillOwer();
			$billOwer->setBillId($billId);
			$billOwer->setMemberId($m2);
			$billOwerMapper->insert($billOwer);
			$balances = $this->localProjectService->getProjectSettlement($projectId)['balances'];
			$this->assertEqualsWithDelta(20.0, $balances[$m1], 0.001);
			$this->assertEqualsWithDelta(-20.0, $balances[$m2], 0.001);
			$this->assertEqualsWithDelta(0.0, array_sum($balances), 0.001);

			$stats = $this->localProjectService->getStatistics($projectId)['stats'];
			$spent = [];
			foreach ($stats as $stat) {
				$spent[$stat['member']['id']] = $stat['spent'];
			}
			$this->assertEqualsWithDelta(10.0, $spent[$m1], 0.001);
			$this->assertEqualsWithDelta(20.0, $spent[$m2], 0.001);
		} finally {
			$this->localProjectService->deleteProject($projectId);
		}
	}

	public function testRepeatBillWithDuplicateOwerRows() {
		$projectId = 'tdupow';
		$this->localProjectService->createProject('tdupow', $projectId, null, 'test');
		$m1 = $this->localProjectService->createMember($projectId, 'member1')['id'];
		$m2 = $this->localProjectService->createMember($projectId, 'member2')['id'];

		try {
			// legacy data can contain duplicated ower rows; the bill must still repeat
			$billId = $this->localProjectService->createBill(
				$projectId, null, 'dup', $m1, $m1 . ',' . $m2, 30.0, Application::FREQUENCY_DAILY,
				'd', 0, 0, 0, null, strtotime('yesterday')
			);
			$c = (new Application())->getContainer();
			$billOwerMapper = $c->get(BillOwerMapper::class);
			$billOwer = new BillOwer();
			$billOwer->setBillId($billId);
			$billOwer->setMemberId($m2);
			$billOwerMapper->insert($billOwer);

			$repeated = $this->localProjectService->cronRepeatBills($billId);
			$this->assertCount(1, $repeated);
			$bill = $this->billMapper->getBill($projectId, $repeated[0]['new_bill_id']);
			$owerIds = array_map(static fn (array $ower) => $ower['id'], $bill['owers']);
			$this->assertEquals([$m1, $m2], $owerIds);
			$original = $this->billMapper->getBill($projectId, $billId);
			$this->assertEquals(Application::FREQUENCY_NO, $original['repeat']);
		} finally {
			$this->localProjectService->deleteProject($projectId);
		}
	}

	public function testCreateBillRejectsDuplicateOwers() {
		$projectId = 'tdupow';
		$this->localProjectService->createProject('tdupow', $projectId, null, 'test');
		$m1 = $this->localProjectService->createMember($projectId, 'member1')['id'];
		$m2 = $this->localProjectService->createMember($projectId, 'member2')['id'];

		try {
			$this->expectException(CospendBasicException::class);
			$this->localProjectService->createBill(
				$projectId, null, 'dup', $m1, $m1 . ',' . $m2 . ',' . $m2, 30.0, Application::FREQUENCY_NO,
				'n', 0, 0, 0, null, time()
			);
		} finally {
			$this->localProjectService->deleteProject($projectId);
		}
	}

	public function testEditBillRejectsDuplicateOwers() {
		$projectId = 'tdupow';
		$this->localProjectService->createProject('tdupow', $projectId, null, 'test');
		$m1 = $this->localProjectService->createMember($projectId, 'member1')['id'];
		$m2 = $this->localProjectService->createMember($projectId, 'member2')['id'];

		try {
			$billId = $this->localProjectService->createBill(
				$projectId, null, 'normal', $m1, $m1 . ',' . $m2, 30.0, Application::FREQUENCY_NO,
				'n', 0, 0, 0, null, time()
			);

			$this->expectException(CospendBasicException::class);
			$this->localProjectService->editBill(
				$projectId, $billId, null, null, null, $m1 . ',' . $m2 . ',' . $m2, null, 'n'
			);
		} finally {
			$this->localProjectService->deleteProject($projectId);
		}
	}

	public function testBillWithMissingPayerIsIgnoredInBalance() {
		$projectId = 'tdupow';
		$this->localProjectService->createProject('tdupow', $projectId, null, 'test');
		$m1 = $this->localProjectService->createMember($projectId, 'member1')['id'];
		$m2 = $this->localProjectService->createMember($projectId, 'member2')['id'];

		try {
			$this->localProjectService->createBill(
				$projectId, null, 'orphan', $m1, (string)$m2, 30.0, Application::FREQUENCY_NO,
				'n', 0, 0, 0, null, time()
			);
			// remove the payer member row; the bill now references a missing member
			$c = (new Application())->getContainer();
			$memberMapper = $c->get(MemberMapper::class);
			$memberMapper->delete($memberMapper->getMemberById($projectId, $m1));

			$balances = $this->localProjectService->getProjectSettlement($projectId)['balances'];
			$this->assertArrayNotHasKey($m1, $balances);
			$this->assertEqualsWithDelta(-30.0, $balances[$m2], 0.001);

			$stats = $this->localProjectService->getStatistics($projectId)['stats'];
			$this->assertCount(1, $stats);
			$this->assertEquals($m2, $stats[0]['member']['id']);
		} finally {
			$this->localProjectService->deleteProject($projectId);
		}
	}

	public function testRepeatBillWithMissingPayerDoesNotCrashCron() {
		$projectId = 'tdupow';
		$this->localProjectService->createProject('tdupow', $projectId, null, 'test');
		$m1 = $this->localProjectService->createMember($projectId, 'member1')['id'];
		$m2 = $this->localProjectService->createMember($projectId, 'member2')['id'];

		try {
			$billId = $this->localProjectService->createBill(
				$projectId, null, 'dup', $m1, $m1 . ',' . $m2, 30.0, Application::FREQUENCY_DAILY,
				'd', 0, 0, 0, null, strtotime('yesterday')
			);
			// remove the payer member row; the bill references it and cannot be repeated
			$c = (new Application())->getContainer();
			$memberMapper = $c->get(MemberMapper::class);
			$memberMapper->delete($memberMapper->getMemberById($projectId, $m1));

			$repeated = $this->localProjectService->cronRepeatBills($billId);
			$this->assertCount(0, $repeated);
			// the original bill keeps its repeat flag, it can be repeated once fixed
			$original = $this->billMapper->getBill($projectId, $billId);
			$this->assertEquals(Application::FREQUENCY_DAILY, $original['repeat']);
		} finally {
			$this->localProjectService->deleteProject($projectId);
		}
	}

	public function testGetMembersOrder(): void {
		$projectId = 'tmemorder';
		$this->localProjectService->createProject('MemberOrder', $projectId, null, 'test');
		try {
			$this->localProjectService->createMember($projectId, 'bob');
			$this->localProjectService->createMember($projectId, 'Alice');
			$this->localProjectService->createMember($projectId, 'Carl');

			$names = array_column($this->localProjectService->getMembers($projectId, 'lowername'), 'name');
			$this->assertSame(['Alice', 'bob', 'Carl'], $names);

			// the order of 'name' depends on the database collation, only check that it is accepted
			$this->assertCount(3, $this->localProjectService->getMembers($projectId, 'name'));
			$this->assertCount(3, $this->localProjectService->getMembers($projectId));
		} finally {
			$this->localProjectService->deleteProject($projectId);
		}
	}

	public function testGetMembersRejectsUnknownOrder(): void {
		$this->expectException(\InvalidArgumentException::class);
		$this->memberMapper->getMembers('tmemorder', 'name`, (SELECT 1) -- ');
	}

	public function testMemberColorValidation(): void {
		$projectId = 'tmemcolor';
		$this->localProjectService->createProject('MemberColor', $projectId, null, 'test');
		try {
			$member = $this->localProjectService->createMember($projectId, 'short', 1.0, true, '#abc');
			$this->assertSame(['r' => 170, 'g' => 187, 'b' => 204], $member['color']);
			$memberId = $member['id'];

			// right length, but not hexadecimal
			foreach (['#zzz', '#zzzzzz', '#12345g', 'abc '] as $invalidColor) {
				try {
					$this->localProjectService->createMember($projectId, 'invalid', 1.0, true, $invalidColor);
					$this->fail('createMember accepted ' . $invalidColor);
				} catch (CospendBasicException $e) {
					$this->assertEquals(Http::STATUS_BAD_REQUEST, $e->getCode());
				}
				try {
					$this->localProjectService->editMember($projectId, $memberId, null, null, null, null, $invalidColor);
					$this->fail('editMember accepted ' . $invalidColor);
				} catch (CospendBasicException $e) {
					$this->assertEquals(Http::STATUS_BAD_REQUEST, $e->getCode());
				}
			}
			$this->assertNull($this->localProjectService->getMemberByName($projectId, 'invalid'));

			$member = $this->localProjectService->editMember($projectId, $memberId, null, null, null, null, '#a1b2c3');
			$this->assertSame(['r' => 161, 'g' => 178, 'b' => 195], $member['color']);

			// an invalid color stored before validation falls back to the avatar color
			$dbMember = $this->memberMapper->getMemberById($projectId, $memberId);
			$dbMember->setColor('zzzzzz');
			$this->memberMapper->update($dbMember);
			$color = $this->localProjectService->getMemberById($projectId, $memberId)['color'];
			$this->assertSame(['r', 'g', 'b'], array_keys($color));
			$this->assertIsInt($color['r']);
		} finally {
			$this->localProjectService->deleteProject($projectId);
		}
	}

	public function testDeleteMember() {
		$projectId = 'tdm';
		$this->createAndPopulateProject($projectId);
		$member1 = $this->localProjectService->getMemberByName($projectId, 'member1');
		$idMember1 = $member1['id'];
		$this->localProjectService->getMemberByName($projectId, 'member2');
		// $idMember2 = $member2['id'];
		$this->localProjectService->getMemberByName($projectId, 'member3');
		// $idMember3 = $member3['id'];
		$member4 = $this->localProjectService->getMemberByName($projectId, 'member4');
		$idMember4 = $member4['id'];

		$this->localProjectService->deleteMember($projectId, $idMember1);
		$member = $this->localProjectService->getMemberById($projectId, $idMember1);
		$this->assertNotNull($member);
		$this->assertFalse($member['activated']);

		$this->localProjectService->deleteMember($projectId, $idMember4);
		$this->assertNull($this->localProjectService->getMemberById($projectId, $idMember4));

		try {
			$this->localProjectService->deleteMember($projectId, -1);
			$this->assertFalse(true);
		} catch (CospendBasicException) {
		}

		$this->localProjectService->deleteProject($projectId);
	}

	public function testDeleteMemberWithTrashedBills() {
		$projectId = 'tdmt';
		$this->createAndPopulateProject($projectId);
		$member4 = $this->localProjectService->getMemberByName($projectId, 'member4');
		$idMember4 = $member4['id'];
		$member5 = $this->localProjectService->createMember($projectId, 'member5');
		$idMember5 = $member5['id'];

		// give each member a bill of their own and move them to the trash bin
		$idBill4 = $this->localProjectService->createBill(
			$projectId, '2019-01-22', 'four', $idMember4, (string)$idMember4, 42.0, Application::FREQUENCY_NO
		);
		$this->localProjectService->deleteBill($projectId, $idBill4);
		$idBill5 = $this->localProjectService->createBill(
			$projectId, '2019-01-22', 'five', $idMember5, (string)$idMember5, 21.0, Application::FREQUENCY_NO
		);
		$this->localProjectService->deleteBill($projectId, $idBill5);

		$trashBills = $this->localProjectService->getBills($projectId, deleted: 1)['bills'];
		$this->assertCount(2, $trashBills);

		// deleting a member who is only involved in trashed bills must not
		// hard-delete them, the trashed bills would lose their payer and owers
		$this->localProjectService->deleteMember($projectId, $idMember4);
		$member = $this->localProjectService->getMemberById($projectId, $idMember4);
		$this->assertNotNull($member);
		$this->assertFalse($member['activated']);

		// same when disabling a member involved in trashed bills
		$this->localProjectService->editMember($projectId, $idMember5, null, null, null, false);
		$member = $this->localProjectService->getMemberById($projectId, $idMember5);
		$this->assertNotNull($member);
		$this->assertFalse($member['activated']);

		// the trashed bills still reference their members
		$bill = $this->localProjectService->getBill($projectId, $idBill4);
		$this->assertSame($idMember4, $bill['payer_id']);
		$this->assertCount(1, $bill['owers']);
		$this->assertSame($idMember4, $bill['owers'][0]['id']);

		$this->localProjectService->deleteProject($projectId);
	}

	public function testShareLink() {
		$projectId = 'tsl';
		$this->createAndPopulateProject($projectId);

		$result = $this->localProjectService->createPublicShare($projectId, 'test');
		$this->assertTrue(isset($result['userid']));
		$this->assertTrue(isset($result['id']));
		$token = $result['userid'];

		$projInfo = $this->localProjectService->getLinkShareInfoFromShareToken($token);
		$this->assertEquals($projectId, $projInfo['projectid']);

		$this->localProjectService->deleteProject($projectId);
	}

	public function testLinkSharePasswordIsStoredHashed(): void {
		$projectId = 'tsl';
		$this->createAndPopulateProject($projectId);
		$c = (new Application())->getContainer();
		$shareMapper = $c->get(ShareMapper::class);
		$hasher = $c->get(IHasher::class);

		$created = $this->localProjectService->createPublicShare($projectId, 'test', null, 'first password');
		$share = $shareMapper->getLinkShareByToken($created['userid']);
		$this->assertNotSame('first password', $share->getPassword());
		$this->assertTrue($hasher->verify('first password', $share->getPassword()));

		$this->localProjectService->editShareAccess($projectId, $created['id'], 'test', null, 'second password');
		$share = $shareMapper->getLinkShareByToken($created['userid']);
		$this->assertNotSame('second password', $share->getPassword());
		$this->assertTrue($hasher->verify('second password', $share->getPassword()));
		$this->assertFalse($hasher->verify('first password', $share->getPassword()));

		// editing only the label keeps the password
		$this->localProjectService->editShareAccess($projectId, $created['id'], 'test', 'a label', null);
		$share = $shareMapper->getLinkShareByToken($created['userid']);
		$this->assertTrue($hasher->verify('second password', $share->getPassword()));

		// an empty password removes the protection
		$this->localProjectService->editShareAccess($projectId, $created['id'], 'test', null, '');
		$share = $shareMapper->getLinkShareByToken($created['userid']);
		$this->assertNull($share->getPassword());

		$withoutPassword = $this->localProjectService->createPublicShare($projectId, 'test');
		$this->assertNull($shareMapper->getLinkShareByToken($withoutPassword['userid'])->getPassword());

		$this->localProjectService->deleteProject($projectId);
	}

	public function testShareInfoSanitization() {
		$projectId = 'shareinfo';
		$resp = $this->apiController->createProject($projectId, 'SuperProj');
		$this->assertEquals(Http::STATUS_OK, $resp->getStatus(), json_encode($resp->getData()));

		$adminShare = $this->localProjectService->createPublicShare(
			$projectId, 'test', 'adminlink', 'SuperSecretAdminPW', Application::ACCESS_LEVEL_ADMIN
		);
		$this->assertTrue(isset($adminShare['userid'], $adminShare['id']));
		// the creation response carries the token but never the password
		$this->assertFalse(isset($adminShare['password']));
		$this->assertTrue($adminShare['hasPassword']);
		$viewerShare = $this->localProjectService->createPublicShare(
			$projectId, 'test', 'viewerlink', null, Application::ACCESS_LEVEL_VIEWER
		);
		$this->assertTrue(isset($viewerShare['userid'], $viewerShare['id']));
		$this->assertFalse(isset($viewerShare['password']));
		$this->assertFalse($viewerShare['hasPassword']);

		// federated shares also carry a token in their userid
		$shareMapper = (new Application())->getContainer()->get(ShareMapper::class);
		$federatedShare = new Share();
		$federatedShare->setProjectId($projectId);
		$federatedShare->setUserId('federatedtoken');
		$federatedShare->setType(Share::TYPE_FEDERATION);
		$federatedShare->setAccessLevel(Application::ACCESS_LEVEL_MAINTAINER);
		$shareMapper->insert($federatedShare);

		// a viewer-level caller gets no password and no token of the admin share
		$shares = $this->localProjectService->getPublicShares($projectId, Application::ACCESS_LEVEL_VIEWER);
		$this->assertEquals(2, count($shares));
		$adminJson = $this->findShareByLabel($shares, 'adminlink');
		$viewerJson = $this->findShareByLabel($shares, 'viewerlink');
		$this->assertNotNull($adminJson);
		$this->assertNotNull($viewerJson);
		$this->assertFalse(isset($adminJson['password']));
		$this->assertTrue($adminJson['hasPassword']);
		$this->assertFalse(isset($adminJson['userid']));
		$this->assertFalse(isset($viewerJson['password']));
		$this->assertFalse($viewerJson['hasPassword']);
		$this->assertEquals($viewerShare['userid'], $viewerJson['userid']);

		// an admin-level caller gets every token but still no password
		$shares = $this->localProjectService->getPublicShares($projectId, Application::ACCESS_LEVEL_ADMIN);
		$this->assertEquals(2, count($shares));
		foreach ($shares as $share) {
			$this->assertFalse(isset($share['password']));
			$this->assertTrue(isset($share['userid']));
		}
		$this->assertTrue($this->findShareByLabel($shares, 'adminlink')['hasPassword']);
		$this->assertFalse($this->findShareByLabel($shares, 'viewerlink')['hasPassword']);

		// without an explicit access level, passwords are still never returned
		$shares = $this->localProjectService->getPublicShares($projectId);
		$this->assertEquals(2, count($shares));
		foreach ($shares as $share) {
			$this->assertFalse(isset($share['password']));
			$this->assertTrue(isset($share['userid']));
		}
		$this->assertTrue($this->findShareByLabel($shares, 'adminlink')['hasPassword']);
		$this->assertFalse($this->findShareByLabel($shares, 'viewerlink')['hasPassword']);

		// sanitized project info for a viewer-level caller
		$projInfo = $this->localProjectService->getProjectInfoForAccessLevel($projectId, Application::ACCESS_LEVEL_VIEWER);
		$this->assertEquals(Application::ACCESS_LEVEL_VIEWER, $projInfo['myaccesslevel']);
		$adminJson = $this->findShareByLabel($projInfo['shares'], 'adminlink');
		$this->assertNotNull($adminJson);
		$this->assertFalse(isset($adminJson['password']));
		$this->assertTrue($adminJson['hasPassword']);
		$this->assertFalse(isset($adminJson['userid']));
		$federatedJson = $this->findShareByType($projInfo['shares'], Share::TYPE_FEDERATION);
		$this->assertNotNull($federatedJson);
		$this->assertFalse(isset($federatedJson['userid']));

		// the project owner gets all tokens but no password
		$projInfo = $this->localProjectService->getProjectInfoWithAccessLevel($projectId, 'test');
		$this->assertEquals(Application::ACCESS_LEVEL_ADMIN, $projInfo['myaccesslevel']);
		$adminJson = $this->findShareByLabel($projInfo['shares'], 'adminlink');
		$this->assertNotNull($adminJson);
		$this->assertFalse(isset($adminJson['password']));
		$this->assertTrue($adminJson['hasPassword']);
		$this->assertEquals($adminShare['userid'], $adminJson['userid']);
		$federatedJson = $this->findShareByType($projInfo['shares'], Share::TYPE_FEDERATION);
		$this->assertNotNull($federatedJson);
		$this->assertEquals('federatedtoken', $federatedJson['userid']);

		// the project list endpoint returns sanitized shares as well
		$projects = $this->localProjectService->getLocalProjects('test');
		$shareInfoProject = null;
		foreach ($projects as $project) {
			if ($project['id'] === $projectId) {
				$shareInfoProject = $project;
				break;
			}
		}
		$this->assertNotNull($shareInfoProject);
		$this->assertEquals(Application::ACCESS_LEVEL_ADMIN, $shareInfoProject['myaccesslevel']);
		$adminJson = $this->findShareByLabel($shareInfoProject['shares'], 'adminlink');
		$this->assertNotNull($adminJson);
		$this->assertFalse(isset($adminJson['password']));
		$this->assertTrue($adminJson['hasPassword']);

		$this->localProjectService->deleteProject($projectId);
	}

	private function findShareByLabel(array $shares, string $label): ?array {
		foreach ($shares as $share) {
			if ($share['type'] === Share::TYPE_PUBLIC_LINK && $share['label'] === $label) {
				return $share;
			}
		}
		return null;
	}

	public function testLegacyDeleteBillForbiddenReturns403() {
		$app = new Application();
		$c = $app->getContainer();
		$oldApiController = new OldApiController(
			Application::APP_ID,
			$this->createMock(IRequest::class),
			$c->get(IL10N::class),
			$c->get(BillMapper::class),
			$c->get(ProjectMapper::class),
			$c->get(LocalProjectService::class),
			$c->get(ActivityManager::class),
			'test'
		);

		$projectId = 'delforb';
		$resp = $this->apiController->createProject($projectId, 'DelForb');
		$this->assertEquals(Http::STATUS_OK, $resp->getStatus(), json_encode($resp->getData()));
		$member = $this->localProjectService->createMember($projectId, 'bobby');
		$billId = $this->localProjectService->createBill(
			$projectId, '2019-01-22', 'boomerang', $member['id'], (string)$member['id'], 22.5, Application::FREQUENCY_NO
		);
		$this->assertGreaterThan(0, $billId);
		$share = $this->localProjectService->createPublicShare($projectId, 'test');
		$token = $share['userid'];

		// disable bill deletion in the project
		$resp = $this->apiController->editProject($projectId, null, null, null, true);
		$this->assertEquals(Http::STATUS_OK, $resp->getStatus());

		// deleting a bill while deletion is disabled must be reported
		// with 403, not 404, on every legacy delete endpoint
		$resp = $oldApiController->apiDeleteBill($token, $billId);
		$this->assertEquals(Http::STATUS_FORBIDDEN, $resp->getStatus());
		$this->assertEquals(['error' => 'project deletion is disabled'], $resp->getData());

		$resp = $oldApiController->apiDeleteBills($token, [$billId]);
		$this->assertEquals(Http::STATUS_FORBIDDEN, $resp->getStatus());

		$resp = $oldApiController->apiPrivDeleteBill($projectId, $billId);
		$this->assertEquals(Http::STATUS_FORBIDDEN, $resp->getStatus());

		// same rule for the authenticated bulk endpoint
		$billId2 = $this->localProjectService->createBill(
			$projectId, '2019-01-23', 'second bill', $member['id'], (string)$member['id'], 12.3, Application::FREQUENCY_NO
		);
		$this->assertGreaterThan(0, $billId2);
		$resp = $this->apiController->deleteBills($projectId, [$billId2]);
		$this->assertEquals(Http::STATUS_FORBIDDEN, $resp->getStatus());

		// once deletion is allowed again, the same requests go through
		$resp = $this->apiController->editProject($projectId, null, null, null, false);
		$this->assertEquals(Http::STATUS_OK, $resp->getStatus());

		$resp = $oldApiController->apiDeleteBill($token, $billId);
		$this->assertEquals(Http::STATUS_OK, $resp->getStatus());

		$resp = $oldApiController->apiDeleteBills($token, [$billId]);
		$this->assertEquals(Http::STATUS_OK, $resp->getStatus());

		// the bill was moved to the trash then deleted for good by the
		// previous calls: deleting it again is reported as missing
		$resp = $oldApiController->apiPrivDeleteBill($projectId, $billId);
		$this->assertEquals(Http::STATUS_NOT_FOUND, $resp->getStatus());
		$this->assertEquals(['error' => 'not found'], $resp->getData());
	}

	public function testLegacyBillListLimitIsCapped(): void {
		$app = new Application();
		$c = $app->getContainer();
		$oldApiController = new OldApiController(
			Application::APP_ID,
			$this->createMock(IRequest::class),
			$c->get(IL10N::class),
			$this->billMapper,
			$c->get(ProjectMapper::class),
			$this->localProjectService,
			$c->get(ActivityManager::class),
			'test'
		);

		$projectId = 'limitcap';
		$resp = $this->apiController->createProject($projectId, 'LimitCap');
		$this->assertEquals(Http::STATUS_OK, $resp->getStatus(), json_encode($resp->getData()));
		$member = $this->localProjectService->createMember($projectId, 'bobby');
		$share = $this->localProjectService->createPublicShare($projectId, 'test');
		$token = $share['userid'];
		$billOwerMapper = $c->get(BillOwerMapper::class);

		for ($i = 0; $i < 520; $i++) {
			$bill = new Bill();
			$bill->setProjectId($projectId);
			$bill->setWhat('bill ' . $i);
			$bill->setPayerId($member['id']);
			$bill->setAmount(1.0);
			$bill->setTimestamp(1705276800 + $i);
			$bill->setPaymentMode('n');
			$bill->setRepeat('n');
			$bill->setRepeatAllActive(0);
			$bill->setRepeatFrequency(1);
			$bill->setDeleted(0);
			$bill->setLastChanged(1705276800 + $i);
			$bill = $this->billMapper->insert($bill);
			$ower = new BillOwer();
			$ower->setBillId($bill->getId());
			$ower->setMemberId($member['id']);
			$billOwerMapper->insert($ower);
		}

		// a caller-controlled limit is capped to the same value as the new API
		$resp = $oldApiController->apiGetBills($token, null, 0, 999999);
		$this->assertEquals(Http::STATUS_OK, $resp->getStatus());
		$this->assertCount(500, $resp->getData());

		// apiv3 too
		$resp = $oldApiController->apiv3GetBills($token, null, 0, 999999);
		$this->assertEquals(Http::STATUS_OK, $resp->getStatus());
		$this->assertCount(500, $resp->getData()['bills']);

		// without a limit, the legacy endpoints still return the whole list
		$resp = $oldApiController->apiGetBills($token);
		$this->assertCount(520, $resp->getData());
	}

	public function testGetPublicFileShareReusesAndCreatesReadLinks() {
		$c = (new Application())->getContainer();
		$userManager = $c->get(\OCP\IUserManager::class);
		// use a user of our own: the shared test users may have had their
		// storage wiped and remounted mid-run by other test classes
		if ($userManager->userExists('pubsharetest')) {
			$userManager->get('pubsharetest')->delete();
		}
		$userManager->createUser('pubsharetest', 'T0T0T0');
		$c2 = (new Application())->getContainer();
		$root = $c2->get(IRootFolder::class);
		$apiController = new ApiController(
			Application::APP_ID,
			$this->createMock(IRequest::class),
			$c2->get(\OCP\Share\IManager::class),
			$c2->get(IL10N::class),
			$this->billMapper,
			$c2->get(\OCA\Cospend\Db\ProjectMapper::class),
			$this->localProjectService,
			$c2->get(CospendService::class),
			$c2->get(ActivityManager::class),
			$root,
			'pubsharetest',
		);
		$shareManager = $c->get(\OCP\Share\IManager::class);
		$userFolder = $root->getUserFolder('pubsharetest');
		$file = $userFolder->newFile('cospend-pubfileshare-test.txt');
		$file->putContent('hello');
		$token = null;
		$newToken = null;
		try {
			// first call creates a read-only passwordless link share
			$resp = $apiController->getPublicFileShare('cospend-pubfileshare-test.txt');
			$this->assertEquals(Http::STATUS_OK, $resp->getStatus());
			$token = $resp->getData()['token'];
			$this->assertNotEmpty($token);
			$share = $shareManager->getShareByToken($token);
			$this->assertEquals(\OCP\Share\IShare::TYPE_LINK, $share->getShareType());
			$this->assertEquals(\OCP\Constants::PERMISSION_READ, $share->getPermissions());
			$this->assertNull($share->getPassword());

			// the same share is reused as long as it stays read-only and
			// passwordless
			$resp = $apiController->getPublicFileShare('cospend-pubfileshare-test.txt');
			$this->assertEquals($token, $resp->getData()['token']);

			// a password-protected link share is not reused: a fresh
			// passwordless one is created instead of returning null
			$share->setPassword('secret');
			$shareManager->updateShare($share);
			$resp = $apiController->getPublicFileShare('cospend-pubfileshare-test.txt');
			$this->assertEquals(Http::STATUS_OK, $resp->getStatus());
			$newToken = $resp->getData()['token'];
			$this->assertNotEmpty($newToken);
			$this->assertNotEquals($token, $newToken);
		} finally {
			foreach ([$token, $newToken] as $t) {
				if ($t !== null) {
					try {
						$shareManager->deleteShare($shareManager->getShareByToken($t));
					} catch (\Throwable $e) {
					}
				}
			}
			$file->delete();
			if ($userManager->userExists('pubsharetest')) {
				$userManager->get('pubsharetest')->delete();
			}
		}
	}

	public function testMemberUserBindingIsValidated() {
		$projectId = 'memberuser';
		$resp = $this->apiController->createProject($projectId, 'MemberUser');
		$this->assertEquals(Http::STATUS_OK, $resp->getStatus(), json_encode($resp->getData()));

		// linking an existing user works
		$member = $this->localProjectService->createMember($projectId, 'alice', 1.0, true, null, 'test');
		$this->assertEquals('test', $member['userid']);

		// an empty value unlinks, an unknown user is refused
		$this->localProjectService->editMember($projectId, $member['id'], null, '', null, null, null);
		$member = $this->localProjectService->editMember($projectId, $member['id'], null, 'test', null, null, null);
		$this->assertEquals('test', $member['userid']);
		try {
			$this->localProjectService->editMember($projectId, $member['id'], null, 'no-such-user', null, null, null);
			$this->assertTrue(false, 'editMember should refuse unknown user ids');
		} catch (CospendBasicException $e) {
			$this->assertEquals(Http::STATUS_BAD_REQUEST, $e->getCode());
		}
		try {
			$this->localProjectService->createMember($projectId, 'ghost', 1.0, true, null, 'no-such-user');
			$this->assertTrue(false, 'createMember should refuse unknown user ids');
		} catch (CospendBasicException $e) {
			$this->assertEquals(Http::STATUS_BAD_REQUEST, $e->getCode());
		}
		// and the stored binding was not touched by the failed calls
		$member = $this->localProjectService->getMemberById($projectId, $member['id']);
		$this->assertEquals('test', $member['userid']);
	}

	public function testNonFiniteNumbersAreRejected() {
		$projectId = 'finitenum';
		$resp = $this->apiController->createProject($projectId, 'FiniteNum');
		$this->assertEquals(Http::STATUS_OK, $resp->getStatus(), json_encode($resp->getData()));
		$member = $this->localProjectService->createMember($projectId, 'bobby', 1.0);

		// infinite weights are refused on create and edit
		try {
			$this->localProjectService->createMember($projectId, 'infinite', 1e400);
			$this->assertTrue(false, 'createMember should refuse infinite weights');
		} catch (CospendBasicException $e) {
			$this->assertEquals(Http::STATUS_BAD_REQUEST, $e->getCode());
		}
		try {
			$this->localProjectService->editMember($projectId, $member['id'], null, null, 1e400, null, null);
			$this->assertTrue(false, 'editMember should refuse infinite weights');
		} catch (CospendBasicException $e) {
			$this->assertEquals(Http::STATUS_BAD_REQUEST, $e->getCode());
		}

		// infinite amounts are refused on create and edit
		foreach ([1e400, -1e400] as $infiniteAmount) {
			try {
				$this->localProjectService->createBill(
					$projectId, '2019-01-22', 'infinite', $member['id'], (string)$member['id'], $infiniteAmount, Application::FREQUENCY_NO
				);
				$this->assertTrue(false, 'createBill should refuse infinite amounts');
			} catch (CospendBasicException $e) {
				$this->assertEquals(Http::STATUS_BAD_REQUEST, $e->getCode());
			}
		}
		$billId = $this->localProjectService->createBill(
			$projectId, '2019-01-22', 'normal', $member['id'], (string)$member['id'], 12.5, Application::FREQUENCY_NO
		);
		try {
			$this->localProjectService->editBill($projectId, $billId, null, null, null, null, 1e400, null);
			$this->assertTrue(false, 'editBill should refuse infinite amounts');
		} catch (CospendBasicException $e) {
			$this->assertEquals(Http::STATUS_BAD_REQUEST, $e->getCode());
		}
		$bill = $this->billMapper->getBill($projectId, $billId);
		$this->assertEquals(12.5, $bill['amount']);
	}

	public function testDeletionDisabledAlsoCoversTrashOperations() {
		$app = new Application();
		$c = $app->getContainer();
		$oldApiController = new OldApiController(
			Application::APP_ID,
			$this->createMock(IRequest::class),
			$c->get(IL10N::class),
			$c->get(BillMapper::class),
			$c->get(ProjectMapper::class),
			$c->get(LocalProjectService::class),
			$c->get(ActivityManager::class),
			'test'
		);

		$projectId = 'trashforb';
		$resp = $this->apiController->createProject($projectId, 'TrashForb');
		$this->assertEquals(Http::STATUS_OK, $resp->getStatus(), json_encode($resp->getData()));
		$member = $this->localProjectService->createMember($projectId, 'bobby');
		$billId = $this->localProjectService->createBill(
			$projectId, '2019-01-22', 'boomerang', $member['id'], (string)$member['id'], 22.5, Application::FREQUENCY_NO
		);
		$this->assertGreaterThan(0, $billId);
		$share = $this->localProjectService->createPublicShare($projectId, 'test');
		$token = $share['userid'];

		// disable bill deletion in the project
		$resp = $this->apiController->editProject($projectId, null, null, null, true);
		$this->assertEquals(Http::STATUS_OK, $resp->getStatus());

		// moving a bill to the trash is a deletion and must be denied
		try {
			$this->localProjectService->editBill($projectId, $billId, null, null, null, null, null, null, null, null, null, null, null, null, null, null, 1);
			$this->assertTrue(false, 'editBill should refuse the trash move while deletion is disabled');
		} catch (CospendBasicException $e) {
			$this->assertEquals(Http::STATUS_FORBIDDEN, $e->getCode());
			$this->assertEquals(['error' => 'project deletion is disabled'], $e->data);
		}

		// prepare a trashed bill to work with
		$resp = $this->apiController->editProject($projectId, null, null, null, false);
		$this->assertEquals(Http::STATUS_OK, $resp->getStatus());
		$this->localProjectService->editBill($projectId, $billId, null, null, null, null, null, null, null, null, null, null, null, null, null, null, 1);
		$this->assertGreaterThan(0, count($this->billMapper->getBillsClassic($projectId, null, null, null, null, null, null, null, null, null, false, null, 1)));

		// with the protection disabled again, restoring from the trash stays
		// allowed (it does not destroy anything)
		$resp = $this->apiController->editBill($projectId, $billId, null, null, null, null, null, null, null, null, null, null, null, null, null, null, 0);
		$this->assertEquals(Http::STATUS_OK, $resp->getStatus());

		// prepare the trashed bill again, then re-enable the protection
		$resp = $this->apiController->editProject($projectId, null, null, null, false);
		$this->assertEquals(Http::STATUS_OK, $resp->getStatus());
		$this->localProjectService->editBill($projectId, $billId, null, null, null, null, null, null, null, null, null, null, null, null, null, null, 1);
		$resp = $this->apiController->editProject($projectId, null, null, null, true);
		$this->assertEquals(Http::STATUS_OK, $resp->getStatus());

		// permanently purging the trash bin must also honor the protection,
		// on the authenticated and the legacy public endpoints
		$resp = $this->apiController->clearTrashBin($projectId);
		$this->assertEquals(Http::STATUS_FORBIDDEN, $resp->getStatus());
		$resp = $oldApiController->apiClearTrashBin($token);
		$this->assertEquals(Http::STATUS_FORBIDDEN, $resp->getStatus());
		$resp = $oldApiController->apiPrivClearTrashBin($projectId);
		$this->assertEquals(Http::STATUS_FORBIDDEN, $resp->getStatus());
		$this->assertGreaterThan(0, count($this->billMapper->getBillsClassic($projectId, null, null, null, null, null, null, null, null, null, false, null, 1)));

		// once deletion is allowed again, the trash bin is purged for good
		$resp = $this->apiController->editProject($projectId, null, null, null, false);
		$this->assertEquals(Http::STATUS_OK, $resp->getStatus());
		$resp = $this->apiController->clearTrashBin($projectId);
		$this->assertEquals(Http::STATUS_OK, $resp->getStatus());
		$this->assertEquals(0, count($this->billMapper->getBillsClassic($projectId, null, null, null, null, null, null, null, null, null, false, null, 1)));
	}

	public function testCategoryAndPaymentModeColorsAreValidated() {
		$projectId = 'catcolor';
		$resp = $this->apiController->createProject($projectId, 'CatColor');
		$this->assertEquals(Http::STATUS_OK, $resp->getStatus(), json_encode($resp->getData()));

		// valid hex colors are accepted, with or without the leading '#'
		$catId = $this->localProjectService->createCategory($projectId, 'cat1', null, '#ff0000');
		$this->assertGreaterThan(0, $catId);
		$pmId = $this->localProjectService->createPaymentMode($projectId, 'pm1', null, '00ff00');
		$this->assertGreaterThan(0, $pmId);
		$editedCat = $this->localProjectService->editCategory($projectId, $catId, 'cat1', null, '#aabbcc');
		$this->assertEquals('#aabbcc', $editedCat['color']);

		// anything else is refused instead of being injected as CSS
		foreach (['fff;position:fixed;top:0', 'red;url(//evil', 'not-a-color', 'javascript:alert(1)'] as $badColor) {
			try {
				$this->localProjectService->createCategory($projectId, 'bad', null, $badColor);
				$this->assertTrue(false, 'createCategory should reject color ' . $badColor);
			} catch (CospendBasicException $e) {
				$this->assertEquals(Http::STATUS_BAD_REQUEST, $e->getCode());
			}
			try {
				$this->localProjectService->createPaymentMode($projectId, 'bad', null, $badColor);
				$this->assertTrue(false, 'createPaymentMode should reject color ' . $badColor);
			} catch (CospendBasicException $e) {
				$this->assertEquals(Http::STATUS_BAD_REQUEST, $e->getCode());
			}
			try {
				$this->localProjectService->editCategory($projectId, $catId, 'cat1', null, $badColor);
				$this->assertTrue(false, 'editCategory should reject color ' . $badColor);
			} catch (CospendBasicException $e) {
				$this->assertEquals(Http::STATUS_BAD_REQUEST, $e->getCode());
			}
			try {
				$this->localProjectService->editPaymentMode($projectId, $pmId, 'pm1', null, $badColor);
				$this->assertTrue(false, 'editPaymentMode should reject color ' . $badColor);
			} catch (CospendBasicException $e) {
				$this->assertEquals(Http::STATUS_BAD_REQUEST, $e->getCode());
			}
		}

		// stored colors are untouched by the failed edits
		$this->assertEquals('#aabbcc', $this->localProjectService->getCategory($projectId, $catId)['color']);
	}

	public function testCircleShareIsRestrictedToMemberCircles() {
		$app = new Application();
		if (!$app->getContainer()->get(\OCP\App\IAppManager::class)->isEnabledForUser('circles')) {
			$this->markTestSkipped('circles app is not enabled');
		}
		$projectId = 'circleshare';
		$resp = $this->apiController->createProject($projectId, 'CircleShare');
		$this->assertEquals(Http::STATUS_OK, $resp->getStatus(), json_encode($resp->getData()));

		$circlesManager = \OC::$server->get(\OCA\Circles\CirclesManager::class);
		$session = \OC::$server->get(\OCP\IUserSession::class);
		$userManager = \OC::$server->get(\OCP\IUserManager::class);

		// a circle owned by test
		$session->setUser($userManager->get('test'));
		$previousUser = $session->getUser();
		$circle = null;
		$circleId = null;
		try {
			$circle = $circlesManager->createCircle('cospend test circle');
			$circleId = $circle->getSingleId();

			// the owner can share the project with their own circle
			$result = $this->localProjectService->createCircleShare($projectId, $circleId, 'test');
			$this->assertArrayNotHasKey('message', $result, json_encode($result));
			$this->assertEquals('cospend test circle', $result['name']);
		} finally {
			$session->setUser($previousUser);
			if ($circleId !== null) {
				try {
					$circlesManager->destroyCircle($circleId);
				} catch (\Throwable $t) {
				}
			}
		}

		// a non-member is refused, without revealing that the circle exists
		$session->setUser($userManager->get('test2'));
		$result = $this->localProjectService->createCircleShare($projectId, $circleId, 'test2');
		$this->assertEquals(['message' => 'No such circle'], $result);

		// and unknown circles are refused the same way
		$result = $this->localProjectService->createCircleShare($projectId, 'unknowncircleid', 'test2');
		$this->assertEquals(['message' => 'No such circle'], $result);
	}

	public function testGetProjectInfoNotFound() {
		$app = new Application();
		$c = $app->getContainer();
		$oldApiController = new OldApiController(
			Application::APP_ID,
			$this->createMock(IRequest::class),
			$c->get(IL10N::class),
			$c->get(BillMapper::class),
			$c->get(ProjectMapper::class),
			$c->get(LocalProjectService::class),
			$c->get(ActivityManager::class),
			'test'
		);

		$resp = $oldApiController->apiPrivGetProjectInfo('doesnotexist');
		$this->assertEquals(Http::STATUS_NOT_FOUND, $resp->getStatus());
		$this->assertEquals(['message' => 'Project not found'], $resp->getData());

		$resp = $this->apiController->getProjectInfo('doesnotexist');
		$this->assertEquals(Http::STATUS_NOT_FOUND, $resp->getStatus());
	}

	public function testPublicGetProjectInfoWhenProjectIsGone() {
		$projectId = 'pubgone';
		$resp = $this->apiController->createProject($projectId, 'SuperProj');
		$this->assertEquals(Http::STATUS_OK, $resp->getStatus(), json_encode($resp->getData()));
		$share = $this->localProjectService->createPublicShare($projectId, 'test');
		$this->assertTrue(isset($share['userid']));
		$token = $share['userid'];

		// simulate the project being gone while the share still exists
		$app = new Application();
		$c = $app->getContainer();
		$projectMapper = $c->get(ProjectMapper::class);
		$projectMapper->delete($projectMapper->getById($projectId));

		$publicApiController = new PublicApiController(
			Application::APP_ID,
			$this->createMock(IRequest::class),
			$c->get(IL10N::class),
			$c->get(BillMapper::class),
			$c->get(ShareMapper::class),
			$c->get(LocalProjectService::class),
			$c->get(ActivityManager::class)
		);
		$resp = $publicApiController->publicGetProjectInfo($token);
		$this->assertEquals(Http::STATUS_NOT_FOUND, $resp->getStatus());
		$this->assertEquals(['message' => 'Project not found'], $resp->getData());

		// clean up the orphaned share
		$shareMapper = $c->get(ShareMapper::class);
		$shareMapper->delete($shareMapper->getLinkShareByToken($token));
	}

	private function findShareByType(array $shares, string $type): ?array {
		foreach ($shares as $share) {
			if ($share['type'] === $type) {
				return $share;
			}
		}
		return null;
	}

	public function testBillCommentMaxLength() {
		$projectId = 'commentlen';
		$this->createAndPopulateProject($projectId);
		$memberId = $this->localProjectService->getMembers($projectId)[0]['id'];

		// a comment of exactly the maximum length is accepted
		$maxComment = str_repeat('a', Application::MAX_COMMENT_LENGTH);
		$billId = $this->localProjectService->createBill(
			$projectId, '2026-06-01', 'with long comment', $memberId, (string)$memberId, 10.0,
			Application::FREQUENCY_NO, null, null, null, 0, null, null, $maxComment
		);
		$this->assertGreaterThan(0, $billId);
		$bill = $this->billMapper->getBill($projectId, $billId);
		$this->assertEquals($maxComment, $bill['comment']);

		// a longer comment is refused on creation
		try {
			$this->localProjectService->createBill(
				$projectId, '2026-06-02', 'with longer comment', $memberId, (string)$memberId, 10.0,
				Application::FREQUENCY_NO, null, null, null, 0, null, null, $maxComment . 'a'
			);
			$this->fail('Too long comment was accepted');
		} catch (CospendBasicException $e) {
			$this->assertEquals(Http::STATUS_BAD_REQUEST, $e->getCode());
		}

		// a longer comment is refused on edition
		try {
			$this->localProjectService->editBill(
				$projectId, $billId, null, null, null, null,
				null, null, null, null, null, null, null, null, $maxComment . 'a'
			);
			$this->fail('Too long comment was accepted');
		} catch (CospendBasicException $e) {
			$this->assertEquals(Http::STATUS_BAD_REQUEST, $e->getCode());
		}

		// a comment of exactly the maximum length can still be saved on edition
		$this->localProjectService->editBill(
			$projectId, $billId, null, null, null, null,
			null, null, null, null, null, null, null, null, $maxComment
		);
		$bill = $this->billMapper->getBill($projectId, $billId);
		$this->assertEquals($maxComment, $bill['comment']);
	}

	public function testMoveBill() {
		$projectId = 'original';
		$toProjectId = 'newproject';
		$project = $this->createAndPopulateProject($projectId);
		$toProject = $this->createAndPopulateProject($toProjectId);

		// get the bills created for the first project
		$bills = $this->billMapper->getBillsClassic($projectId);

		// find the bill with payment method and category
		$bill = array_filter($bills, static function ($bill) {
			return $bill['paymentmodeid'] !== 0 && $bill['categoryid'] !== 0;
		});
		$bill = array_shift($bill);

		// remember the names of the origin category and payment mode
		$originCategoryName = null;
		foreach ($project['categories'] as $category) {
			if ($category['id'] === $bill['categoryid']) {
				$originCategoryName = $category['name'];
				break;
			}
		}
		$originPaymentModeName = null;
		foreach ($project['paymentmodes'] as $paymentMode) {
			if ($paymentMode['id'] === $bill['paymentmodeid']) {
				$originPaymentModeName = $paymentMode['name'];
				break;
			}
		}

		$resp = $this->apiController->moveBill($projectId, $bill['id'], $toProjectId);
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);
		$respData = $resp->getData();

		// ensure they're not the same bill id
		$this->assertNotEquals($bill['id'], $respData);

		// bill moved, ensure the new bill has the right data in it
		$bill = $this->billMapper->getBill($toProjectId, $respData);

		$this->assertNotNull($bill);

		// the moved bill gets the destination category and payment mode that
		// match the origin ones by name; do not rely on the order of the
		// category list, it is not guaranteed to be the insertion order
		$destCategories = array_filter($toProject['categories'], static function ($category) use ($originCategoryName) {
			return $category['name'] === $originCategoryName;
		});
		$destPaymentModes = array_filter($toProject['paymentmodes'], static function ($paymentMode) use ($originPaymentModeName) {
			return $paymentMode['name'] === $originPaymentModeName;
		});
		$destCategory = reset($destCategories);
		$destPaymentMode = reset($destPaymentModes);

		$this->assertNotFalse($destCategory);
		$this->assertNotFalse($destPaymentMode);

		$this->assertEquals($destCategory['id'], $bill['categoryid']);
		$this->assertEquals($destPaymentMode['id'], $bill['paymentmodeid']);

		// find the bill that does have a category but not a payment mode
		$bill = array_filter($bills, static function ($bill) {
			return $bill['paymentmodeid'] === 0 && $bill['categoryid'] !== 0;
		});
		$bill = array_shift($bill);

		// create a new payment mode
		$paymentModeId = $this->localProjectService->createPaymentMode($projectId, 'new method', null, '#123123');
		// create a new category
		$category = $this->localProjectService->createCategory($projectId, 'new category', null, '#123123');
		// ensure it has a new payment mode and category that do not exist in destination
		$this->localProjectService->editBill(
			$projectId, $bill['id'], null, null, null, null,
			null, null, null, $paymentModeId, $category
		);

		// finally move to the new project
		$resp = $this->apiController->moveBill($projectId, $bill['id'], $toProjectId);
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);
		$respData = $resp->getData();

		$bill = $this->billMapper->getBill($toProjectId, $respData);

		$this->assertNotEquals($bill['paymentmodeid'], $paymentModeId);
		$this->assertNotEquals($bill['categoryid'], $category);

		// get the bill that has no category and no payment mode
		$bill = array_filter($bills, static function ($bill) {
			return $bill['paymentmodeid'] === 0 && $bill['categoryid'] === 0;
		});
		$bill = array_shift($bill);

		// ensure the bill has multiple owerIds
		$this->assertEquals(2, count($bill['owerIds']));

		$originalMember = array_shift($project['members']);

		// re-create destination project so It's completely empty
		$this->localProjectService->deleteProject($toProjectId);
		$resp = $this->apiController->createProject($toProjectId, 'SuperProj', 'toto');
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);

		// try to move the bill to the new project
		$resp = $this->apiController->moveBill($projectId, $bill['id'], $toProjectId);
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_BAD_REQUEST, $status);

		// now create the member in the destination project and try again
		$newMemberId = $this->localProjectService->createMember($toProjectId, $originalMember['name']);

		// ensure no error happened when creating the new member
		$this->assertFalse(isset($newMemberId['error']));
		$this->assertEquals(2, count($bill['owerIds']));

		$resp = $this->apiController->moveBill($projectId, $bill['id'], $toProjectId);
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_OK, $status);
		$data = $resp->getData();

		// get the new bill and check the owerIds info too
		$bill = $this->billMapper->getBill($toProjectId, $data);
		$this->assertEquals(1, count($bill['owerIds']));
		// ensure payment mode and category are right too
		$this->assertEquals(0, $bill['paymentmodeid']);
		$this->assertEquals(0, $bill['categoryid']);

		$this->localProjectService->deleteProject($projectId);
		$this->localProjectService->deleteProject($toProjectId);
	}

	public function testMoveBillNoSourceAccess() {
		// source project owned by test2
		$sourceProjectId = 'mvsrc';
		$resp = $this->apiController2->createProject($sourceProjectId, 'SrcProj');
		$this->assertEquals(Http::STATUS_OK, $resp->getStatus(), json_encode($resp->getData()));
		$resp = $this->apiController2->createMember($sourceProjectId, 'srcmember');
		$sourceMemberId = $resp->getData()['id'];
		$resp = $this->apiController2->createBill($sourceProjectId, '2019-01-22', 'srcbill', $sourceMemberId, (string)$sourceMemberId, 10.0, Application::FREQUENCY_NO);
		$this->assertEquals(Http::STATUS_OK, $resp->getStatus(), json_encode($resp->getData()));
		$billId = $resp->getData();

		// target project owned by test
		$targetProjectId = 'mvtgt';
		$resp = $this->apiController->createProject($targetProjectId, 'TgtProj');
		$this->assertEquals(Http::STATUS_OK, $resp->getStatus(), json_encode($resp->getData()));
		$this->apiController->createMember($targetProjectId, 'tgtmember');

		// 'test' has no access to the source project: the move must be rejected
		// even though the target project is accessible
		$resp = $this->apiController->moveBill($sourceProjectId, $billId, $targetProjectId);
		$this->assertEquals(Http::STATUS_UNAUTHORIZED, $resp->getStatus());

		$this->localProjectService->deleteProject($sourceProjectId);
		$this->localProjectService->deleteProject($targetProjectId);
	}

	public function testCreateProjectInvalidId() {
		// '@' is reserved for federated project ids
		$resp = $this->apiController->createProject('bad@id', 'BadProj');
		$this->assertEquals(Http::STATUS_BAD_REQUEST, $resp->getStatus());
		$this->assertEquals(['message' => 'Invalid project id'], $resp->getData());
	}

	public function testCreateFederatedShareInvalidCloudId() {
		$this->localProjectService->createProject('FederatedProj', 'fedproj', null, 'test');

		$thrown = false;
		try {
			$this->localProjectService->createFederatedShare('fedproj', 'invalid!user@remote.example.net', 'test');
		} catch (CospendBasicException $e) {
			$thrown = true;
		}
		$this->assertTrue($thrown, 'An invalid cloud id should be rejected');

		// nothing must be left behind, the next invite attempt must not fail
		// with "Share already exists"
		$shareMapper = (new Application())->getContainer()->get(ShareMapper::class);
		$shares = $shareMapper->getSharesOfProject('fedproj', Share::TYPE_FEDERATION);
		$this->assertCount(0, $shares);
	}
}
