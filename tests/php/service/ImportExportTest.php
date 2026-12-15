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
use OCP\AppFramework\Http;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IUserManager;
use OCP\Share\IManager;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
class ImportExportTest extends TestCase {

	private const PROJECT_ID = 'roundtrip';
	private const EXPORT_PATH = '/Cospend/roundtrip.csv';
	private const LEGACY_EXPORT_PATH = '/Cospend/legacydupow.csv';
	private const OWERIDS_PATH = '/Cospend/owerids.csv';
	private const SPLITWISE_PATH = '/Cospend/splitwise.csv';
	private const SETTLEMENT_EXPORT_PATH = '/Cospend/roundtrip-settlement.csv';
	private const STATS_EXPORT_PATH = '/Cospend/roundtrip-stats.csv';

	private LocalProjectService $localProjectService;
	private ApiController $apiController;
	private IRootFolder $rootFolder;

	public static function setUpBeforeClass(): void {
		$app = new Application();
		$c = $app->getContainer();

		$userManager = $c->get(IUserManager::class);
		foreach (['test', 'test2', 'test3'] as $userId) {
			$user = $userManager->get($userId);
			if ($user !== null) {
				$user->delete();
			}
		}

		$u1 = $userManager->createUser('test', 'T0T0T0');
		$u1->setSystemEMailAddress('toto@toto.net');
		$u2 = $userManager->createUser('test2', 'T0T0T0');
		$u3 = $userManager->createUser('test3', 'T0T0T0');

		$groupManager = $c->get(IGroupManager::class);
		$group1 = $groupManager->get('group1test');
		if ($group1 !== null) {
			$group1->delete();
		}
		$group2 = $groupManager->get('group2test');
		if ($group2 !== null) {
			$group2->delete();
		}
		$groupManager->createGroup('group1test');
		$groupManager->get('group1test')->addUser($u1);
		$groupManager->createGroup('group2test');
		$groupManager->get('group2test')->addUser($u2);
	}

	protected function setUp(): void {
		$request = $this->getMockBuilder('\OCP\IRequest')
			->disableOriginalConstructor()
			->getMock();

		$app = new Application();
		$c = $app->getContainer();
		$this->localProjectService = $c->get(LocalProjectService::class);
		$this->rootFolder = $c->get(IRootFolder::class);
		$this->apiController = new ApiController(
			Application::APP_ID,
			$request,
			$c->get(IManager::class),
			$c->get(IL10N::class),
			$c->get(\OCA\Cospend\Db\BillMapper::class),
			$c->get(\OCA\Cospend\Db\ProjectMapper::class),
			$this->localProjectService,
			$c->get(CospendService::class),
			$c->get(ActivityManager::class),
			$this->rootFolder,
			'test'
		);

		$this->deleteTestArtifacts();
	}

	public static function tearDownAfterClass(): void {
		$app = new Application();
		$c = $app->getContainer();
		$userManager = $c->get(IUserManager::class);
		foreach (['test', 'test2', 'test3'] as $userId) {
			$user = $userManager->get($userId);
			if ($user !== null) {
				$user->delete();
			}
		}

		$groupManager = $c->get(IGroupManager::class);
		$group1 = $groupManager->get('group1test');
		if ($group1 !== null) {
			$group1->delete();
		}
		$group2 = $groupManager->get('group2test');
		if ($group2 !== null) {
			$group2->delete();
		}
	}

	protected function tearDown(): void {
		$this->deleteTestArtifacts();
	}

