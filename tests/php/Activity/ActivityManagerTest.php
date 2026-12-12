<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Cospend\Activity;

use OCA\Cospend\AppInfo\Application;
use OCA\Cospend\Db\Bill;
use OCA\Cospend\Db\BillMapper;
use OCA\Cospend\Db\Project;
use OCA\Cospend\Db\ProjectMapper;
use OCA\Cospend\Service\UserService;
use OCP\Activity\IEvent;
use OCP\Activity\IManager;
use OCP\IL10N;
use OCP\IURLGenerator;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

#[AllowMockObjectsWithoutExpectations]
class ActivityManagerTest extends TestCase {

	private ActivityManager $activityManager;
	private IManager&MockObject $manager;
	private UserService&MockObject $userService;
	private ProjectMapper&MockObject $projectMapper;
	private BillMapper&MockObject $billMapper;

	protected function setUp(): void {
		$this->manager = $this->createMock(IManager::class);
		$this->userService = $this->createMock(UserService::class);
		$this->projectMapper = $this->createMock(ProjectMapper::class);
		$this->billMapper = $this->createMock(BillMapper::class);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);

		$this->activityManager = new ActivityManager(
			$this->manager,
			$this->userService,
			$this->projectMapper,
			$this->billMapper,
			$l10n,
			$this->createMock(LoggerInterface::class),
			$this->createMock(IURLGenerator::class),
			'author',
		);

		$project = new Project();
		$project->setId('p1');
		$project->setName('Project 1');
		$this->projectMapper->method('find')->with('p1')->willReturn($project);
	}

	public static function activityFormatProvider(): array {
		return [
			[ActivityManager::SUBJECT_BILL_CREATE, true, 'You have created {bill} in {project}'],
			[ActivityManager::SUBJECT_BILL_CREATE, false, '{user} has created {bill} in {project}'],
			[ActivityManager::SUBJECT_BILL_UPDATE, true, 'You have updated {bill} in {project}'],
			[ActivityManager::SUBJECT_BILL_UPDATE, false, '{user} has updated {bill} in {project}'],
			[ActivityManager::SUBJECT_BILL_DELETE, true, 'You have deleted {bill} in {project}'],
			[ActivityManager::SUBJECT_BILL_DELETE, false, '{user} has deleted {bill} in {project}'],
			[ActivityManager::SUBJECT_PROJECT_SHARE, true, 'You have shared {project} with {who}'],
			[ActivityManager::SUBJECT_PROJECT_SHARE, false, '{user} has shared {project} with {who}'],
			[ActivityManager::SUBJECT_PROJECT_UNSHARE, true, 'You stopped sharing {project} with {who}'],
			[ActivityManager::SUBJECT_PROJECT_UNSHARE, false, '{user} stopped sharing {project} with {who}'],
			['unknown_subject', true, ''],
			['unknown_subject', false, ''],
		];
	}

	#[DataProvider(methodName: 'activityFormatProvider')]
	public function testGetActivityFormat(string $subject, bool $ownActivity, string $expected): void {
		$this->assertSame($expected, $this->activityManager->getActivityFormat($subject, [], $ownActivity));
	}

	public static function eventTypeProvider(): array {
		return [
			[ActivityManager::COSPEND_OBJECT_BILL, ActivityManager::SUBJECT_BILL_CREATE, Application::ACTIVITY_BILL_CREATED_EVENT],
			[ActivityManager::COSPEND_OBJECT_BILL, ActivityManager::SUBJECT_BILL_UPDATE, Application::ACTIVITY_BILL_UPDATED_EVENT],
			[ActivityManager::COSPEND_OBJECT_BILL, ActivityManager::SUBJECT_BILL_DELETE, Application::ACTIVITY_BILL_DELETED_EVENT],
			[ActivityManager::COSPEND_OBJECT_PROJECT, ActivityManager::SUBJECT_PROJECT_SHARE, 'cospend'],
			[ActivityManager::COSPEND_OBJECT_PROJECT, ActivityManager::SUBJECT_PROJECT_UNSHARE, 'cospend'],
		];
	}

	#[DataProvider(methodName: 'eventTypeProvider')]
	public function testTriggerEventSetsTypeAndPublishesToProjectUsers(string $objectType, string $subject, string $expectedType): void {
		if ($objectType === ActivityManager::COSPEND_OBJECT_BILL) {
			$entity = $this->createBill();
			$this->billMapper->method('find')->with(42)->willReturn($entity);
		} else {
			$entity = new Project();
			$entity->setId('p1');
		}

		$event = $this->createFluentEvent();
		$event->expects($this->once())->method('setType')->with($expectedType)->willReturnSelf();
		$event->method('getObjectType')->willReturn($objectType);
		$event->method('getSubjectParameters')->willReturn(['project' => ['id' => 'p1']]);
		$event->method('getObjectName')->willReturn('p1');
		$this->manager->method('generateEvent')->willReturn($event);

		$this->userService->expects($this->once())->method('findUsers')->with('p1')->willReturn(['user1', 'user2']);
		$this->manager->expects($this->exactly(2))->method('publish')->with($event);

		$this->activityManager->triggerEvent($objectType, $entity, $subject);
	}

	public function testTriggerEventWithUnknownSubjectPublishesNothing(): void {
		$this->billMapper->method('find')->willReturn($this->createBill());
		$this->manager->expects($this->never())->method('generateEvent');
		$this->manager->expects($this->never())->method('publish');

		$this->activityManager->triggerEvent(ActivityManager::COSPEND_OBJECT_BILL, $this->createBill(), 'unknown_subject');
	}

	public function testTriggerEventWithMismatchingEntityPublishesNothing(): void {
		$this->manager->expects($this->never())->method('generateEvent');
		$this->manager->expects($this->never())->method('publish');

		$project = new Project();
		$project->setId('p1');
		// a project entity can't be the object of a bill activity
		$this->activityManager->triggerEvent(ActivityManager::COSPEND_OBJECT_BILL, $project, ActivityManager::SUBJECT_BILL_CREATE);
	}

	private function createBill(): Bill {
		$bill = new Bill();
		$bill->setId(42);
		$bill->setProjectId('p1');
		$bill->setWhat('Dinner');
		$bill->setAmount(12.5);
		return $bill;
	}

	private function createFluentEvent(): IEvent&MockObject {
		$event = $this->createMock(IEvent::class);
		foreach (['setApp', 'setAuthor', 'setObject', 'setSubject', 'setLink', 'setTimestamp', 'setAffectedUser'] as $method) {
			$event->method($method)->willReturnSelf();
		}
		return $event;
	}
}
