<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Cospend\Activity;

use OCA\Circles\CirclesManager;
use OCA\Circles\Exceptions\CircleNotFoundException;
use OCA\Cospend\AppInfo\Application;
use OCA\Cospend\Service\LocalProjectService;
use OCP\Activity\Exceptions\UnknownActivityException;
use OCP\Activity\IEvent;
use OCP\App\IAppManager;
use OCP\AppFramework\QueryException;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
class CospendProviderTest extends TestCase {

	private CospendProvider $provider;
	private IUserManager&MockObject $userManager;
	private IGroupManager&MockObject $groupManager;
	private IAppManager&MockObject $appManager;

	protected function setUp(): void {
		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('linkToRouteAbsolute')->willReturnArgument(0);
		$activityManager = $this->createMock(ActivityManager::class);
		$activityManager->method('getActivityFormat')->willReturn('{user} has shared {project} with {who}');
		$this->userManager = $this->createMock(IUserManager::class);
		$this->groupManager = $this->createMock(IGroupManager::class);
		$this->appManager = $this->createMock(IAppManager::class);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $params = []) => vsprintf($text, $params));
		$projectService = $this->createMock(LocalProjectService::class);
		$projectService->method('getProjectNames')->willReturn(['p1' => 'Project 1']);

		$this->provider = new CospendProvider(
			$urlGenerator,
			$activityManager,
			$this->userManager,
			$this->groupManager,
			$this->appManager,
			$l10n,
			$projectService,
			'viewer',
		);
	}

	public function testActivityOfOtherAppIsRejected(): void {
		$event = $this->createMock(IEvent::class);
		$event->method('getApp')->willReturn('files');

		$this->expectException(UnknownActivityException::class);
		$this->provider->parse('en', $event);
	}

	public function testShareWithExistingUser(): void {
		$this->mockUsers(['alice' => 'Alice', 'bob' => 'Bob']);

		$this->assertWho(
			['type' => 'user', 'id' => 'bob', 'name' => 'Bob'],
			Application::SHARE_TYPE_USER, 'bob',
		);
	}

	public function testShareWithDeletedUser(): void {
		$this->mockUsers(['alice' => 'Alice']);

		$this->assertWho(
			['type' => 'user', 'id' => '0', 'name' => 'Deleted user (bob)'],
			Application::SHARE_TYPE_USER, 'bob',
		);
	}

	public function testShareWithExistingGroup(): void {
		$this->mockUsers(['alice' => 'Alice']);
		$group = $this->createMock(IGroup::class);
		$group->method('getDisplayName')->willReturn('Team');
		$this->groupManager->method('get')->with('team')->willReturn($group);

		$this->assertWho(
			['type' => 'highlight', 'id' => 'team', 'name' => 'Team'],
			Application::SHARE_TYPE_GROUP, 'team',
		);
	}

	public function testShareWithDeletedGroup(): void {
		$this->mockUsers(['alice' => 'Alice']);
		$this->groupManager->method('get')->willReturn(null);

		$this->assertWho(
			['type' => 'highlight', 'id' => 'team', 'name' => 'Deleted group (team)'],
			Application::SHARE_TYPE_GROUP, 'team',
		);
	}

	public function testShareWithCircleIfCirclesAppIsDisabled(): void {
		$this->mockUsers(['alice' => 'Alice']);
		$this->appManager->method('isEnabledForUser')->with('circles')->willReturn(false);

		$this->assertWho(
			['type' => 'highlight', 'id' => 'circle1', 'name' => 'circle circle1'],
			Application::SHARE_TYPE_CIRCLE, 'circle1',
		);
	}

	public function testShareWithExistingCircle(): void {
		$this->assertCircle('Friends', 'circle Friends');
	}

	public function testShareWithDeletedCircle(): void {
		$this->assertCircle(null, 'Deleted circle (circle1)');
	}

	/**
	 * Parse a share with a circle and check that the super session is closed again
	 *
	 * @param string|null $circleName null if the circle does not exist
	 */
	private function assertCircle(?string $circleName, string $expectedName): void {
		if (class_exists(CirclesManager::class)) {
			$this->markTestSkipped('The circles app is installed, its manager can not be replaced');
		}
		if (!class_exists(CircleNotFoundException::class)) {
			class_alias(get_class(new class extends \Exception {
			}), CircleNotFoundException::class);
		}
		$circlesManager = new class($circleName) {
			public int $openSessions = 0;

			public function __construct(
				private ?string $circleName,
			) {
			}

			public function startSuperSession(): void {
				$this->openSessions++;
			}

			public function stopSession(): void {
				$this->openSessions--;
			}

			public function getCircle(string $circleId): object {
				if ($this->circleName === null) {
					throw new CircleNotFoundException();
				}
				return new class($this->circleName) {
					public function __construct(
						private string $name,
					) {
					}

					public function getDisplayName(): string {
						return $this->name;
					}
				};
			}
		};
		$this->mockUsers(['alice' => 'Alice']);
		$this->appManager->method('isEnabledForUser')->with('circles')->willReturn(true);

		\OC::$server->registerService(CirclesManager::class, static fn () => $circlesManager);
		try {
			$this->assertWho(
				['type' => 'highlight', 'id' => 'circle1', 'name' => $expectedName],
				Application::SHARE_TYPE_CIRCLE, 'circle1',
			);
		} finally {
			// services can't be unregistered, so make it unavailable again
			\OC::$server->registerService(CirclesManager::class, static function (): never {
				throw new QueryException('The circles app is not installed');
			});
		}
		$this->assertSame(0, $circlesManager->openSessions);
	}

	private function assertWho(array $expected, string $shareType, string $who): void {
		$event = $this->createMock(IEvent::class);
		$event->method('getApp')->willReturn(Application::APP_ID);
		$event->method('getAuthor')->willReturn('alice');
		$event->method('getSubject')->willReturn(ActivityManager::SUBJECT_PROJECT_SHARE);
		$event->method('getObjectType')->willReturn(ActivityManager::COSPEND_OBJECT_PROJECT);
		$event->method('getObjectName')->willReturn('p1');
		$event->method('getSubjectParameters')->willReturn([
			'project' => ['id' => 'p1', 'name' => 'Project 1'],
			'who' => $who,
			'type' => $shareType,
		]);
		$event->expects($this->once())->method('setParsedSubject')
			->with('Alice has shared Project 1 with ' . $expected['name']);
		$event->expects($this->once())->method('setRichSubject')
			->with(
				'{user} has shared {project} with {who}',
				$this->callback(function (array $params) use ($expected): bool {
					$this->assertSame($expected, $params['who']);
					return true;
				}),
			);

		$this->provider->parse('en', $event);
	}

	/**
	 * @param array<string, string> $displayNames display names by user ID
	 */
	private function mockUsers(array $displayNames): void {
		$this->userManager->method('get')->willReturnCallback(function (string $userId) use ($displayNames): ?IUser {
			if (!isset($displayNames[$userId])) {
				return null;
			}
			$user = $this->createMock(IUser::class);
			$user->method('getDisplayName')->willReturn($displayNames[$userId]);
			return $user;
		});
	}
}