	public function testProjectExportAndImportRoundTrip(): void {
		$createdProject = $this->localProjectService->createProject(self::PROJECT_ID, self::PROJECT_ID, null, 'test');
		$this->assertSame(self::PROJECT_ID, $createdProject['id']);

		$alice = $this->localProjectService->createMember(self::PROJECT_ID, 'Alice', 1.0, true, '#112233');
		$bob = $this->localProjectService->createMember(self::PROJECT_ID, 'Bob', 2.0, true, '#445566');
		$carol = $this->localProjectService->createMember(self::PROJECT_ID, 'Carol', 1.5, false, '#778899');

		$foodCategoryResponse = $this->apiController->createCategory(self::PROJECT_ID, 'Food', 'fork', '#AA5500');
		$this->assertSame(Http::STATUS_OK, $foodCategoryResponse->getStatus());
		$foodCategoryId = $foodCategoryResponse->getData();

		$travelCategoryResponse = $this->apiController->createCategory(self::PROJECT_ID, 'Travel', 'train', '#0055AA');
		$this->assertSame(Http::STATUS_OK, $travelCategoryResponse->getStatus());
		$travelCategoryId = $travelCategoryResponse->getData();

		$cashPaymentModeResponse = $this->apiController->createPaymentMode(self::PROJECT_ID, 'Cash', 'cash', '#228833');
		$this->assertSame(Http::STATUS_OK, $cashPaymentModeResponse->getStatus());
		$cashPaymentModeId = $cashPaymentModeResponse->getData();

		$wirePaymentModeResponse = $this->apiController->createPaymentMode(self::PROJECT_ID, 'Wire', 'bank', '#663399');
		$this->assertSame(Http::STATUS_OK, $wirePaymentModeResponse->getStatus());
		$wirePaymentModeId = $wirePaymentModeResponse->getData();

		$this->localProjectService->editProject(self::PROJECT_ID, self::PROJECT_ID, null, null, 'USD');
		$this->localProjectService->createCurrency(self::PROJECT_ID, 'CHF', 0.92);

		$dinnerTimestamp = 1705276800;
		$trainTimestamp = 1706745600;

		$dinnerResponse = $this->apiController->createBill(
			self::PROJECT_ID,
			null,
			'Dinner',
			$alice['id'],
			$alice['id'] . ',' . $bob['id'],
			42.5,
			Application::FREQUENCY_NO,
			null,
			$cashPaymentModeId,
			$foodCategoryId,
			0,
			null,
			$dinnerTimestamp,
			'pizza & drinks',
			1,
		);
		$this->assertSame(Http::STATUS_OK, $dinnerResponse->getStatus());

		$trainResponse = $this->apiController->createBill(
			self::PROJECT_ID,
			null,
			'Train tickets',
			$bob['id'],
			$alice['id'] . ',' . $bob['id'] . ',' . $carol['id'],
			99.99,
			Application::FREQUENCY_MONTHLY,
			null,
			$wirePaymentModeId,
			$travelCategoryId,
			1,
			'2024-06-01',
			$trainTimestamp,
			'',
			2,
		);
		$this->assertSame(Http::STATUS_OK, $trainResponse->getStatus());

		$originalProjectInfo = $this->localProjectService->getProjectInfo(self::PROJECT_ID);
		$originalBills = $this->localProjectService->getBills(self::PROJECT_ID)['bills'];

		$exportResponse = $this->apiController->exportCsvProject(self::PROJECT_ID);
		$this->assertSame(Http::STATUS_OK, $exportResponse->getStatus());
		$this->assertSame(['path' => self::EXPORT_PATH], $exportResponse->getData());

		$exportedContent = $this->getUserFileContent(self::EXPORT_PATH);
		$this->assertStringContainsString("id,name,weight,active,color\n", $exportedContent);
		$this->assertStringContainsString($alice['id'] . ",Alice,1,1,#112233\n", $exportedContent);
		$this->assertStringContainsString($bob['id'] . ",Bob,2,1,#445566\n", $exportedContent);
		$this->assertStringContainsString($carol['id'] . ",Carol,1.5,0,#778899\n", $exportedContent);
		$this->assertStringContainsString("\nwhat,amount,date,timestamp,payer_name,payer_weight,payer_active,owers,owerids,repeat,repeatfreq,repeatallactive,repeatuntil,categoryid,paymentmode,paymentmodeid,comment,deleted\n", $exportedContent);
		$this->assertStringContainsString(
			'Dinner,42.5,2024-01-15,1705276800,Alice,1,1,"Alice,Bob","'
			. $alice['id'] . ',' . $bob['id'] . '",n,1,0,,'
			. $foodCategoryId . ',n,' . $cashPaymentModeId . ',pizza+%26+drinks,0',
			$exportedContent
		);
		$this->assertStringContainsString(
			'"Train tickets",99.99,2024-02-01,1706745600,Bob,2,1,"Alice,Bob,Carol","'
			. $alice['id'] . ',' . $bob['id'] . ',' . $carol['id'] . '",m,2,1,2024-06-01,'
			. $travelCategoryId . ',n,' . $wirePaymentModeId . ',,0',
			$exportedContent
		);
		$this->assertStringContainsString("\ncategoryname,categoryid,icon,color\n", $exportedContent);
		$this->assertStringContainsString('Food,' . $foodCategoryId . ",fork,#AA5500\n", $exportedContent);
		$this->assertStringContainsString('Travel,' . $travelCategoryId . ",train,#0055AA\n", $exportedContent);
		$this->assertStringContainsString("\npaymentmodename,paymentmodeid,icon,color\n", $exportedContent);
		$this->assertStringContainsString('Cash,' . $cashPaymentModeId . ",cash,#228833\n", $exportedContent);
		$this->assertStringContainsString('Wire,' . $wirePaymentModeId . ",bank,#663399\n", $exportedContent);
		$this->assertStringContainsString("\ncurrencyname,exchange_rate\n", $exportedContent);
		$this->assertStringContainsString("\nUSD,1\n", $exportedContent);
		$this->assertStringContainsString("\nCHF,0.92\n", $exportedContent);

		$importResponse = $this->apiController->importCsvProject(self::EXPORT_PATH);
		$this->assertSame(Http::STATUS_OK, $importResponse->getStatus());
		$importedProjectInfo = $importResponse->getData();
		$this->assertSame(self::PROJECT_ID . '-1', $importedProjectInfo['id']);
		$this->assertSame(self::PROJECT_ID, $importedProjectInfo['name']);

		$importedBills = $this->localProjectService->getBills($importedProjectInfo['id'])['bills'];

		$this->assertSame(
			$this->normalizeProjectSnapshot($originalProjectInfo, $originalBills),
			$this->normalizeProjectSnapshot($importedProjectInfo, $importedBills),
		);
	}

