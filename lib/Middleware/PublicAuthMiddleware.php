<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Cospend\Middleware;

use Exception;
use OCA\Cospend\Attribute\CospendPublicAuth;
use OCA\Cospend\Controller\OldApiController;
use OCA\Cospend\Controller\PublicApiController;
use OCA\Cospend\Db\Invitation;
use OCA\Cospend\Db\Share;
use OCA\Cospend\Db\ShareMapper;
use OCA\Cospend\Exception\CospendPublicAuthNotValidException;
use OCA\Cospend\Service\SharePasswordService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Middleware;
use OCP\IConfig;
use OCP\IL10N;
use OCP\IRequest;
use Psr\Log\LoggerInterface;
use ReflectionMethod;

class PublicAuthMiddleware extends Middleware {

	public function __construct(
		private ShareMapper $shareMapper,
		protected IRequest $request,
		private IL10N $l,
		private LoggerInterface $logger,
		private IConfig $config,
		private SharePasswordService $sharePasswordService,
	) {
	}

	public function beforeController($controller, $methodName): void {
		if (!$controller instanceof PublicApiController && !$controller instanceof OldApiController) {
			return;
		}
		$reflectionMethod = new ReflectionMethod($controller, $methodName);

		$attributes = $reflectionMethod->getAttributes(CospendPublicAuth::class);

		if (!empty($attributes)) {
			$paramToken = $this->request->getParam('token');
			// the password can be provided through the X-Cospend-Password
			// header so that it does not end up in URL paths and access
			// logs; the URL path parameter is kept for legacy clients
			$headerPassword = $this->request->getHeader('X-Cospend-Password');
			if ($headerPassword !== '') {
				$paramPassword = $headerPassword;
			} else {
				$paramPassword = $this->request->getParam('password');
			}
			try {
				$share = $this->shareMapper->getLinkOrFederatedShareByToken($paramToken);
			} catch (DoesNotExistException $e) {
				throw new CospendPublicAuthNotValidException(
					$this->l->t('Project not found'), Http::STATUS_UNAUTHORIZED,
					'invalid token'
				);
			}
			if ($share->getType() === Share::TYPE_FEDERATION && $share->getState() !== Invitation::STATE_ACCEPTED) {
				throw new CospendPublicAuthNotValidException(
					$this->l->t('Federated share not accepted yet'), Http::STATUS_UNAUTHORIZED,
					'federation share not accepted'
				);
			}
			if ($share->getType() === Share::TYPE_PUBLIC_LINK && !$this->sharePasswordService->verify($share, $paramPassword)) {
				throw new CospendPublicAuthNotValidException(
					$this->l->t('Project password is invalid'), Http::STATUS_UNAUTHORIZED,
					'invalid link password'
				);
			}

			foreach ($attributes as $attribute) {
				/** @var CospendPublicAuth $cospendAuthAttr */
				$cospendAuthAttr = $attribute->newInstance();
				$minLevel = $cospendAuthAttr->getMinimumLevel();
				if ($share->getAccessLevel() < $minLevel) {
					throw new CospendPublicAuthNotValidException(
						$this->l->t('Insufficient access level'), Http::STATUS_UNAUTHORIZED,
						'insufficient permissions'
					);
				}
			}

			$controller->projectId = $share->getProjectId();
		}
	}

	/**
	 * @param Controller $controller the controller that is being called
	 * @param string $methodName the name of the method that will be called on
	 *                           the controller
	 * @param Exception $exception the thrown exception
	 * @return Response a Response object or null in case that the exception could not be handled
	 * @throws Exception the passed in exception if it can't handle it
	 */
	public function afterException($controller, $methodName, Exception $exception): Response {
		if ($exception instanceof CospendPublicAuthNotValidException) {
			$response = new JSONResponse(
				['message' => $exception->getMessage()],
				$exception->getCode()
			);
			if (!$this->config->getSystemValueBool('debug', false)) {
				$response->throttle([
					'reason' => $exception->reason,
				]);
			}

			$this->logger->debug($exception->getMessage(), [
				'exception' => $exception,
			]);
			return $response;
		}

		throw $exception;
	}
}
