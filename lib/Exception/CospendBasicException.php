<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Cospend\Exception;

use OCP\AppFramework\Http;

class CospendBasicException extends \Exception {
	public function __construct(
		string $message = 'Cospend public auth failed',
		int $code = Http::STATUS_UNAUTHORIZED,
		// extra data to potentially return in an API response
		public array $data = [],
	) {
		// API controllers return $data only, so make sure the message is carried in it
		if ($this->data === []) {
			$this->data = ['error' => $message];
		}
		parent::__construct($message, $code);
	}

	/**
	 * A plain text message describing the error, to be displayed to API clients
	 */
	public function getResponseMessage(): string {
		if (isset($this->data['error']) && is_string($this->data['error'])) {
			return $this->data['error'];
		}
		if (isset($this->data['message']) && is_string($this->data['message'])) {
			return $this->data['message'];
		}
		$parts = [];
		foreach ($this->data as $key => $value) {
			if (is_scalar($value)) {
				$parts[] = ((string)$key) . ': ' . ((string)$value);
			}
		}
		return $parts === [] ? $this->message : implode(' - ', $parts);
	}
}