	public function testTrashedBillExportAndImportRoundTrip(): void {
		$createdProject = $this->localProjectService->createProject(self::PROJECT_ID, self::PROJECT_ID, null, 'test');
		$this->assertSame(self::PROJECT_ID, $createdProject['id']);

		$alice = $this->localProjectService->createMember(self::PROJECT_ID, 'Alice', 1.0, true, '#112233');
		$bob = $this->localProjectService->createMember(self::PROJECT_ID, 'Bob', 1.0, true, '#445566');

		$foodCategoryResponse = $this->apiController->createCategory(self::PROJECT_ID, 'Food', 'fork', '#AA5500');
		$this->assertSame(Http::STATUS_OK, $foodCategoryResponse->getStatus());
		$foodCategoryId = $foodCategoryResponse->getData();

		$cashPaymentModeResponse = $this->apiController->createPaymentMode(self::PROJECT_ID, 'Cash', 'cash', '#228833');
		$this->assertSame(Http::STATUS_OK, $cashPaymentModeResponse->getStatus());
		$cashPaymentModeId = $cashPaymentModeResponse->getData();

		$dinnerTimestamp = 1705276800;
		$coffeeTimestamp = 1705363200;

		$dinnerResponse = $this->apiController->createBill(
			self::PROJECT_ID,
			null,
			'Dinner',
			$alice['id'],
			$alice['id'] . ',' . $bob['id'],
			42.5,
			Application::FREQUENCY_NO,
			null,
			$cashPaymentModeId,
			$foodCategoryId,
			0,
			null,
			$dinnerTimestamp,
			'',
			1,
		);
		$this->assertSame(Http::STATUS_OK, $dinnerResponse->getStatus());

		$coffeeResponse = $this->apiController->createBill(
			self::PROJECT_ID,
			null,
			'Coffee',
			$bob['id'],
			$alice['id'] . ',' . $bob['id'],
			3.5,
			Application::FREQUENCY_NO,
			null,
			$cashPaymentModeId,
			$foodCategoryId,
			0,
			null,
			$coffeeTimestamp,
			'',
			1,
		);
		$this->assertSame(Http::STATUS_OK, $coffeeResponse->getStatus());
		$coffeeBillId = $coffeeResponse->getData();

		// move one bill to the trash bin
		$this->localProjectService->deleteBill(self::PROJECT_ID, $coffeeBillId);

		$this->assertCount(1, $this->localProjectService->getBills(self::PROJECT_ID)['bills']);

		$originalProjectInfo = $this->localProjectService->getProjectInfo(self::PROJECT_ID);
		$originalBills = $this->localProjectService->getBills(self::PROJECT_ID, deleted: null)['bills'];
		$originalSnapshot = $this->normalizeProjectSnapshot($originalProjectInfo, $originalBills);

		$exportResponse = $this->apiController->exportCsvProject(self::PROJECT_ID);
		$this->assertSame(Http::STATUS_OK, $exportResponse->getStatus());
		$this->assertSame(['path' => self::EXPORT_PATH], $exportResponse->getData());

		$exportedContent = $this->getUserFileContent(self::EXPORT_PATH);
		// the trashed bill is exported too, with the deleted flag set
		$this->assertStringContainsString(
			'Coffee,3.5,2024-01-16,1705363200,Bob,1,1,',
			$exportedContent
		);
		$this->assertStringContainsString(
			',n,1,0,,' . $foodCategoryId . ',n,' . $cashPaymentModeId . ',,1',
			$exportedContent
		);
		// the active bill keeps its deleted flag at 0
		$this->assertStringContainsString(
			',n,1,0,,' . $foodCategoryId . ',n,' . $cashPaymentModeId . ',,0',
			$exportedContent
		);

		$importResponse = $this->apiController->importCsvProject(self::EXPORT_PATH);
		$this->assertSame(Http::STATUS_OK, $importResponse->getStatus());
		$importedProjectInfo = $importResponse->getData();
		$this->assertSame(self::PROJECT_ID . '-1', $importedProjectInfo['id']);

		$importedBills = $this->localProjectService->getBills($importedProjectInfo['id'], deleted: null)['bills'];
		$this->assertSame(
			$originalSnapshot,
			$this->normalizeProjectSnapshot($importedProjectInfo, $importedBills),
		);
	}

