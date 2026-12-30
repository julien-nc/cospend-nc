<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Cospend\Controller;

use OCA\Cospend\AppInfo\Application;
use OCA\Cospend\Db\ShareMapper;
use OCA\Cospend\Service\LocalProjectService;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IConfig;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;

class PageControllerTest extends TestCase {
	private const USER_ID = 'pagecontrollertest';
	private const PROJECT_ID = 'pagecontrollertestproject';

	private PageController $pageController;
	private LocalProjectService $localProjectService;

	public static function setUpBeforeClass(): void {
		$userManager = (new Application())->getContainer()->get(IUserManager::class);
		if (!$userManager->userExists(self::USER_ID)) {
			$userManager->createUser(self::USER_ID, 'T0T0T0T0');
		}
	}

	public static function tearDownAfterClass(): void {
		(new Application())->getContainer()->get(IUserManager::class)->get(self::USER_ID)?->delete();
	}

	protected function setUp(): void {
		$c = (new Application())->getContainer();
		$this->pageController = $c->get(PageController::class);
		$this->localProjectService = $c->get(LocalProjectService::class);
		$this->deleteTestProject();
		$this->localProjectService->createProject(self::PROJECT_ID, self::PROJECT_ID, null, self::USER_ID);
	}

	protected function tearDown(): void {
		$this->deleteTestProject();
	}

	public function testCorrectPasswordOpensProject(): void {
		$token = $this->createLinkShare('link password');

		$response = $this->pageController->pubProject($token, 'link password');

		$this->assertSame('main', $response->getTemplateName());
		$this->assertFalse($response->isThrottled());
	}

	public function testWrongPasswordIsRejectedAndThrottled(): void {
		$token = $this->createLinkShare('link password');

		$response = $this->pageController->pubProject($token, 'wrong password');

		$this->assertSame('sharepassword', $response->getTemplateName());
		if (!$this->isDebugMode()) {
			$this->assertTrue($response->isThrottled());
			$this->assertSame(['reason' => 'wrong password'], $response->getThrottleMetadata());
		}
	}

	public function testStoredHashIsNotAcceptedAsPassword(): void {
		$token = $this->createLinkShare('link password');
		$shareMapper = (new Application())->getContainer()->get(ShareMapper::class);
		$storedHash = $shareMapper->getLinkShareByToken($token)->getPassword();

		$response = $this->pageController->pubProject($token, $storedHash);

		$this->assertSame('sharepassword', $response->getTemplateName());
	}

	public function testShareWithoutPasswordOpensProject(): void {
		$token = $this->createLinkShare(null);

		$response = $this->pageController->pubProject($token, 'anything');

		$this->assertSame('main', $response->getTemplateName());
	}

	public function testUnknownTokenIsRejected(): void {
		$response = $this->pageController->pubProject('unknowntoken', 'anything');

		$this->assertInstanceOf(TemplateResponse::class, $response);
		$this->assertSame('403', $response->getTemplateName());
	}

	private function createLinkShare(?string $password): string {
		$share = $this->localProjectService->createPublicShare(self::PROJECT_ID, self::USER_ID, null, $password);
		return $share['userid'];
	}

	public function testSaveOptionValuesIsAllowListed(): void {
		$c = (new Application())->getContainer();
		$pageController = new PageController(
			Application::APP_ID,
			$this->createMock(\OCP\IRequest::class),
			$c->get(\OCP\IL10N::class),
			$c->get(LocalProjectService::class),
			$c->get(\OCP\AppFramework\Services\IInitialState::class),
			$c->get(\OCP\App\IAppManager::class),
			$c->get(\OCP\EventDispatcher\IEventDispatcher::class),
			$c->get(\OCP\IConfig::class),
			$c->get(\OCP\Config\IUserConfig::class),
			$c->get(\OCP\IAppConfig::class),
			$c->get(ShareMapper::class),
			$c->get(\OCA\Cospend\Service\SharePasswordService::class),
			self::USER_ID,
		);
		$userConfig = $c->get(\OCP\Config\IUserConfig::class);
		$pageController->saveOptionValues([
			'selectedProject' => self::PROJECT_ID,
			'maxPrecision' => '3',
			'arbitraryKey' => 'should not persist',
			'anotherBadKey' => str_repeat('x', 8192),
			42 => 'numeric key',
		]);

		$this->assertSame(self::PROJECT_ID, $userConfig->getValueString(self::USER_ID, Application::APP_ID, 'selectedProject'));
		$this->assertSame('3', $userConfig->getValueString(self::USER_ID, Application::APP_ID, 'maxPrecision'));
		$this->assertSame('', $userConfig->getValueString(self::USER_ID, Application::APP_ID, 'arbitraryKey'));
		$this->assertSame('', $userConfig->getValueString(self::USER_ID, Application::APP_ID, 'anotherBadKey'));
	}

	private function isDebugMode(): bool {
		return (new Application())->getContainer()->get(IConfig::class)->getSystemValueBool('debug', false);
	}

	private function deleteTestProject(): void {
		try {
			$this->localProjectService->deleteProject(self::PROJECT_ID);
		} catch (\Throwable) {
		}
	}
}
