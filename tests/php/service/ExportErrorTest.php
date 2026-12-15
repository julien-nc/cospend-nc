<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Cospend\Service;

use OCA\Cospend\Db\InvitationMapper;
use OCA\Cospend\Db\ProjectMapper;
use OCP\Config\IUserConfig;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\IUserFolder;
use OCP\Files\NotPermittedException;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IUserManager;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

/**
 * Error cases of the CSV exports, the target folder is mocked
 */
class ExportErrorTest extends TestCase {

	private const USER_ID = 'alice';
	private const PROJECT_ID = 'exporterror';
	private const OUTPUT_DIRECTORY = '/Exports';
	private const FILE_NAMES = [
		'project' => self::PROJECT_ID . '.csv',
		'settlement' => self::PROJECT_ID . '-settlement.csv',
		'statistics' => self::PROJECT_ID . '-stats.csv',
	];

	private IUserFolder&Stub $userFolder;
	private CospendService $cospendService;

	protected function setUp(): void {
		$this->userFolder = $this->createStub(IUserFolder::class);
		$root = $this->createStub(IRootFolder::class);
		$root->method('getUserFolder')->willReturn($this->userFolder);
		$userConfig = $this->createStub(IUserConfig::class);
		$userConfig->method('getValueString')->willReturn(self::OUTPUT_DIRECTORY);
		$l10n = $this->createStub(IL10N::class);
		$l10n->method('t')->willReturnCallback(
			static fn (string $text, array $parameters = []): string => vsprintf($text, $parameters)
		);

		$this->cospendService = new CospendService(
			$this->createStub(LocalProjectService::class),
			$this->createStub(InvitationMapper::class),
			$this->createStub(ProjectMapper::class),
			$root,
			$l10n,
			$this->createStub(IUserManager::class),
			$this->createStub(IUserSession::class),
			$this->createStub(IDBConnection::class),
			$userConfig,
		);
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function exportProvider(): array {
		return [
			'project' => ['project'],
			'settlement' => ['settlement'],
			'statistics' => ['statistics'],
		];
	}

	private function export(string $type): array {
		return match ($type) {
			'project' => $this->cospendService->exportCsvProject(
				self::PROJECT_ID, self::USER_ID,
				['members' => [], 'categories' => [], 'paymentmodes' => [], 'currencies' => []], [],
			),
			'settlement' => $this->cospendService->exportCsvSettlement(self::PROJECT_ID, self::USER_ID, ['transactions' => []], []),
			'statistics' => $this->cospendService->exportCsvStatistics(self::PROJECT_ID, self::USER_ID, ['stats' => []]),
		};
	}

	private function useOutputFolder(bool $creatable = true): Folder&MockObject {
		$folder = $this->createMock(Folder::class);
		$folder->method('isCreatable')->willReturn($creatable);
		$this->userFolder->method('nodeExists')->willReturn(true);
		$this->userFolder->method('get')->willReturn($folder);
		return $folder;
	}

	#[DataProvider('exportProvider')]
	public function testOutputDirectoryIsAFile(string $type): void {
		$this->userFolder->method('nodeExists')->willReturn(true);
		$this->userFolder->method('get')->willReturn($this->createStub(File::class));

		$this->assertSame(['message' => '/Exports is not a folder'], $this->export($type));
	}

	#[DataProvider('exportProvider')]
	public function testOutputDirectoryIsNotWritable(string $type): void {
		$folder = $this->useOutputFolder(false);
		$folder->expects($this->never())->method('newFile');

		$this->assertSame(['message' => '/Exports is not writeable'], $this->export($type));
	}

	#[DataProvider('exportProvider')]
	public function testOutputDirectoryIsMissingAfterCreation(string $type): void {
		$this->userFolder->method('nodeExists')->willReturn(false);

		$this->assertSame(['message' => 'Impossible to create /Exports'], $this->export($type));
	}

	#[DataProvider('exportProvider')]
	public function testOutputDirectoryCannotBeCreated(string $type): void {
		$this->userFolder->method('nodeExists')->willReturn(false);
		$this->userFolder->method('newFolder')->willThrowException(new NotPermittedException('read-only storage'));

		$this->expectException(NotPermittedException::class);
		$this->export($type);
	}

	#[DataProvider('exportProvider')]
	public function testPreviousExportCannotBeDeleted(string $type): void {
		$fileName = self::FILE_NAMES[$type];
		$previousExport = $this->createStub(File::class);
		$previousExport->method('delete')->willThrowException(new NotPermittedException('locked file'));
		$folder = $this->useOutputFolder();
		$folder->method('nodeExists')->willReturnMap([[$fileName, true]]);
		$folder->method('get')->willReturnMap([[$fileName, $previousExport]]);
		$folder->expects($this->never())->method('newFile');

		$this->expectException(NotPermittedException::class);
		$this->export($type);
	}

	#[DataProvider('exportProvider')]
	public function testPreviousExportIsReplaced(string $type): void {
		$fileName = self::FILE_NAMES[$type];
		$previousExport = $this->createMock(File::class);
		$previousExport->expects($this->once())->method('delete');
		$newExport = $this->createStub(File::class);
		$newExport->method('fopen')->willReturn(fopen('php://memory', 'w'));
		$folder = $this->useOutputFolder();
		$folder->method('nodeExists')->willReturnMap([[$fileName, true]]);
		$folder->method('get')->willReturnMap([[$fileName, $previousExport]]);
		$folder->expects($this->once())->method('newFile')->with($fileName)->willReturn($newExport);

		$this->assertSame(['path' => '/Exports/' . $fileName], $this->export($type));
	}

	public function testProjectExportRejectsPathTraversal(): void {
		$this->expectExceptionMessage('Invalid file name or path');
		$this->cospendService->exportCsvProject(self::PROJECT_ID, self::USER_ID, [], [], '../outside.csv');
	}

	public function testProjectExportToUnwritableFileSystemPath(): void {
		$path = sys_get_temp_dir() . '/' . uniqid('cospend-missing-', true) . '/export.csv';

		// fopen() also emits a warning, only the returned message matters here
		set_error_handler(static fn (): bool => true, E_WARNING);
		try {
			$result = $this->cospendService->exportCsvProject(self::PROJECT_ID, self::USER_ID, [], [], $path, true);
		} finally {
			restore_error_handler();
		}

		$this->assertSame(['message' => 'Failed to open file "' . $path . '" for writing'], $result);
	}
}