	public function testExportAndImportRoundTripWithSpecialCharacters(): void {
		$createdProject = $this->localProjectService->createProject(self::PROJECT_ID, self::PROJECT_ID, null, 'test');
		$this->assertSame(self::PROJECT_ID, $createdProject['id']);

		// quotes and a trailing backslash used to produce unparsable CSV
		$quoted = $this->localProjectService->createMember(self::PROJECT_ID, 'Alice "Ali"', 1.0, true, '#112233');
		$backslash = $this->localProjectService->createMember(self::PROJECT_ID, 'Bob\\', 1.0, true, '#445566');

		$categoryResponse = $this->apiController->createCategory(self::PROJECT_ID, 'Food, "fancy"', 'fork', '#AA5500');
		$this->assertSame(Http::STATUS_OK, $categoryResponse->getStatus());
		$categoryId = $categoryResponse->getData();

		$paymentModeResponse = $this->apiController->createPaymentMode(self::PROJECT_ID, 'Card \\', 'card', '#228833');
		$this->assertSame(Http::STATUS_OK, $paymentModeResponse->getStatus());
		$paymentModeId = $paymentModeResponse->getData();

		$billResponse = $this->apiController->createBill(
			self::PROJECT_ID,
			null,
			"Dinner \"special\"\nwith dessert\\",
			$quoted['id'],
			$quoted['id'] . ',' . $backslash['id'],
			10.0,
			Application::FREQUENCY_NO,
			null,
			$paymentModeId,
			$categoryId,
			0,
			null,
			1705276800,
			'say "hi"',
			1,
		);
		$this->assertSame(Http::STATUS_OK, $billResponse->getStatus());

		$originalProjectInfo = $this->localProjectService->getProjectInfo(self::PROJECT_ID);
		$originalBills = $this->localProjectService->getBills(self::PROJECT_ID)['bills'];

		$exportResponse = $this->apiController->exportCsvProject(self::PROJECT_ID);
		$this->assertSame(Http::STATUS_OK, $exportResponse->getStatus());

		$exportedContent = $this->getUserFileContent(self::EXPORT_PATH);
		$this->assertStringContainsString("\"Alice \"\"Ali\"\"\",1,1,#112233\n", $exportedContent);
		$this->assertStringContainsString($backslash['id'] . ",Bob\\,1,1,#445566\n", $exportedContent);
		// a backslash before a quote must not be treated as an escape character
		$this->assertStringContainsString('with dessert\\"', $exportedContent);
		$this->assertStringContainsString('"Food, ""fancy"""', $exportedContent);

		$importResponse = $this->apiController->importCsvProject(self::EXPORT_PATH);
		$this->assertSame(Http::STATUS_OK, $importResponse->getStatus());
		$importedProjectInfo = $importResponse->getData();
		$importedBills = $this->localProjectService->getBills($importedProjectInfo['id'])['bills'];

		$this->assertSame(
			$this->normalizeProjectSnapshot($originalProjectInfo, $originalBills),
			$this->normalizeProjectSnapshot($importedProjectInfo, $importedBills),
		);
	}

	public function testSettlementAndStatisticsExportWithSpecialCharacters(): void {
		$this->localProjectService->createProject(self::PROJECT_ID, self::PROJECT_ID, null, 'test');
		$quoted = $this->localProjectService->createMember(self::PROJECT_ID, 'Alice "Ali"', 1.0, true, '#112233');
		$backslash = $this->localProjectService->createMember(self::PROJECT_ID, 'Bob\\', 1.0, true, '#445566');

		$billResponse = $this->apiController->createBill(
			self::PROJECT_ID, null, 'Dinner', $quoted['id'], $quoted['id'] . ',' . $backslash['id'], 10.0,
			Application::FREQUENCY_NO, null, null, null, 0, null, 1705276800, '', 1,
		);
		$this->assertSame(Http::STATUS_OK, $billResponse->getStatus());

		$settlementResponse = $this->apiController->exportCsvSettlement(self::PROJECT_ID);
		$this->assertSame(['path' => self::SETTLEMENT_EXPORT_PATH], $settlementResponse->getData());
		$settlementRows = $this->parseCsv($this->getUserFileContent(self::SETTLEMENT_EXPORT_PATH));
		$this->assertCount(2, $settlementRows);
		$this->assertSame(['Bob\\', 'Alice "Ali"', '5'], $settlementRows[1]);

		$statsResponse = $this->apiController->exportCsvStatistics(self::PROJECT_ID);
		$this->assertSame(['path' => self::STATS_EXPORT_PATH], $statsResponse->getData());
		$statsRows = $this->parseCsv($this->getUserFileContent(self::STATS_EXPORT_PATH));
		$this->assertCount(3, $statsRows);
		$statsByName = [];
		foreach (array_slice($statsRows, 1) as $row) {
			$this->assertCount(4, $row);
			$statsByName[$row[0]] = array_slice($row, 1);
		}
		$this->assertSame(['10', '5', '5'], $statsByName['Alice "Ali"']);
		$this->assertSame(['0', '5', '-5'], $statsByName['Bob\\']);
	}

