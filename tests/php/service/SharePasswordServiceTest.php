<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Cospend\Service;

use OCA\Cospend\Db\Share;
use OCA\Cospend\Db\ShareMapper;
use OCP\Security\IHasher;
use OCP\Server;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
class SharePasswordServiceTest extends TestCase {

	private SharePasswordService $service;
	private ShareMapper&MockObject $shareMapper;

	protected function setUp(): void {
		$this->shareMapper = $this->createMock(ShareMapper::class);
		$this->service = new SharePasswordService(Server::get(IHasher::class), $this->shareMapper);
	}

	public function testHashIsNotThePassword(): void {
		$hash = $this->service->hash('secret');
		$this->assertNotSame('secret', $hash);
		$this->assertTrue(Server::get(IHasher::class)->verify('secret', $hash));
	}

	public function testShareWithoutPasswordAcceptsAnything(): void {
		$share = $this->shareWithPassword(null);
		$this->assertTrue($this->service->verify($share, null));
		$this->assertTrue($this->service->verify($share, 'anything'));
	}

	public function testVerifyAgainstHash(): void {
		$share = $this->shareWithPassword($this->service->hash('secret'));
		$this->shareMapper->expects($this->never())->method('update');

		$this->assertTrue($this->service->verify($share, 'secret'));
		$this->assertFalse($this->service->verify($share, 'wrong'));
		$this->assertFalse($this->service->verify($share, ''));
		$this->assertFalse($this->service->verify($share, null));
	}

	public function testPlainTextValueIsNotAccepted(): void {
		// a password that was not migrated must not be compared in plain text
		$share = $this->shareWithPassword('secret');
		$this->assertFalse($this->service->verify($share, 'secret'));
	}

	public function testOutdatedHashIsReplaced(): void {
		$hasher = $this->createMock(IHasher::class);
		$hasher->method('verify')->willReturnCallback(static function (string $message, string $hash, &$newHash): bool {
			$newHash = 'new hash';
			return true;
		});
		$service = new SharePasswordService($hasher, $this->shareMapper);
		$share = $this->shareWithPassword('old hash');
		$this->shareMapper->expects($this->once())->method('update')->with($share);

		$this->assertTrue($service->verify($share, 'secret'));
		$this->assertSame('new hash', $share->getPassword());
	}

	public function testWrongPasswordDoesNotReplaceHash(): void {
		$hasher = $this->createMock(IHasher::class);
		$hasher->method('verify')->willReturn(false);
		$service = new SharePasswordService($hasher, $this->shareMapper);
		$share = $this->shareWithPassword('old hash');
		$this->shareMapper->expects($this->never())->method('update');

		$this->assertFalse($service->verify($share, 'wrong'));
		$this->assertSame('old hash', $share->getPassword());
	}

	private function shareWithPassword(?string $password): Share {
		$share = new Share();
		$share->setType(Share::TYPE_PUBLIC_LINK);
		$share->setPassword($password);
		return $share;
	}
}
