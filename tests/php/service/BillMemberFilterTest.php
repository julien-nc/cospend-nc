<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Cospend\Service;

use OCA\Cospend\AppInfo\Application;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;

/**
 * Test the member filter of the bill list: bills a member paid
 * or is among the owers of
 */
class BillMemberFilterTest extends TestCase {

	private const PROJECT_ID = 'memberfilterproj';

	private LocalProjectService $localProjectService;

	public static function setUpBeforeClass(): void {
		$app = new Application();
		$c = $app->getContainer();
		$userManager = $c->get(IUserManager::class);
		$user = $userManager->get('test');
		if ($user !== null) {
			$user->delete();
		}
		$userManager->createUser('test', 'T0T0T0');
	}

	public static function tearDownAfterClass(): void {
		$app = new Application();
		$c = $app->getContainer();
		$user = $c->get(IUserManager::class)->get('test');
		$user?->delete();
	}

	protected function setUp(): void {
		$app = new Application();
		$c = $app->getContainer();
		$this->localProjectService = $c->get(LocalProjectService::class);
		$this->deleteTestProject();
	}

	protected function tearDown(): void {
		$this->deleteTestProject();
	}

	private function deleteTestProject(): void {
		try {
			$this->localProjectService->deleteProject(self::PROJECT_ID);
		} catch (\Throwable) {
		}
	}

	private function getBills(?int $payerId = null, ?int $memberId = null): array {
		return $this->localProjectService->getBills(
			self::PROJECT_ID, null, 0, null, true,
			$payerId, null, null, null, null, 0, $memberId,
		);
	}

	private function assertBillIds(array $result, array $expectedIds): void {
		$ids = array_map(static fn (array $b) => $b['id'], $result['bills']);
		sort($ids);
		$expected = array_values($expectedIds);
		sort($expected);
		self::assertSame($expected, $ids);
		self::assertSame(count($expectedIds), $result['nb_bills']);
	}

	public function testFilterNullReturnsAllBills(): void {
		[$aId, $bId, $billIds] = $this->createFixture();

		$result = $this->getBills(null, null);
		$this->assertBillIds($result, $billIds);
	}

	public function testFilterMemberPaidOrOwed(): void {
		[$aId, $bId, $billIds] = $this->createFixture();
		// bill1: paid by A, owed by A and B -> involves A
		// bill2: paid by B, owed by B -> does not involve A
		// bill3: paid by A, owed by B -> involves A
		// bill4: paid by B, owed by A -> involves A
		$result = $this->getBills(null, $aId);
		$this->assertBillIds($result, [$billIds['bill1'], $billIds['bill3'], $billIds['bill4']]);
	}

	public function testFilterMemberInvolvedAsOwerOnly(): void {
		[$aId, $bId, $billIds] = $this->createFixture();
		// bill3 is paid by A but B is among the owers, it must be included
		$result = $this->getBills(null, $bId);
		$this->assertBillIds($result, $billIds);
	}

	public function testFilterMemberCombinedWithPayerFilter(): void {
		[$aId, $bId, $billIds] = $this->createFixture();
		// B pays and A is among the owers: only bill4
		$result = $this->getBills($bId, $aId);
		$this->assertBillIds($result, [$billIds['bill4']]);
	}

	/**
	 * @return array{0: int, 1: int, 2: array<string, int>}
	 */
	private function createFixture(): array {
		$this->localProjectService->createProject('Member filter proj', self::PROJECT_ID, null, 'test');
		$a = $this->localProjectService->createMember(self::PROJECT_ID, 'alice');
		$b = $this->localProjectService->createMember(self::PROJECT_ID, 'bob');
		$aId = (int)$a['id'];
		$bId = (int)$b['id'];

		$billIds['bill1'] = $this->localProjectService->createBill(
			self::PROJECT_ID, '2026-01-01', 'bill1', $aId, $aId . ',' . $bId, 10.0, 'n'
		);
		$billIds['bill2'] = $this->localProjectService->createBill(
			self::PROJECT_ID, '2026-01-02', 'bill2', $bId, (string)$bId, 20.0, 'n'
		);
		$billIds['bill3'] = $this->localProjectService->createBill(
			self::PROJECT_ID, '2026-01-03', 'bill3', $aId, (string)$bId, 30.0, 'n'
		);
		$billIds['bill4'] = $this->localProjectService->createBill(
			self::PROJECT_ID, '2026-01-04', 'bill4', $bId, (string)$aId, 40.0, 'n'
		);
		return [$aId, $bId, $billIds];
	}
}