	public function testImportCsvWithDuplicatedOwers(): void {
		// a project exported before duplicate owers were rejected contains
		// the same member twice in the owers column and must still import
		$csv = "name,weight,active,color\n"
			. '"Alice",1,1,"#112233"' . "\n"
			. '"Bob",1,1,"#445566"' . "\n"
			. "\n"
			. "what,amount,date,timestamp,payer_name,payer_weight,payer_active,owers,repeat,repeatfreq,repeatallactive,repeatuntil,categoryid,paymentmode,paymentmodeid,comment,deleted\n"
			. '"Legacy",30,2024-01-15,1705276800,"Alice",1,1,"Alice,Bob,Bob",n,1,0,,,n,0,"",0' . "\n";
		$userFolder = $this->rootFolder->getUserFolder('test');
		if (!$userFolder->nodeExists('/Cospend')) {
			$userFolder->newFolder('/Cospend');
		}
		$file = $userFolder->newFile(self::LEGACY_EXPORT_PATH);
		$handle = $file->fopen('w');
		fwrite($handle, $csv);
		fclose($handle);

		$importResponse = $this->apiController->importCsvProject(self::LEGACY_EXPORT_PATH);
		$this->assertSame(Http::STATUS_OK, $importResponse->getStatus());
		$importedProjectInfo = $importResponse->getData();
		$this->assertSame('legacydupow', $importedProjectInfo['id']);

		$bills = $this->localProjectService->getBills($importedProjectInfo['id'])['bills'];
		$this->assertCount(1, $bills);
		$owerNames = array_map(static fn (array $ower) => $ower['name'], $bills[0]['owers']);
		$this->assertSame(['Alice', 'Bob'], $owerNames);
	}

	public function testCommaInMemberNameExportImportRoundTrip(): void {
		$createdProject = $this->localProjectService->createProject(self::PROJECT_ID, self::PROJECT_ID, null, 'test');
		$this->assertSame(self::PROJECT_ID, $createdProject['id']);

		$alice = $this->localProjectService->createMember(self::PROJECT_ID, 'Alice', 1.0, true, '#112233');
		$commaMember = $this->localProjectService->createMember(self::PROJECT_ID, 'Carol, comma', 1.0, true, '#445566');

		$billResponse = $this->apiController->createBill(
			self::PROJECT_ID, null, 'Dinner', $alice['id'], $alice['id'] . ',' . $commaMember['id'], 30.0,
			Application::FREQUENCY_NO, null, null, null, 0, null, 1705276800, '', 1,
		);
		$this->assertSame(Http::STATUS_OK, $billResponse->getStatus());

		$exportResponse = $this->apiController->exportCsvProject(self::PROJECT_ID);
		$this->assertSame(['path' => self::EXPORT_PATH], $exportResponse->getData());
		$exportedContent = $this->getUserFileContent(self::EXPORT_PATH);
		$this->assertStringContainsString(',"Carol, comma",1,1,#445566', $exportedContent);
		$this->assertStringContainsString('Alice,1,1,"Alice,Carol, comma","' . $alice['id'] . ',' . $commaMember['id'] . '",n,1,0', $exportedContent);

		$importResponse = $this->apiController->importCsvProject(self::EXPORT_PATH);
		$this->assertSame(Http::STATUS_OK, $importResponse->getStatus());
		$importedProjectInfo = $importResponse->getData();

		$members = $this->localProjectService->getMembers($importedProjectInfo['id']);
		$memberNames = array_map(static fn (array $member) => $member['name'], $members);
		sort($memberNames);
		$this->assertSame(['Alice', 'Carol, comma'], $memberNames);

		$bills = $this->localProjectService->getBills($importedProjectInfo['id'])['bills'];
		$this->assertCount(1, $bills);
		$owerNames = array_map(static fn (array $ower) => $ower['name'], $bills[0]['owers']);
		$this->assertSame(['Alice', 'Carol, comma'], $owerNames);
	}

	public function testImportCsvWithOwerIds(): void {
		$csv = "id,name,weight,active,color\n"
			. '"1","Alice",1,1,"#112233"' . "\n"
			. '"2","Bob",1,1,"#445566"' . "\n"
			. "\n"
			. "what,amount,date,timestamp,payer_name,payer_weight,payer_active,owers,owerids,repeat,repeatfreq,repeatallactive,repeatuntil,categoryid,paymentmode,paymentmodeid,comment,deleted\n"
			. '"Dinner",30,2024-01-15,1705276800,"Alice",1,1,"","1,2",n,1,0,,,n,0,"",0' . "\n";
		$this->writeUserCsvFile(self::OWERIDS_PATH, $csv);

		$importResponse = $this->apiController->importCsvProject(self::OWERIDS_PATH);
		$this->assertSame(Http::STATUS_OK, $importResponse->getStatus());
		$importedProjectInfo = $importResponse->getData();
		$this->assertSame('owerids', $importedProjectInfo['id']);

		$members = $this->localProjectService->getMembers($importedProjectInfo['id']);
		$memberNames = array_map(static fn (array $member) => $member['name'], $members);
		sort($memberNames);
		$this->assertSame(['Alice', 'Bob'], $memberNames);

		$bills = $this->localProjectService->getBills($importedProjectInfo['id'])['bills'];
		$this->assertCount(1, $bills);
		$owerNames = array_map(static fn (array $ower) => $ower['name'], $bills[0]['owers']);
		$this->assertSame(['Alice', 'Bob'], $owerNames);
	}

