<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Cospend\Search;

use OCA\Cospend\Db\BillMapper;
use OCA\Cospend\Service\LocalProjectService;
use OCP\App\IAppManager;
use OCP\IDateTimeFormatter;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\Search\ISearchQuery;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
class CospendSearchBillProviderTest extends TestCase {

	private CospendSearchBillProvider $provider;
	private LocalProjectService&MockObject $projectService;
	private BillMapper&MockObject $billMapper;
	private IUser&MockObject $user;

	protected function setUp(): void {
		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('isEnabledForUser')->willReturn(true);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('linkToRouteAbsolute')
			->willReturnCallback(static fn (string $route, array $params = []) => $route . '#' . ($params['billId'] ?? ''));
		$this->projectService = $this->createMock(LocalProjectService::class);
		$this->billMapper = $this->createMock(BillMapper::class);
		$this->user = $this->createMock(IUser::class);
		$this->user->method('getUID')->willReturn('test');

		$this->provider = new CospendSearchBillProvider(
			$appManager,
			$l10n,
			$urlGenerator,
			$this->createMock(IDateTimeFormatter::class),
			$this->projectService,
			$this->billMapper,
		);
	}

	public function testResultsOfAllProjectsAreSortedByTimestampDescending(): void {
		$this->projectService->method('getLocalProjects')->willReturn([
			['id' => 'p1', 'name' => 'Project 1'],
			['id' => 'p2', 'name' => 'Project 2'],
		]);
		$billsByProject = [
			'p1' => [$this->bill('p1', 1, 100), $this->bill('p1', 3, 300)],
			'p2' => [$this->bill('p2', 2, 200), $this->bill('p2', 4, 300)],
		];
		$this->billMapper->method('searchBills')
			->willReturnCallback(static fn (string $projectId) => $billsByProject[$projectId]);

		$entries = $this->search();

		// bills 3 and 4 share a timestamp and keep the order of the projects
		$this->assertSame(
			['cospend.page.indexBill#3', 'cospend.page.indexBill#4', 'cospend.page.indexBill#2', 'cospend.page.indexBill#1'],
			array_column($entries, 'resourceUrl'),
		);
	}

	public function testSearchWithoutProjectsReturnsNoResults(): void {
		$this->projectService->method('getLocalProjects')->willReturn([]);
		$this->billMapper->expects($this->never())->method('searchBills');

		$this->assertSame([], $this->search());
	}

	public function testLongMultibyteTitleIsTruncatedByCharacters(): void {
		$this->projectService->method('getLocalProjects')->willReturn([['id' => 'p1', 'name' => 'Project 1']]);
		// with a byte based truncation, the 24th byte falls in the middle of a "ü"
		$what = 'a' . str_repeat('ü', 29);
		$this->billMapper->method('searchBills')->willReturn([$this->bill('p1', 1, 100, $what)]);

		$title = $this->search()[0]['title'];

		$this->assertTrue(mb_check_encoding($title, 'UTF-8'));
		$this->assertStringStartsWith('a' . str_repeat('ü', 23) . '… (', $title);
	}

	public function testShortTitleIsNotTruncated(): void {
		$this->projectService->method('getLocalProjects')->willReturn([['id' => 'p1', 'name' => 'Project 1']]);
		$this->billMapper->method('searchBills')->willReturn([$this->bill('p1', 1, 100, 'Grüße')]);

		$this->assertStringStartsWith('Grüße (', $this->search()[0]['title']);
	}

	private function search(): array {
		$query = $this->createMock(ISearchQuery::class);
		$query->method('getLimit')->willReturn(10);
		$query->method('getTerm')->willReturn('term');
		$query->method('getCursor')->willReturn(null);

		$result = $this->provider->search($this->user, $query)->jsonSerialize();
		return array_map(static fn ($entry) => $entry->jsonSerialize(), $result['entries']);
	}

	private function bill(string $projectId, int $id, int $timestamp, string $what = 'Dinner'): array {
		return [
			'projectId' => $projectId,
			'id' => $id,
			'what' => $what,
			'amount' => 10.0,
			'timestamp' => $timestamp,
			'payer_user_id' => null,
			'payer_name' => 'Alice',
		];
	}
}
