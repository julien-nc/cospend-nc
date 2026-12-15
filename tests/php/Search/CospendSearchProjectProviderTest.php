<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Cospend\Search;

use OCA\Cospend\Service\LocalProjectService;
use OCP\App\IAppManager;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Search\ISearchQuery;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
class CospendSearchProjectProviderTest extends TestCase {

	private CospendSearchProjectProvider $provider;
	private IAppManager&MockObject $appManager;
	private LocalProjectService&MockObject $projectService;
	private IUserManager&MockObject $userManager;
	private IUser&MockObject $user;

	protected function setUp(): void {
		$this->appManager = $this->createMock(IAppManager::class);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $params = []) => vsprintf($text, $params));
		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('linkToRouteAbsolute')
			->willReturnCallback(static fn (string $route, array $params = []) => $route . '#' . ($params['projectId'] ?? ''));
		$this->projectService = $this->createMock(LocalProjectService::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->user = $this->createMock(IUser::class);
		$this->user->method('getUID')->willReturn('test');

		$this->provider = new CospendSearchProjectProvider(
			$this->appManager,
			$l10n,
			$urlGenerator,
			$this->projectService,
			$this->userManager,
		);
	}

	public static function matchingTermProvider(): array {
		return [
			'same case' => ['Holidays', 'Holidays'],
			'ASCII, different case' => ['Holidays', 'hOLI'],
			'uppercase umlaut in the name' => ['Ärzte-WG', 'ärzte'],
			'uppercase umlaut in the term' => ['Grüße', 'GRÜ'],
			'accent' => ['École', 'école'],
			'cyrillic' => ['Поездка', 'поездка'],
			'part of the name' => ['Trip to Österreich', 'österr'],
		];
	}

	#[DataProvider(methodName: 'matchingTermProvider')]
	public function testSearchIgnoresCase(string $projectName, string $term): void {
		$this->enableApp();
		$this->projectService->method('getLocalProjects')->with('test')->willReturn([
			$this->project('other', 'Something else'),
			$this->project('p1', $projectName),
		]);

		$this->assertSame([$projectName], array_column($this->search($term)['entries'], 'title'));
	}

	public function testSearchWithoutMatchReturnsNoResults(): void {
		$this->enableApp();
		$this->projectService->method('getLocalProjects')->willReturn([$this->project('p1', 'Holidays')]);

		$this->assertSame([], $this->search('dinner')['entries']);
	}

	public function testSearchReturnsNothingIfAppIsDisabledForUser(): void {
		$this->appManager->method('isEnabledForUser')->willReturn(false);
		$this->projectService->expects($this->never())->method('getLocalProjects');

		$this->assertSame([], $this->search('holidays')['entries']);
	}

	public function testResultsArePaginated(): void {
		$this->enableApp();
		$this->projectService->method('getLocalProjects')->willReturn([
			$this->project('p1', 'Trip 1'),
			$this->project('other', 'Something else'),
			$this->project('p2', 'Trip 2'),
			$this->project('p3', 'Trip 3'),
		]);

		$firstPage = $this->search('trip', 2);
		$this->assertSame(['Trip 1', 'Trip 2'], array_column($firstPage['entries'], 'title'));
		$this->assertSame(2, $firstPage['cursor']);

		$secondPage = $this->search('trip', 2, $firstPage['cursor']);
		$this->assertSame(['Trip 3'], array_column($secondPage['entries'], 'title'));
	}

	public function testEntryShowsOwnerAndLinksToProject(): void {
		$this->enableApp();
		$this->projectService->method('getLocalProjects')->willReturn([$this->project('p1', 'Trip')]);
		$owner = $this->createMock(IUser::class);
		$owner->method('getDisplayName')->willReturn('Alice');
		$this->userManager->method('get')->with('owner')->willReturn($owner);

		$entry = $this->search('trip')['entries'][0];

		$this->assertSame('Owned by Alice', $entry['subline']);
		$this->assertSame('cospend.page.indexProject#p1', $entry['resourceUrl']);
	}

	public function testSublineIsEmptyIfOwnerDoesNotExist(): void {
		$this->enableApp();
		$this->projectService->method('getLocalProjects')->willReturn([$this->project('p1', 'Trip')]);
		$this->userManager->method('get')->willReturn(null);

		$this->assertSame('', $this->search('trip')['entries'][0]['subline']);
	}

	private function enableApp(): void {
		$this->appManager->method('isEnabledForUser')->willReturn(true);
	}

	private function search(string $term, int $limit = 10, ?int $cursor = null): array {
		$query = $this->createMock(ISearchQuery::class);
		$query->method('getLimit')->willReturn($limit);
		$query->method('getTerm')->willReturn($term);
		$query->method('getCursor')->willReturn($cursor);

		$result = $this->provider->search($this->user, $query)->jsonSerialize();
		$result['entries'] = array_map(static fn ($entry) => $entry->jsonSerialize(), $result['entries']);
		return $result;
	}

	private function project(string $id, string $name): array {
		return ['id' => $id, 'name' => $name, 'userid' => 'owner'];
	}
}