	public function testImportCsvWithUnknownOwerId(): void {
		$csv = "id,name,weight,active,color\n"
			. '"1","Alice",1,1,"#112233"' . "\n"
			. '"2","Bob",1,1,"#445566"' . "\n"
			. "\n"
			. "what,amount,date,timestamp,payer_name,payer_weight,payer_active,owers,owerids,repeat,repeatfreq,repeatallactive,repeatuntil,categoryid,paymentmode,paymentmodeid,comment,deleted\n"
			. '"Dinner",30,2024-01-15,1705276800,"Alice",1,1,"","1,3",n,1,0,,,n,0,"",0' . "\n";
		$this->writeUserCsvFile(self::OWERIDS_PATH, $csv);

		$importResponse = $this->apiController->importCsvProject(self::OWERIDS_PATH);
		$this->assertSame(Http::STATUS_BAD_REQUEST, $importResponse->getStatus());
		$this->assertStringContainsString('invalid owers', $importResponse->getData()['message']);
	}

	public function testImportCsvWithDuplicateMemberIds(): void {
		$csv = "id,name,weight,active,color\n"
			. '"1","Alice",1,1,"#112233"' . "\n"
			. '"1","Bob",1,1,"#445566"' . "\n";
		$this->writeUserCsvFile(self::OWERIDS_PATH, $csv);

		$importResponse = $this->apiController->importCsvProject(self::OWERIDS_PATH);
		$this->assertSame(Http::STATUS_BAD_REQUEST, $importResponse->getStatus());
		$this->assertStringContainsString('invalid member', $importResponse->getData()['message']);
	}

	public function testNumericMemberNameExportImportRoundTrip(): void {
		$this->localProjectService->createProject(self::PROJECT_ID, self::PROJECT_ID, null, 'test');
		$alice = $this->localProjectService->createMember(self::PROJECT_ID, 'Alice');
		$numericMember = $this->localProjectService->createMember(self::PROJECT_ID, '123');

		$billResponse = $this->apiController->createBill(
			self::PROJECT_ID, null, 'Dinner', $numericMember['id'], $alice['id'] . ',' . $numericMember['id'], 30.0,
			Application::FREQUENCY_NO, null, null, null, 0, null, 1705276800, '', 1,
		);
		$this->assertSame(Http::STATUS_OK, $billResponse->getStatus());
		$this->apiController->exportCsvProject(self::PROJECT_ID);

		$importResponse = $this->apiController->importCsvProject(self::EXPORT_PATH);
		$this->assertSame(Http::STATUS_OK, $importResponse->getStatus());
		$importedProjectId = $importResponse->getData()['id'];

		$this->assertSame(['123', 'Alice'], $this->getSortedMemberNames($importedProjectId));
		$bills = $this->localProjectService->getBills($importedProjectId)['bills'];
		$this->assertCount(1, $bills);
		$this->assertSame(['Alice', '123'], array_column($bills[0]['owers'], 'name'));
	}

	public function testImportSplitWiseWithNumericMemberName(): void {
		$csv = "Date,Description,Category,Cost,Currency,Alice,123\n"
			. "2024-01-15,Dinner,Food,30.00,EUR,15.00,-15.00\n";
		$this->writeUserCsvFile(self::SPLITWISE_PATH, $csv);

		$importResponse = $this->apiController->importSWProject(self::SPLITWISE_PATH);
		$this->assertSame(Http::STATUS_OK, $importResponse->getStatus());
		$importedProjectId = $importResponse->getData()['id'];

		$this->assertSame(['123', 'Alice'], $this->getSortedMemberNames($importedProjectId));
		$bills = $this->localProjectService->getBills($importedProjectId)['bills'];
		$this->assertCount(1, $bills);
		$this->assertSame(['123'], array_column($bills[0]['owers'], 'name'));
	}

