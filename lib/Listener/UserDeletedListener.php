<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Cospend\Listener;

use OCA\Cospend\Db\MemberMapper;
use OCA\Cospend\Db\ShareMapper;
use OCA\Cospend\Federation\FederationManager;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\User\Events\UserDeletedEvent;

/**
 * @template-implements IEventListener<UserDeletedEvent>
 */
class UserDeletedListener implements IEventListener {
	public function __construct(
		private MemberMapper $memberMapper,
		private ShareMapper $shareMapper,
		private FederationManager $federationManager,
	) {
	}

	public function handle(Event $event): void {
		if (!($event instanceof UserDeletedEvent)) {
			return;
		}

		$userId = $event->getUser()->getUID();
		$this->memberMapper->unsetMemberUserId($userId);
		$this->shareMapper->deleteSharesToUser($userId);
		$this->federationManager->deleteInvitationsForUser($userId);
	}
}
