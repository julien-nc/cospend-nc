<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Cospend\UserMigration;

use OCA\Cospend\AppInfo\Application;
use OCA\Cospend\Db\ProjectMapper;
use OCA\Cospend\Service\LocalProjectService;
use OCP\Config\IUserConfig;
use OCP\IUser;
use OCP\IUserManager;
use OCP\UserMigration\IExportDestination;
use OCP\UserMigration\IImportSource;
use OCP\UserMigration\UserMigrationException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\BufferedOutput;

class UserMigratorTest extends TestCase {

	private const PROJECT_ID = 'migratorproj';
	private const SHARED_PROJECT_ID = 'migratorshared';
	private const SOURCE_USER = 'cospend-source';
	private const TARGET_USER = 'cospend-target';
	private const PROJECT_PATH = 'cospend/projects/' . self::PROJECT_ID . '.csv';
	private const SETTINGS_PATH = 'cospend/settings.json';

	private IUserManager $userManager;
	private IUserConfig $userConfig;
	private LocalProjectService $localProjectService;
	private ProjectMapper $projectMapper;
	private UserMigrator $userMigrator;
	private IUser $sourceUser;
	private IUser $targetUser;

	protected function setUp(): void {
		$c = (new Application())->getContainer();
		$this->userManager = $c->get(IUserManager::class);
		$this->userConfig = $c->get(IUserConfig::class);
		$this->localProjectService = $c->get(LocalProjectService::class);
		$this->projectMapper = $c->get(ProjectMapper::class);
		$this->userMigrator = $c->get(UserMigrator::class);

		$this->cleanUp();
		$this->sourceUser = $this->userManager->createUser(self::SOURCE_USER, 'T0T0T0');
		$this->targetUser = $this->userManager->createUser(self::TARGET_USER, 'T0T0T0');
	}

	protected function tearDown(): void {
		$this->cleanUp();
	}

	private function cleanUp(): void {
		// in case there was a failure and something was not deleted
		foreach ([self::SOURCE_USER, self::TARGET_USER] as $userId) {
			foreach ($this->projectMapper->getProjects($userId) as $project) {
				$this->localProjectService->deleteProject((string)$project->getId());
			}
			$this->userManager->get($userId)?->delete();
		}
	}

	/**
	 * @return array<string, string> content of the exported files by path
	 */
	private function export(): array {
		$files = [];
		$destination = $this->createStub(IExportDestination::class);
		$destination->method('addFileContents')
			->willReturnCallback(function (string $path, string $content) use (&$files): void {
				$files[$path] = $content;
			});
		$this->userMigrator->export($this->sourceUser, $destination, new BufferedOutput());
		return $files;
	}

	/**
	 * @param array<string, string> $files content of the files to import by path
	 * @return string command output
	 */
	private function import(array $files, ?int $version = 1): string {
		$source = $this->createStub(IImportSource::class);
		$source->method('getMigratorVersion')->willReturn($version);
		$source->method('pathExists')
			->willReturnCallback(static fn (string $path): bool => isset($files[$path]));
		$source->method('getFileContents')
			->willReturnCallback(static fn (string $path): string => $files[$path]);
		$source->method('getFolderListing')
			->willReturnCallback(static function (string $folderPath) use ($files): array {
				$paths = array_filter(array_keys($files), static fn (string $path): bool => str_starts_with($path, $folderPath));
				return array_values(array_map(static fn (string $path): string => substr($path, strlen($folderPath)), $paths));
			});
		$source->method('getFileAsStream')
			->willReturnCallback(static function (string $path) use ($files) {
				if ($files[$path] === 'unreadable') {
					throw new UserMigrationException('Cannot read ' . $path);
				}
				$stream = fopen('php://memory', 'r+');
				fwrite($stream, $files[$path]);
				rewind($stream);
				return $stream;
			});

		$output = new BufferedOutput();
		$this->userMigrator->import($this->targetUser, $source, $output);
		return $output->fetch();
	}