	public function testImportCsvTrimsPayerName(): void {
		$csv = "name,weight,active,color\n"
			. "Alice,1,1,#112233\n"
			. "\" Bob \",2,1,#445566\n"
			. "\n"
			. "what,amount,date,payer_name,payer_weight,owers\n"
			. "Dinner,30,2024-01-15,\" Bob \",2,\"Alice, Bob \"\n";
		$this->writeUserCsvFile(self::OWERIDS_PATH, $csv);

		$importResponse = $this->apiController->importCsvProject(self::OWERIDS_PATH);
		$this->assertSame(Http::STATUS_OK, $importResponse->getStatus());
		$importedProjectId = $importResponse->getData()['id'];

		$this->assertSame(['Alice', 'Bob'], $this->getSortedMemberNames($importedProjectId));
		$bills = $this->localProjectService->getBills($importedProjectId)['bills'];
		$this->assertCount(1, $bills);
		$bob = $this->localProjectService->getMemberByName($importedProjectId, 'Bob');
		$this->assertSame($bob['id'], $bills[0]['payer_id']);
	}

	public function testImportCsvWithInvalidMemberColor(): void {
		$csv = "name,weight,active,color\n"
			. "Alice,1,1,#112233\n"
			. "Bob,1,1,#zzzzzz\n";
		$this->writeUserCsvFile(self::OWERIDS_PATH, $csv);

		$importResponse = $this->apiController->importCsvProject(self::OWERIDS_PATH);
		$this->assertSame(Http::STATUS_BAD_REQUEST, $importResponse->getStatus());
		$this->assertStringContainsString('invalid member on line 3', $importResponse->getData()['message']);
	}

	public function testImportCsvWithEmptyMemberColor(): void {
		$this->writeUserCsvFile(self::OWERIDS_PATH, "name,weight,active,color\nAlice,1,1,\n");

		$importResponse = $this->apiController->importCsvProject(self::OWERIDS_PATH);
		$this->assertSame(Http::STATUS_OK, $importResponse->getStatus());
		$this->assertSame(['Alice'], $this->getSortedMemberNames($importResponse->getData()['id']));
	}

	public function testImportSplitWiseWithBackslashBeforeQuote(): void {
		$csv = "Date,Description,Category,Cost,Currency,Alice,Bob\n"
			. '2024-01-15,"Dinner, dessert\\",Food,30.00,EUR,15.00,-15.00' . "\n"
			. '2024-01-16,"Lunch, coffee",Food,10.00,EUR,5.00,-5.00' . "\n";
		$this->writeUserCsvFile(self::SPLITWISE_PATH, $csv);

		$importResponse = $this->apiController->importSWProject(self::SPLITWISE_PATH);
		$this->assertSame(Http::STATUS_OK, $importResponse->getStatus());

		$bills = $this->localProjectService->getBills($importResponse->getData()['id'])['bills'];
		$billNames = array_column($bills, 'what');
		sort($billNames);
		$this->assertSame(['Dinner, dessert\\', 'Lunch, coffee'], $billNames);
	}

	public function testImportSplitWiseWithLongLines(): void {
		$memberNames = array_map(static fn (int $i) => sprintf('Member with a rather long name %02d', $i), range(1, 40));
		$amounts = array_merge(['39.00'], array_fill(0, 39, '-1.00'));
		$csv = 'Date,Description,Category,Cost,Currency,' . implode(',', $memberNames) . "\n"
			. '2024-01-15,Dinner,Food,40.00,EUR,' . implode(',', $amounts) . "\n";
		$this->writeUserCsvFile(self::SPLITWISE_PATH, $csv);

		$importResponse = $this->apiController->importSWProject(self::SPLITWISE_PATH);
		$this->assertSame(Http::STATUS_OK, $importResponse->getStatus());
		$importedProjectId = $importResponse->getData()['id'];

		$this->assertSame($memberNames, $this->getSortedMemberNames($importedProjectId));
		$bills = $this->localProjectService->getBills($importedProjectId)['bills'];
		$this->assertCount(1, $bills);
		$this->assertCount(39, $bills[0]['owers']);
	}

	private function deleteTestArtifacts(): void {
		foreach ([self::PROJECT_ID, 'legacydupow', 'owerids', 'splitwise'] as $baseId) {
			for ($suffix = 0; $suffix <= 5; $suffix++) {
				$projectId = $suffix === 0 ? $baseId : $baseId . '-' . $suffix;
				try {
					$this->localProjectService->deleteProject($projectId);
				} catch (\Throwable) {
				}
			}
		}

		$userFolder = $this->rootFolder->getUserFolder('test');
		foreach ([self::EXPORT_PATH, self::LEGACY_EXPORT_PATH, self::OWERIDS_PATH, self::SPLITWISE_PATH, self::SETTLEMENT_EXPORT_PATH, self::STATS_EXPORT_PATH] as $path) {
			if ($userFolder->nodeExists($path)) {
				$userFolder->get($path)->delete();
			}
		}
	}

	private function getSortedMemberNames(string $projectId): array {
		$memberNames = array_column($this->localProjectService->getMembers($projectId), 'name');
		sort($memberNames, SORT_STRING);
		return $memberNames;
	}

