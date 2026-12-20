<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Cospend\Service;

use DateTime;
use DateTimeZone;
use OCA\Cospend\AppInfo\Application;
use OCA\Cospend\Db\InvitationMapper;
use OCA\Cospend\Db\ProjectMapper;
use OCP\Config\IUserConfig;
use OCP\Files\IRootFolder;
use OCP\IDateTimeZone;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IUserManager;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
class ReadableExportTest extends TestCase {

	private function getService(string $locale, string $timeZone): CospendService {
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, $parameters = []) => vsprintf($text, $parameters));
		$l10n->method('getLocaleCode')->willReturn($locale);

		$dateTimeZone = $this->createMock(IDateTimeZone::class);
		$dateTimeZone->method('getTimeZone')->willReturn(new DateTimeZone($timeZone));

		return new CospendService(
			$this->createMock(LocalProjectService::class),
			$this->createMock(InvitationMapper::class),
			$this->createMock(ProjectMapper::class),
			$this->createMock(IRootFolder::class),
			$l10n,
			$this->createMock(IUserManager::class),
			$this->createMock(IUserSession::class),
			$this->createMock(IDBConnection::class),
			$this->createMock(IUserConfig::class),
			$dateTimeZone,
		);
	}

	private function getMembers(): array {
		return [
			['id' => 1, 'name' => 'Anna', 'weight' => 1],
			['id' => 2, 'name' => 'Bob', 'weight' => 1],
			['id' => 3, 'name' => 'Cees', 'weight' => 1],
		];
	}

	private function getProjectInfo(): array {
		return [
			'currencyname' => 'EUR',
			'members' => $this->getMembers(),
			'categories' => [1 => ['name' => 'Food']],
			'paymentmodes' => [1 => ['name' => 'Card']],
		];
	}

	private function getTimestamp(): int {
		return (new DateTime('2026-11-02 11:30', new DateTimeZone('UTC')))->getTimestamp();
	}

	private function getBills(): array {
		$members = $this->getMembers();
		$timestamp = $this->getTimestamp();
		return [
			[
				'what' => 'Groceries', 'amount' => 45.0, 'timestamp' => $timestamp, 'payer_id' => 1,
				'owers' => $members, 'categoryid' => 1, 'paymentmodeid' => 1, 'comment' => '', 'deleted' => 0,
			],
			[
				'what' => 'Deleted bill', 'amount' => 99.0, 'timestamp' => $timestamp, 'payer_id' => 2,
				'owers' => [$members[0]], 'categoryid' => 0, 'paymentmodeid' => 0, 'comment' => '', 'deleted' => 1,
			],
			[
				'what' => 'Reimbursement', 'amount' => 15.0, 'timestamp' => $timestamp + 3600, 'payer_id' => 2,
				'owers' => [$members[0]], 'categoryid' => Application::CATEGORY_REIMBURSEMENT, 'paymentmodeid' => 0,
				'comment' => 'paid back', 'deleted' => 0,
			],
		];
	}

	private function getMemberStatistics(): array {
		$members = $this->getMembers();
		return [
			['member' => $members[0], 'paid' => 45.0, 'spent' => 30.0, 'balance' => 15.0],
			['member' => $members[1], 'paid' => 15.0, 'spent' => 15.0, 'balance' => 0.0],
			['member' => $members[2], 'paid' => 0.0, 'spent' => 15.0, 'balance' => -15.0],
		];
	}

	/**
	 * @return list<string>
	 */
	private function exportLines(CospendService $service, array $bills, array $memberStatistics): array {
		$csv = implode('', iterator_to_array(
			$service->getReadableCsvProject($this->getProjectInfo(), $bills, $memberStatistics), false
		));
		$this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
		return explode("\n", substr($csv, 3));
	}

	public function testReadableExportEnglishLocale(): void {
		$lines = $this->exportLines($this->getService('en_US', 'UTC'), $this->getBills(), $this->getMemberStatistics());

		$this->assertSame(
			'Date,Time,What?,Amount,Currency,"Paid by","Share of","Share amount",Category,"Payment mode",Comment',
			$lines[0]
		);
		// one line per ower
		$this->assertSame('2026-11-02,11:30,Groceries,45.00,EUR,Anna,Anna,15.00,Food,Card,', $lines[1]);
		$this->assertSame('2026-11-02,11:30,Groceries,45.00,EUR,Anna,Bob,15.00,Food,Card,', $lines[2]);
		$this->assertSame('2026-11-02,11:30,Groceries,45.00,EUR,Anna,Cees,15.00,Food,Card,', $lines[3]);
		// deleted bills are skipped
		$this->assertSame('2026-11-02,12:30,Reimbursement,15.00,EUR,Bob,Anna,15.00,Reimbursement,,"paid back"', $lines[4]);

		// member statistics after an empty line, negative balances are not escaped
		$this->assertSame('', $lines[5]);
		$this->assertSame('"Member name",Paid,Spent,Balance', $lines[6]);
		$this->assertSame('Anna,45.00,30.00,15.00', $lines[7]);
		$this->assertSame('Bob,15.00,15.00,0.00', $lines[8]);
		$this->assertSame('Cees,0.00,15.00,-15.00', $lines[9]);
		$this->assertSame('', $lines[10]);
		$this->assertCount(11, $lines);
	}

	public function testReadableExportDutchLocaleAndTimeZone(): void {
		if (!class_exists(\NumberFormatter::class)) {
			$this->markTestSkipped('intl is not available');
		}
		$lines = $this->exportLines($this->getService('nl_NL', 'Europe/Amsterdam'), $this->getBills(), $this->getMemberStatistics());

		// comma as decimal separator, semicolon as column separator, time in the user's time zone
		$this->assertSame('2026-11-02;12:30;Groceries;45,00;EUR;Anna;Anna;15,00;Food;Card;', $lines[1]);
		$this->assertSame('Cees;0,00;15,00;-15,00', $lines[9]);
	}

	public function testReadableExportAllOwersWithWeightZero(): void {
		$members = $this->getMembers();
		$members[0]['weight'] = 0;
		$members[1]['weight'] = 0;
		$bills = [[
			'what' => 'Taxi', 'amount' => 30.0, 'timestamp' => $this->getTimestamp(), 'payer_id' => 3,
			'owers' => [$members[0], $members[1]], 'categoryid' => 0, 'paymentmodeid' => 0, 'comment' => '', 'deleted' => 0,
		]];
		$lines = $this->exportLines($this->getService('en_US', 'UTC'), $bills, []);

		// the bill is split equally, like in the balances
		$this->assertSame('2026-11-02,11:30,Taxi,30.00,EUR,Cees,Anna,15.00,,,', $lines[1]);
		$this->assertSame('2026-11-02,11:30,Taxi,30.00,EUR,Cees,Bob,15.00,,,', $lines[2]);
	}

	public function testReadableExportEscapesFormulas(): void {
		$members = $this->getMembers();
		$members[0]['name'] = '=Anna';
		$bills = [[
			'what' => '=HYPERLINK("http://example.com")', 'amount' => 10.0, 'timestamp' => $this->getTimestamp(),
			'payer_id' => 2, 'owers' => [$members[0]], 'categoryid' => 0, 'paymentmodeid' => 0,
			'comment' => '@comment', 'deleted' => 0,
		]];
		$memberStatistics = [['member' => $members[0], 'paid' => 0.0, 'spent' => 10.0, 'balance' => -10.0]];
		$lines = $this->exportLines($this->getService('en_US', 'UTC'), $bills, $memberStatistics);

		$this->assertSame(
			'2026-11-02,11:30,"\'=HYPERLINK(""http://example.com"")",10.00,EUR,Bob,\'=Anna,10.00,,,\'@comment',
			$lines[1]
		);
		$this->assertSame('\'=Anna,0.00,10.00,-10.00', $lines[4]);
	}
}
