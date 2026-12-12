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
use SensitiveParameter;

/**
 * Link share passwords are only stored as hashes
 */
class SharePasswordService {

	public function __construct(
		private IHasher $hasher,
		private ShareMapper $shareMapper,
	) {
	}

	public function hash(#[SensitiveParameter] string $password): string {
		return $this->hasher->hash($password);
	}

	/**
	 * Check a password against a share. A share without password accepts any password.
	 * If the hash uses an outdated algorithm, it is replaced by a new one.
	 */
	public function verify(Share $share, #[SensitiveParameter] ?string $password): bool {
		$hash = $share->getPassword();
		if ($hash === null) {
			return true;
		}
		if ($password === null) {
			return false;
		}

		$newHash = null;
		if (!$this->hasher->verify($password, $hash, $newHash)) {
			return false;
		}
		if ($newHash !== null) {
			$share->setPassword($newHash);
			$this->shareMapper->update($share);
		}
		return true;
	}
}
