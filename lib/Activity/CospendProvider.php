<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2019 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Cospend\Activity;

use Exception;
use OCA\Cospend\AppInfo\Application;
use OCA\Cospend\Service\LocalProjectService;
use OCP\Activity\Exceptions\UnknownActivityException;
use OCP\Activity\IEvent;
use OCP\Activity\IProvider;
use OCP\App\IAppManager;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUserManager;

class CospendProvider implements IProvider {

	private array $projectNames;

	public function __construct(
		private IURLGenerator $urlGenerator,
		private ActivityManager $activityManager,
		private IUserManager $userManager,
		private IGroupManager $groupManager,
		private IAppManager $appManager,
		private IL10N $l,
		private LocalProjectService $projectService,
		private ?string $userId,
	) {
		$this->projectNames = [];
		if (!is_null($userId)) {
			$this->projectNames = $this->projectService->getProjectNames($userId);
		}
	}

	private function getUserParam(IEvent $event): array {
		$author = $event->getAuthor();
		if ($author !== '') {
			// there is an author, the user might not exist anymore
			$user = $this->userManager->get($author);
			if ($user !== null) {
				return [
					'type' => 'user',
					'id' => $author,
					'name' => $user->getDisplayName()
				];
			} else {
				return [
					'type' => 'user',
					'id' => '0',
					'name' => $this->l->t('Deleted user (%s)', [$author]),
				];
			}
		} else {
			// if there is no activity entry author, look for the author in the subject parameters
			$subjectParams = $event->getSubjectParameters();

			if (isset($subjectParams['author'])) {
				$user = $this->userManager->get($subjectParams['author']);
				// for the activity emails (taken from oc_activity_mq in which there is no entry author...)
				// we need to get the author from the subject params
				// (that's why we pass an author param when triggering the event even if the entry author is set)
				if ($user !== null) {
					return [
						'type' => 'user',
						'id' => $subjectParams['author'],
						'name' => $user->getDisplayName()
					];
				} else {
					// if the author is not found as a user, it is a name
					return [
						'type' => 'user',
						'id' => '0',
						'name' => $subjectParams['author'] ?: $this->l->t('Unknown author'),
					];
				}
			} elseif (isset($subjectParams['share_label'])) {
				// new way: we get the share label
				return [
					'type' => 'user',
					'id' => '0',
					'name' => $subjectParams['share_label']
						? $this->l->t('Shared access (%s)', [$subjectParams['share_label']])
						: $this->l->t('Shared access'),
				];
			} else {
				// fallback, this should never happen
				return [
					'type' => 'user',
					'id' => '0',
					'name' => $this->l->t('No author'),
				];
			}
		}
	}

	public function parse($language, IEvent $event, ?IEvent $previousEvent = null): IEvent {
		if ($event->getApp() !== Application::APP_ID) {
			throw new UnknownActivityException();
		}

		$event = $this->getIcon($event);

		$subjectIdentifier = $event->getSubject();
		$subjectParams = $event->getSubjectParameters();
		$ownActivity = ($event->getAuthor() === $this->userId);

		/**
		 * Map stored parameter objects to rich string types
		 */
		$params = [
			'user' => $this->getUserParam($event),
		];

		if ($event->getObjectType() === ActivityManager::COSPEND_OBJECT_PROJECT) {
			if (isset($subjectParams['project']) && $event->getObjectName() === '') {
				$event->setObject($event->getObjectType(), $event->getObjectId(), $subjectParams['project']['name']);
			}
			$project = [
				'type' => 'highlight',
				'id' => (string)$event->getObjectId(),
				'name' => $event->getObjectName(),
				'link' => $this->urlGenerator->linkToRouteAbsolute('cospend.page.indexProject', [
					'projectId' => $event->getObjectId(),
				]),
			];
			$params['project'] = $project;
			// if there is a project involved, use the project link as the activity entry link
			$event->setLink($project['link']);
		}

		if (isset($subjectParams['bill']) && $event->getObjectType() === ActivityManager::COSPEND_OBJECT_BILL) {
			if ($event->getObjectName() === '') {
				$event->setObject($event->getObjectType(), $event->getObjectId(), $subjectParams['bill']['name']);
			}
			$bill = [
				'type' => 'highlight',
				'id' => (string)$event->getObjectId(),
				'name' => $event->getObjectName(),
			];

			if (array_key_exists('project', $subjectParams)) {
				$bill['link'] = $this->urlGenerator->linkToRouteAbsolute('cospend.page.indexBill', [
					'projectId' => $subjectParams['project']['id'],
					'billId' => $event->getObjectId(),
				]);
				// if there is a bill involved, prefer the bill link as the activity entry link
				$event->setLink($bill['link']);
			}
			$params['bill'] = $bill;
		}

		$params = $this->parseParamForProject('project', $subjectParams, $params);
		$params = $this->parseParamForBill('bill', $subjectParams, $params);
		$params = $this->parseParamForWho($subjectParams, $params);

		try {
			$subject = $this->activityManager->getActivityFormat($subjectIdentifier, $subjectParams, $ownActivity);
			$this->setSubjects($event, $subject, $params);
		} catch (Exception $e) {
		}
		return $event;
	}