	private function writeUserCsvFile(string $path, string $content): void {
		$userFolder = $this->rootFolder->getUserFolder('test');
		if (!$userFolder->nodeExists('/Cospend')) {
			$userFolder->newFolder('/Cospend');
		}
		$file = $userFolder->newFile($path);
		$handle = $file->fopen('w');
		fwrite($handle, $content);
		fclose($handle);
	}

	private function getUserFileContent(string $path): string {
		$userFolder = $this->rootFolder->getUserFolder('test');
		$this->assertTrue($userFolder->nodeExists($path));
		$file = $userFolder->get($path);
		$this->assertInstanceOf(File::class, $file);
		$handle = $file->fopen('r');
		$this->assertNotFalse($handle);
		$content = stream_get_contents($handle);
		fclose($handle);
		$this->assertIsString($content);
		return $content;
	}

	private function parseCsv(string $content): array {
		$handle = fopen('php://memory', 'r+');
		fwrite($handle, $content);
		rewind($handle);
		$rows = [];
		while (($row = fgetcsv($handle, 0, ',', '"', '')) !== false) {
			$rows[] = $row;
		}
		fclose($handle);
		return $rows;
	}

	private function normalizeProjectSnapshot(array $projectInfo, array $bills): array {
		$memberNamesById = [];
		$members = array_map(function (array $member) use (&$memberNamesById) {
			$memberNamesById[$member['id']] = $member['name'];
			return [
				'name' => $member['name'],
				'weight' => (float)$member['weight'],
				'activated' => (bool)$member['activated'],
				'color' => $this->rgbArrayToHex($member['color']),
			];
		}, $projectInfo['members']);
		usort($members, static fn (array $a, array $b) => [$a['name']] <=> [$b['name']]);

		$categoryNamesById = [];
		$categories = [];
		foreach ($projectInfo['categories'] as $category) {
			$categoryNamesById[$category['id']] = $category['name'];
			$categories[] = [
				'name' => $category['name'],
				'icon' => $category['icon'],
				'color' => $category['color'],
			];
		}
		usort($categories, static fn (array $a, array $b) => [$a['name'], $a['icon'], $a['color']] <=> [$b['name'], $b['icon'], $b['color']]);

		$paymentModeNamesById = [];
		$paymentModes = [];
		foreach ($projectInfo['paymentmodes'] as $paymentMode) {
			$paymentModeNamesById[$paymentMode['id']] = $paymentMode['name'];
			$paymentModes[] = [
				'name' => $paymentMode['name'],
				'icon' => $paymentMode['icon'],
				'color' => $paymentMode['color'],
			];
		}
		usort($paymentModes, static fn (array $a, array $b) => [$a['name'], $a['icon'], $a['color']] <=> [$b['name'], $b['icon'], $b['color']]);

		$currencies = array_map(static fn (array $currency) => [
			'name' => $currency['name'],
			'exchange_rate' => (float)$currency['exchange_rate'],
		], $projectInfo['currencies']);
		usort($currencies, static fn (array $a, array $b) => [$a['name']] <=> [$b['name']]);

		$normalizedBills = array_map(function (array $bill) use ($memberNamesById, $categoryNamesById, $paymentModeNamesById) {
			$owerNames = array_map(static function (array $ower) use ($memberNamesById) {
				return $ower['name'] ?? $memberNamesById[$ower['id']];
			}, $bill['owers']);
			sort($owerNames);

			return [
				'what' => $bill['what'],
				'comment' => $bill['comment'] ?? '',
				'payer' => $memberNamesById[$bill['payer_id']],
				'owers' => $owerNames,
				'amount' => (float)$bill['amount'],
				'timestamp' => (int)$bill['timestamp'],
				'repeat' => $bill['repeat'],
				'repeatfreq' => (int)$bill['repeatfreq'],
				'repeatallactive' => (int)$bill['repeatallactive'],
				'repeatuntil' => $this->normalizeNullableString($bill['repeatuntil'] ?? null),
				'category' => $bill['categoryid'] !== null ? $categoryNamesById[$bill['categoryid']] : null,
				'paymentmode' => $bill['paymentmodeid'] !== null ? $paymentModeNamesById[$bill['paymentmodeid']] : $this->normalizeNullableString($bill['paymentmode'] ?? null),
				'deleted' => (int)$bill['deleted'],
			];
		}, $bills);
		usort($normalizedBills, static fn (array $a, array $b) => [$a['timestamp'], $a['what']] <=> [$b['timestamp'], $b['what']]);

		return [
			'name' => $projectInfo['name'],
			'currencyname' => $projectInfo['currencyname'],
			'members' => $members,
			'categories' => $categories,
			'paymentmodes' => $paymentModes,
			'currencies' => $currencies,
			'bills' => $normalizedBills,
		];
	}

	private function rgbArrayToHex(array $color): string {
		return sprintf('#%02x%02x%02x', $color['r'], $color['g'], $color['b']);
	}

	private function normalizeNullableString(?string $value): ?string {
		return $value === '' ? null : $value;
	}
}
