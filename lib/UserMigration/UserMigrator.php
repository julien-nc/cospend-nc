<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Cospend\UserMigration;

use OCA\Cospend\AppInfo\Application;
use OCA\Cospend\Db\Project;
use OCA\Cospend\Db\ProjectMapper;
use OCA\Cospend\Service\CospendService;
use OCA\Cospend\Service\LocalProjectService;
use OCP\Config\IUserConfig;
use OCP\DB\Exception;
use OCP\IL10N;
use OCP\IUser;
use OCP\PreConditionNotMetException;
use OCP\UserMigration\IExportDestination;
use OCP\UserMigration\IImportSource;
use OCP\UserMigration\IMigrator;
use OCP\UserMigration\ISizeEstimationMigrator;
use OCP\UserMigration\TMigratorBasicVersionHandling;
use OCP\UserMigration\UserMigrationException;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

class UserMigrator implements IMigrator, ISizeEstimationMigrator {
	use TMigratorBasicVersionHandling;

	private const PATH_ROOT = Application::APP_ID;
	private const PROJECTS_PATH = self::PATH_ROOT . '/projects';
	private const SETTINGS_PATH = self::PATH_ROOT . '/settings.json';

	public function __construct(
		private LocalProjectService $localProjectService,
		private ProjectMapper $projectMapper,
		private CospendService $cospendService,
		private IUserConfig $userConfig,
		private IL10N $l10n,
	) {
	}

	/**
	 * Returns an estimate of the exported data size in KiB.
	 * Should be fast, favor performance over accuracy.
	 *
	 * @since 25.0.0
	 */
	public function getEstimatedExportSize(IUser $user): int {
		// TODO: nbProj * 1 MiB
		$size = 100; // 100KiB for user data JSON
		return $size;
	}

	/**
	 * Export user data
	 *
	 * @param IUser $user
	 * @param IExportDestination $exportDestination
	 * @param OutputInterface $output
	 * @throws UserMigrationException
	 * @throws Exception
	 * @since 24.0.0
	 */
	public function export(IUser $user, IExportDestination $exportDestination, OutputInterface $output): void {
		$output->writeln('Exporting Cospend projects in ' . self::PROJECTS_PATH . '…');
		$userId = $user->getUID();
		$projects = $this->projectMapper->getProjects($userId);
		foreach ($projects as $project) {
			try {
				$projectId = (string)$project->getId();
				$exportFilePath = self::PROJECTS_PATH . '/' . $projectId . '.csv';
				$content = '';
				$projectInfo = $this->localProjectService->getProjectInfoWithAccessLevel($projectId, $userId);
				// include trashed bills so a migration round-trip does not lose them
				$bills = $this->localProjectService->getBills($projectId, deleted: null);
				foreach ($this->cospendService->getJsonProject($projectInfo, $bills['bills'] ?? []) as $chunk) {
					$content .= $chunk;
				}
				$exportDestination->addFileContents($exportFilePath, $content);
			} catch (Throwable $e) {
				throw new UserMigrationException('Could not export Cospend projects', 0, $e);
			}
		}

		// settings
		$userSettings = [];
		foreach ($this->userConfig->getKeys($userId, Application::APP_ID) as $key) {
			$value = $this->userConfig->getValueString($userId, Application::APP_ID, $key, lazy: true);
			if ($value !== '') {
				$userSettings[$key] = $value;
			}
		}
		$exportDestination->addFileContents(self::SETTINGS_PATH, json_encode($userSettings));
	}

	/**
	 * Import user data
	 *
	 * @param IUser $user
	 * @param IImportSource $importSource
	 * @param OutputInterface $output
	 * @throws UserMigrationException
	 * @throws PreConditionNotMetException
	 * @since 24.0.0
	 */
	public function import(IUser $user, IImportSource $importSource, OutputInterface $output): void {
		if ($importSource->getMigratorVersion($this->getId()) === null) {
			$output->writeln('No version for ' . static::class . ', skipping import…');
			return;
		}

		$output->writeln('Importing Cospend projects from ' . self::PROJECTS_PATH . '…');
		// no idea why this does not work
		// zip->locateName($path) works with the trashbin app but not here
		/*
		if (!$importSource->pathExists(self::PATH_ROOT)) {
			$output->writeln('No Cospend directory, skipping import…');
			return;
		}
		if (!$importSource->pathExists(self::PROJECTS_PATH)) {
			$output->writeln('No "projects" directory for Cospend, skipping import…');
			return;
		}
		*/

		$userId = $user->getUID();
		$fileList = $importSource->getFolderListing(self::PROJECTS_PATH . '/');
		foreach ($fileList as $fileName) {
			try {
				$handler = $importSource->getFileAsStream(self::PROJECTS_PATH . '/' . $fileName);
				$projectName = preg_replace('/\.csv$/', '', $fileName);
				$this->cospendService->importCsvProjectAtomicWrapper($handler, $userId, $projectName);
			} catch (Throwable $e) {
				// throw new UserMigrationException('Could not import Cospend project in ' . $fileName, 0, $e);
				$output->writeln('Error when importing Cospend project in ' . $fileName);
			}
		}

		// settings
		if ($importSource->pathExists(self::SETTINGS_PATH)) {
			$settingsFileContent = $importSource->getFileContents(self::SETTINGS_PATH);
			$settings = json_decode($settingsFileContent, true);
			if ($settings !== false && is_array($settings)) {
				foreach ($settings as $key => $value) {
					$this->userConfig->setValueString($userId, Application::APP_ID, $key, (string)$value, lazy: true);
				}
			}
		}
	}

	/**
	 * Returns the unique ID
	 *
	 * @since 24.0.0
	 */
	public function getId(): string {
		return Application::APP_ID;
	}

	/**
	 * Returns the display name
	 *
	 * @since 24.0.0
	 */
	public function getDisplayName(): string {
		return $this->l10n->t('Cospend');
	}

	/**
	 * Returns the description
	 *
	 * @since 24.0.0
	 */
	public function getDescription(): string {
		return $this->l10n->t('Cospend projects and user settings');
	}
}