	public function testExportAndImportRoundTrip(): void {
		$this->localProjectService->createProject('Migrator proj', self::PROJECT_ID, null, self::SOURCE_USER);
		$alice = $this->localProjectService->createMember(self::PROJECT_ID, 'Alice', 1.0, true, '#112233');
		$bob = $this->localProjectService->createMember(self::PROJECT_ID, 'Bob', 2.0, true, '#445566');
		foreach (['Dinner' => 0, 'Trashed bill' => 1] as $what => $deleted) {
			$this->localProjectService->createBill(
				self::PROJECT_ID, null, $what, $alice['id'], $alice['id'] . ',' . $bob['id'],
				30.0, Application::FREQUENCY_NO, timestamp: 1705276800, deleted: $deleted,
			);
		}
		$this->userConfig->setValueString(self::SOURCE_USER, Application::APP_ID, 'outputDirectory', '/Exports', lazy: true);
		$this->userConfig->setValueString(self::SOURCE_USER, Application::APP_ID, 'emptySetting', '', lazy: true);

		$files = $this->export();

		$this->assertSame([self::PROJECT_PATH, self::SETTINGS_PATH], array_keys($files));
		$this->assertSame(['outputDirectory' => '/Exports'], json_decode($files[self::SETTINGS_PATH], true));

		// the target instance does not have this project yet
		$this->localProjectService->deleteProject(self::PROJECT_ID);
		$output = $this->import($files);

		$this->assertStringNotContainsString('Error', $output);
		$projects = $this->projectMapper->getProjects(self::TARGET_USER);
		$this->assertCount(1, $projects);
		$this->assertSame(self::PROJECT_ID, $projects[0]->getId());

		$members = array_column($this->localProjectService->getMembers(self::PROJECT_ID), null, 'name');
		$this->assertCount(2, $members);
		$this->assertEquals(1, $members['Alice']['weight']);
		$this->assertEquals(2, $members['Bob']['weight']);

		$bills = $this->localProjectService->getBills(self::PROJECT_ID, deleted: null)['bills'];
		$deletedByName = array_column($bills, 'deleted', 'what');
		ksort($deletedByName);
		$this->assertSame(['Dinner' => 0, 'Trashed bill' => 1], $deletedByName);
		foreach ($bills as $bill) {
			$this->assertSame($members['Alice']['id'], $bill['payer_id']);
			$this->assertEquals(30, $bill['amount']);
			$this->assertEqualsCanonicalizing(['Alice', 'Bob'], array_column($bill['owers'], 'name'));
		}

		$this->assertSame(
			'/Exports',
			$this->userConfig->getValueString(self::TARGET_USER, Application::APP_ID, 'outputDirectory', lazy: true)
		);
	}

	public function testExportOnlyContainsOwnProjects(): void {
		$this->localProjectService->createProject('Shared proj', self::SHARED_PROJECT_ID, null, self::TARGET_USER);
		$share = $this->localProjectService->createUserShare(self::SHARED_PROJECT_ID, self::SOURCE_USER, self::TARGET_USER);
		$this->assertArrayHasKey('id', $share);

		$this->assertSame([self::SETTINGS_PATH => '[]'], $this->export());
	}

	public function testExportFailureIsReported(): void {
		$this->localProjectService->createProject('Migrator proj', self::PROJECT_ID, null, self::SOURCE_USER);
		$previous = new \RuntimeException('disk full');
		$destination = $this->createStub(IExportDestination::class);
		$destination->method('addFileContents')->willThrowException($previous);

		try {
			$this->userMigrator->export($this->sourceUser, $destination, new BufferedOutput());
			$this->fail('The export should have failed');
		} catch (UserMigrationException $e) {
			$this->assertSame($previous, $e->getPrevious());
		}
	}

	public function testImportIsSkippedWithoutMigratorVersion(): void {
		$output = $this->import([
			self::PROJECT_PATH => "name,weight,active,color\nAlice,1,1,#112233\n",
			self::SETTINGS_PATH => '{"outputDirectory":"/Exports"}',
		], null);

		$this->assertStringContainsString('skipping import', $output);
		$this->assertSame([], $this->projectMapper->getProjects(self::TARGET_USER));
		$this->assertSame([], $this->userConfig->getKeys(self::TARGET_USER, Application::APP_ID));
	}

	public function testImportContinuesAfterAnUnreadableProject(): void {
		$output = $this->import([
			'cospend/projects/broken.csv' => 'unreadable',
			self::PROJECT_PATH => "name,weight,active,color\nAlice,1,1,#112233\n",
			self::SETTINGS_PATH => '{"outputDirectory":"/Exports"}',
		]);

		$this->assertStringContainsString('Error when importing Cospend project in broken.csv', $output);
		$projects = $this->projectMapper->getProjects(self::TARGET_USER);
		$this->assertCount(1, $projects);
		$this->assertSame(self::PROJECT_ID, $projects[0]->getId());
		$this->assertSame(
			'/Exports',
			$this->userConfig->getValueString(self::TARGET_USER, Application::APP_ID, 'outputDirectory', lazy: true)
		);
	}

	public function testImportWithoutSettings(): void {
		$this->import([self::PROJECT_PATH => "name,weight,active,color\nAlice,1,1,#112233\n"]);

		$this->assertCount(1, $this->projectMapper->getProjects(self::TARGET_USER));
		$this->assertSame([], $this->userConfig->getKeys(self::TARGET_USER, Application::APP_ID));
	}

	public function testImportIgnoresInvalidSettings(): void {
		$this->import([self::SETTINGS_PATH => 'not json']);

		$this->assertSame([], $this->userConfig->getKeys(self::TARGET_USER, Application::APP_ID));
	}
}