	/**
	 * @param IEvent $event
	 * @param string $subject
	 * @param array $parameters
	 */
	protected function setSubjects(IEvent $event, string $subject, array $parameters) {
		$placeholders = $replacements = $richParameters = [];
		foreach ($parameters as $placeholder => $parameter) {
			$placeholders[] = '{' . $placeholder . '}';
			if (is_array($parameter) && array_key_exists('name', $parameter)) {
				$replacements[] = $parameter['name'];
				$richParameters[$placeholder] = $parameter;
			} else {
				$replacements[] = '';
			}
		}

		$event->setParsedSubject(str_replace($placeholders, $replacements, $subject));
		$event->setRichSubject($subject, $richParameters);
		$event->setSubject($subject, $parameters);
	}

	private function getIcon(IEvent $event): IEvent {
		$event->setIcon(
			$this->urlGenerator->getAbsoluteURL(
				$this->urlGenerator->imagePath(Application::APP_ID, 'app_black.svg')
			)
		);
		if (str_contains($event->getSubject(), '_update')) {
			$event->setIcon(
				$this->urlGenerator->getAbsoluteURL(
					$this->urlGenerator->imagePath('core', 'actions/rename.svg')
				)
			);
		} elseif (str_contains($event->getSubject(), '_create')) {
			$event->setIcon(
				$this->urlGenerator->getAbsoluteURL(
					$this->urlGenerator->imagePath('files', 'add-color.svg')
				)
			);
		} elseif (str_contains($event->getSubject(), '_delete')) {
			$event->setIcon(
				$this->urlGenerator->getAbsoluteURL(
					$this->urlGenerator->imagePath('files', 'delete-color.svg')
				)
			);
		} elseif ($event->getSubject() === 'project_share') {
			$event->setIcon(
				$this->urlGenerator->getAbsoluteURL(
					$this->urlGenerator->imagePath('core', 'actions/share.svg')
				)
			);
		} elseif ($event->getSubject() === 'project_unshare') {
			$event->setIcon(
				$this->urlGenerator->getAbsoluteURL(
					$this->urlGenerator->imagePath('core', 'actions/unshare.svg')
				)
			);
		}
		return $event;
	}

	private function parseParamForProject($paramName, $subjectParams, $params) {
		if (array_key_exists($paramName, $subjectParams)) {
			$params[$paramName] = [
				'type' => 'highlight',
				'id' => (string)$subjectParams[$paramName]['id'],
				'name' => $this->projectNames[$subjectParams[$paramName]['id']] ?? $subjectParams[$paramName]['name'],
				'link' => $this->urlGenerator->linkToRouteAbsolute('cospend.page.indexProject', [
					'projectId' => $subjectParams[$paramName]['id'],
				]),
			];
		}
		return $params;
	}
	private function parseParamForBill($paramName, $subjectParams, $params) {
		if (array_key_exists($paramName, $subjectParams)) {
			$params[$paramName] = [
				'type' => 'highlight',
				'id' => (string)$subjectParams[$paramName]['id'],
				'name' => isset($subjectParams['project']['currency_name'])
					? $subjectParams[$paramName]['name'] . ' (' . $subjectParams[$paramName]['amount'] . ' ' . $subjectParams['project']['currency_name'] . ')'
					: $subjectParams[$paramName]['name'] . ' (' . $subjectParams[$paramName]['amount'] . ')',
				'link' => $this->urlGenerator->linkToRouteAbsolute('cospend.page.indexBill', [
					'projectId' => $subjectParams['project']['id'],
					'billId' => $subjectParams[$paramName]['id'],
				]),
			];
		}
		return $params;
	}

	private function parseParamForWho($subjectParams, $params) {
		if (array_key_exists('who', $subjectParams)) {
			if ($subjectParams['type'] === Application::SHARE_TYPE_USER) {
				$user = $this->userManager->get($subjectParams['who']);
				// the user might not exist anymore
				$params['who'] = [
					'type' => 'user',
					'id' => $user === null ? '0' : $subjectParams['who'],
					'name' => $user?->getDisplayName() ?? $this->l->t('Deleted user (%s)', [$subjectParams['who']]),
				];
			} elseif ($subjectParams['type'] === Application::SHARE_TYPE_GROUP) {
				$group = $this->groupManager->get($subjectParams['who']);
				// the group might not exist anymore
				$params['who'] = [
					'type' => 'highlight',
					'id' => $subjectParams['who'],
					'name' => $group?->getDisplayName() ?? $this->l->t('Deleted group (%s)', [$subjectParams['who']]),
				];
			} elseif ($subjectParams['type'] === Application::SHARE_TYPE_CIRCLE) {
				$displayName = $this->l->t('circle %1$s', [$subjectParams['who']]);
				$circlesEnabled = $this->appManager->isEnabledForUser('circles');
				if ($circlesEnabled) {
					$circlesManager = \OC::$server->get(\OCA\Circles\CirclesManager::class);
					$circlesManager->startSuperSession();
					try {
						$circle = $circlesManager->getCircle($subjectParams['who']);
						$circleName = $circle->getDisplayName();
						$displayName = $this->l->t('circle %1$s', [$circleName]);
					} catch (\OCA\Circles\Exceptions\CircleNotFoundException $e) {
						$displayName = $this->l->t('Deleted circle (%s)', [$subjectParams['who']]);
					} finally {
						$circlesManager->stopSession();
					}
				}
				$params['who'] = [
					'type' => 'highlight',
					'id' => $subjectParams['who'],
					'name' => $displayName,
					// 'link' => \OCA\Circles\Api\v1\Circles::generateAbsoluteLink($subjectParams['who'])
				];
			}
		}
		return $params;
	}
}
