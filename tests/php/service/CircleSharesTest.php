<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Cospend\Service;

use OCA\Circles\CirclesManager;
use OCA\Circles\Exceptions\CircleNotFoundException;
use OCA\Cospend\AppInfo\Application;
use OCA\Cospend\Db\Share;
use OCA\Cospend\Db\ShareMapper;
use OCP\App\IAppManager;
use OCP\AppFramework\QueryException;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
class CircleSharesTest extends TestCase {

	private const PROJECT_ID = 'circleshares';

	private LocalProjectService $projectService;
	private ShareMapper $shareMapper;
	/** Stands in for the manager of the circles app and counts the open super sessions */
	private object $circlesManager;

	protected function setUp(): void {
		if (class_exists(CirclesManager::class)) {
			$this->markTestSkipped('The circles app is installed, its manager can not be replaced');
		}
		if (!class_exists(CircleNotFoundException::class)) {
			class_alias(get_class(new class extends \Exception {
			}), CircleNotFoundException::class);
		}

		$container = (new Application())->getContainer();
		$this->shareMapper = $container->get(ShareMapper::class);
		// work on a copy to keep the app manager of the shared service
		$this->projectService = clone $container->get(LocalProjectService::class);
		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('isEnabledForUser')->willReturn(true);
		(new \ReflectionProperty(LocalProjectService::class, 'appManager'))->setValue($this->projectService, $appManager);

		$this->circlesManager = new class {
			public int $openSessions = 0;
			/** @var array<string, string> */
			public array $circleNames = [];
			public ?\Exception $error = null;

			public function startSuperSession(): void {
				$this->openSessions++;
			}

			public function stopSession(): void {
				$this->openSessions--;
			}

			public function getCircle(string $circleId): object {
				if ($this->error !== null) {
					throw $this->error;
				}
				if (!isset($this->circleNames[$circleId])) {
					throw new CircleNotFoundException('Circle not found');
				}
				return new class($this->circleNames[$circleId]) {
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
		\OC::$server->registerService(CirclesManager::class, fn () => $this->circlesManager);

		$this->deleteTestProject();
		$this->projectService->createProject('Circle shares', self::PROJECT_ID, null, 'owner');
	}

	protected function tearDown(): void {
		if (!isset($this->circlesManager)) {
			return;
		}
		$this->deleteTestProject();
		// services can't be unregistered, so make it unavailable again
		\OC::$server->registerService(CirclesManager::class, static function (): never {
			throw new QueryException('The circles app is not installed');
		});
	}

	public function testShareOfDeletedCircleIsRemoved(): void {
		$this->circlesManager->circleNames = ['friends' => 'Friends'];
		// the deleted circle comes first, the remaining shares must still be returned
		$this->createCircleShare('deleted');
		$this->createCircleShare('friends');

		$shares = $this->projectService->getProjectInfo(self::PROJECT_ID)['shares'];

		$this->assertCount(1, $shares);
		$this->assertSame('friends', $shares[0]['circleid']);
		$this->assertSame('Friends', $shares[0]['name']);
		$this->assertSame(['friends'], $this->getStoredCircleIds());
		$this->assertSame(0, $this->circlesManager->openSessions);
	}

	public function testSharesAreKeptOnOtherErrors(): void {
		$this->createCircleShare('friends');
		$this->circlesManager->error = new \RuntimeException('Circles is broken');

		try {
			$this->projectService->getProjectInfo(self::PROJECT_ID);
			$this->fail('The exception should not be swallowed');
		} catch (\RuntimeException $e) {
			$this->assertSame('Circles is broken', $e->getMessage());
		}

		$this->assertSame(['friends'], $this->getStoredCircleIds());
		$this->assertSame(0, $this->circlesManager->openSessions);
	}

	private function createCircleShare(string $circleId): void {
		$share = new Share();
		$share->setProjectId(self::PROJECT_ID);
		$share->setUserId($circleId);
		$share->setType(Share::TYPE_CIRCLE);
		$share->setAccessLevel(Application::ACCESS_LEVEL_PARTICIPANT);
		$this->shareMapper->insert($share);
	}

	/**
	 * @return list<string>
	 */
	private function getStoredCircleIds(): array {
		$shares = $this->shareMapper->getSharesOfProject(self::PROJECT_ID, Share::TYPE_CIRCLE);
		return array_values(array_map(static fn (Share $share) => $share->getUserId(), $shares));
	}

	private function deleteTestProject(): void {
		try {
			$this->projectService->deleteProject(self::PROJECT_ID);
		} catch (\Throwable) {
			// the project does not exist
		}
	}
}
