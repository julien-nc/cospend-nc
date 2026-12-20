<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Cospend\Controller;

use GuzzleHttp\Exception\ClientException;
use OC\User\NoUserException;
use OCA\Cospend\Activity\ActivityManager;
use OCA\Cospend\AppInfo\Application;
use OCA\Cospend\Attribute\CospendUserPermissions;
use OCA\Cospend\Attribute\SupportFederatedProject;
use OCA\Cospend\Db\BillMapper;
use OCA\Cospend\Db\ProjectMapper;
use OCA\Cospend\Exception\CospendBasicException;
use OCA\Cospend\ResponseDefinitions;
use OCA\Cospend\Service\CospendService;
use OCA\Cospend\Service\IProjectService;
use OCA\Cospend\Service\LocalProjectService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCS\OCSBadRequestException;
use OCP\AppFramework\OCSController;
use OCP\Constants;
use OCP\DB\Exception;
use OCP\Exceptions\AppConfigTypeConflictException;
use OCP\Files\File;
use OCP\Files\InvalidPathException;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\IL10N;
use OCP\IRequest;
use OCP\Lock\LockedException;
use OCP\Share\IManager;
use OCP\Share\IShare;

/**
 * @psalm-import-type CospendFullProjectInfo from ResponseDefinitions
 * @psalm-import-type CospendProjectSettlement from ResponseDefinitions
 * @psalm-import-type CospendProjectStatistics from ResponseDefinitions
 * @psalm-import-type CospendMember from ResponseDefinitions
 * @psalm-import-type CospendBill from ResponseDefinitions
 * @psalm-import-type CospendPaymentMode from ResponseDefinitions
 * @psalm-import-type CospendCategory from ResponseDefinitions
 * @psalm-import-type CospendCurrency from ResponseDefinitions
 * @psalm-import-type CospendUserShare from ResponseDefinitions
 * @psalm-import-type CospendPublicShare from ResponseDefinitions
 * @psalm-import-type CospendGroupShare from ResponseDefinitions
 * @psalm-import-type CospendCircleShare from ResponseDefinitions
 */
class ApiController extends OCSController {

	public IProjectService $projectService;

	public function __construct(
		string $appName,
		IRequest $request,
		private IManager $shareManager,
		private IL10N $l,
		private BillMapper $billMapper,
		private ProjectMapper $projectMapper,
		private LocalProjectService $localProjectService,
		private CospendService $cospendService,
		private ActivityManager $activityManager,
		private IRootFolder $root,
		public ?string $userId,
	) {
		parent::__construct($appName, $request, 'PUT, POST, GET, DELETE, PATCH, OPTIONS');
		// this can be set to a FederatedProjectService instance by the FederationMiddleware
		$this->projectService = $localProjectService;
	}

	/**
	 * @param ClientException $e
	 * @return DataResponse<Http::STATUS_FAILED_DEPENDENCY, array, array{}>
	 */
	private static function getResponseFromClientException(ClientException $e): DataResponse {
		$response = $e->getResponse();
		$statusCode = $response->getStatusCode();
		$body = (string)$response->getBody();
		$parsedBody = json_decode($body, true);
		if (!isset($parsedBody['ocs']['data'])) {
			$data = ['error' => 'unknown error'];
		} elseif (is_array($parsedBody['ocs']['data'])) {
			$data = $parsedBody['ocs']['data'];
		} elseif (is_string($parsedBody['ocs']['data'])) {
			$data = ['error' => $parsedBody['ocs']['data']];
		} else {
			$data = ['raw_body' => $body];
		}
		$data['status_code'] = $statusCode;
		return new DataResponse($data, Http::STATUS_FAILED_DEPENDENCY);
	}

	/**
	 * Create a project
	 *
	 * Change for clients: response now contains full project info
	 *
	 * @param string $id Desired project ID
	 * @param string $name Project name
	 * @return DataResponse<Http::STATUS_OK, CospendFullProjectInfo, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_NOT_FOUND|Http::STATUS_FAILED_DEPENDENCY, array<string, string>, array{}>
	 * @throws DoesNotExistException
	 * @throws MultipleObjectsReturnedException
	 * @throws AppConfigTypeConflictException
	 *
	 * 200: Project successfully created
	 * 400: Failed to create project
	 * 404: Project could not be created
	 * 424: Failed to create the project
	 */
	#[NoAdminRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Projects'])]
	public function createProject(string $id, string $name): DataResponse {
		$id = $this->localProjectService->findAvailableProjectId($id);
		try {
			$jsonProject = $this->localProjectService->createProject($name, $id, null, $this->userId);
			$projInfo = $this->localProjectService->getProjectInfoForAccessLevel($jsonProject['id'], Application::ACCESS_LEVEL_ADMIN);
			return new DataResponse($projInfo);
		} catch (CospendBasicException $e) {
			$statusCode = $e->getCode() === Http::STATUS_BAD_REQUEST
				? Http::STATUS_BAD_REQUEST
				: Http::STATUS_NOT_FOUND;
			return new DataResponse($e->data, $statusCode);
		} catch (Exception $e) {
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}
	}

	/**
	 * Get local project list
	 *
	 * @return DataResponse<Http::STATUS_OK, list<CospendFullProjectInfo>, array{}>
	 * @throws Exception
	 *
	 * 200: Project list
	 */
	#[NoAdminRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Projects'])]
	public function getLocalProjects(): DataResponse {
		return new DataResponse($this->localProjectService->getLocalProjects($this->userId));
	}

	/**
	 * Get federated project list
	 *
	 * @return DataResponse<Http::STATUS_OK, list<array{id: int, remoteProjectId: string, remoteProjectName: string, remoteServerUrl: string, state: int, userId: string, inviterCloudId: string, inviterDisplayName: string}>, array{}>
	 * @throws Exception
	 *
	 * 200: Project list
	 */
	#[NoAdminRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Projects'])]
	public function getFederatedProjects(): DataResponse {
		return new DataResponse($this->cospendService->getFederatedProjects($this->userId));
	}

	/**
	 * Get project information
	 *
	 * @param string $projectId Project ID
	 * @return DataResponse<Http::STATUS_OK, CospendFullProjectInfo, array{}>|DataResponse<Http::STATUS_NOT_FOUND|Http::STATUS_FAILED_DEPENDENCY, array<string, string>, array{}>
	 * @throws DoesNotExistException
	 * @throws Exception
	 * @throws MultipleObjectsReturnedException
	 *
	 * 200: Project info
	 * 404: Project not found
	 * 424: Failed to get the project info
	 */
	#[NoAdminRequired]
	#[CospendUserPermissions(minimumLevel: Application::ACCESS_LEVEL_VIEWER)]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Projects'])]
	#[SupportFederatedProject]
	public function getProjectInfo(string $projectId): DataResponse {
		try {
			return new DataResponse($this->projectService->getProjectInfoWithAccessLevel($projectId, $this->userId));
		} catch (ClientException $e) {
			return $this->getResponseFromClientException($e);
		} catch (CospendBasicException $e) {
			return new DataResponse($e->data, Http::STATUS_NOT_FOUND);
		}
	}

	/**
	 * Edit a project
	 *
	 * @param string $projectId Project ID
	 * @param string|null $name New project name
	 * @param string|null $autoExport 'd' (daily), 'w' (weekly), 'm' (monthly) or 'y' (yearly) to enable automatic CSV export, 'n' or null to disable it
	 * @param string|null $currencyName Main project currency name
	 * @param bool|null $deletionDisabled 1 to prevent project members from deleting bills
	 * @param string|null $categorySort Category sort method: 'a' (alphabetical), 'm' (manual), 'mu' (most used), 'ru' (recently used)
	 * @param string|null $paymentModeSort Payment mode sort method, same values as the category sort method
	 * @param int|null $archivedTs UNIX timestamp to archive the project, 0 to unarchive
	 * @return DataResponse<Http::STATUS_OK, '', array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FAILED_DEPENDENCY, array<string, string>, array{}>
	 *
	 * 200: The project was successfully update
	 * 400: Failed to edit the project
	 * 424: Failed to edit the project
	 */
	#[NoAdminRequired]
	#[CospendUserPermissions(minimumLevel: Application::ACCESS_LEVEL_ADMIN)]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Projects'])]
	#[SupportFederatedProject]
	public function editProject(
		string $projectId, ?string $name = null,
		?string $autoExport = null, ?string $currencyName = null, ?bool $deletionDisabled = null,
		?string $categorySort = null, ?string $paymentModeSort = null, ?int $archivedTs = null,
	): DataResponse {
		try {
			$this->projectService->editProject(
				$projectId, $name, null, $autoExport,
				$currencyName, $deletionDisabled, $categorySort, $paymentModeSort, $archivedTs
			);
			return new DataResponse('');
		} catch (ClientException $e) {
			return $this->getResponseFromClientException($e);
		} catch (CospendBasicException $e) {
			return new DataResponse($e->data, Http::STATUS_BAD_REQUEST);
		}
	}

	/**
	 * Delete a project
	 *
	 * @param string $projectId Project ID
	 * @return DataResponse<Http::STATUS_OK, array{message: string}, array{}>|DataResponse<Http::STATUS_NOT_FOUND|Http::STATUS_FAILED_DEPENDENCY, array<string, string>, array{}>
	 *
	 * 200: The project was successfully deleted
	 * 404: The project was not found
	 * 424: Failed to delete the project
	 */
	#[NoAdminRequired]
	#[CospendUserPermissions(minimumLevel: Application::ACCESS_LEVEL_ADMIN)]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Projects'])]
	#[SupportFederatedProject]
	public function deleteProject(string $projectId): DataResponse {
		try {
			$this->projectService->deleteProject($projectId);
			return new DataResponse(['message' => 'DELETED']);
		} catch (ClientException $e) {
			return $this->getResponseFromClientException($e);
		} catch (CospendBasicException $e) {
			return new DataResponse($e->data, Http::STATUS_NOT_FOUND);
		}
	}

	/**
	 * Get statistics data
	 *
	 * @param string $projectId Project ID
	 * @param int|null $tsMin Only consider bills whose date is after this UNIX timestamp
	 * @param int|null $tsMax Only consider bills whose date is before this UNIX timestamp
	 * @param int|null $paymentModeId Only consider bills with this payment mode ID
	 * @param int|null $categoryId Only consider bills with this category ID
	 * @param float|null $amountMin Only consider bills with an amount greater than this
	 * @param float|null $amountMax Only consider bills with an amount lower than this
	 * @param string $showDisabled '1' to include disabled members in the statistics, '0' to exclude them
	 * @param int|null $currencyId Convert the statistics values to this currency ID
	 * @param int|null $payerId Only consider bills paid by this member ID
	 * @return DataResponse<Http::STATUS_OK, CospendProjectStatistics, array{}>|DataResponse<Http::STATUS_FAILED_DEPENDENCY, array<string, string>, array{}>
	 * @throws Exception
	 *
	 * 200: Statistics data
	 * 424: Failed to get the statistics
	 */
	#[NoAdminRequired]
	#[CospendUserPermissions(minimumLevel: Application::ACCESS_LEVEL_VIEWER)]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Projects'])]
	#[SupportFederatedProject]
	public function getProjectStatistics(
		string $projectId, ?int $tsMin = null, ?int $tsMax = null, ?int $paymentModeId = null,
		?int $categoryId = null, ?float $amountMin = null, ?float $amountMax = null,
		string $showDisabled = '1', ?int $currencyId = null, ?int $payerId = null,
	): DataResponse {
		try {
			$result = $this->projectService->getStatistics(
				$projectId, $tsMin, $tsMax, $paymentModeId,
				$categoryId, $amountMin, $amountMax, $showDisabled === '1', $currencyId, $payerId
			);
			return new DataResponse($result);
		} catch (ClientException $e) {
			return $this->getResponseFromClientException($e);
		}
	}

	/**
	 * Get settlement data
	 *
	 * @param string $projectId Project ID
	 * @param int|null $centeredOn Member ID to center the settlement on. All suggested transactions will involve this member.
	 * @param int|null $maxTimestamp Settle at a precise date. So the member balances are all back to zero at this date.
	 * @return DataResponse<Http::STATUS_OK, CospendProjectSettlement, array{}>|DataResponse<Http::STATUS_FAILED_DEPENDENCY, array<string, string>, array{}>
	 *
	 * 200: Settlement data
	 * 424: Failed to get the settlement
	 */
	#[NoAdminRequired]
	#[CospendUserPermissions(minimumLevel: Application::ACCESS_LEVEL_VIEWER)]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Projects'])]
	#[SupportFederatedProject]
	public function getProjectSettlement(string $projectId, ?int $centeredOn = null, ?int $maxTimestamp = null): DataResponse {
		try {
			$result = $this->projectService->getProjectSettlement($projectId, $centeredOn, $maxTimestamp);
			return new DataResponse($result);
		} catch (ClientException $e) {
			return $this->getResponseFromClientException($e);
		}
	}

	/**
	 * Automatic settlement plan
	 *
	 * Create reimbursement bills to automatically settle a project
	 *
	 * @param string $projectId Project ID
	 * @param int|null $centeredOn Center the settlement on this member ID, all suggested transactions will involve this member
	 * @param int $precision Number of decimal digits for the suggested transaction amounts
	 * @param int|null $maxTimestamp Only consider bills before this UNIX timestamp, so balances are back to zero at this date
	 * @return DataResponse<Http::STATUS_OK, '', array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FAILED_DEPENDENCY, array<string, string>, array{}>
	 *
	 * 200: The project was successfully settled
	 * 400: Failed to settle the project
	 * 424: Failed to settle the project
	 */
	#[NoAdminRequired]
	#[CospendUserPermissions(minimumLevel: Application::ACCESS_LEVEL_VIEWER)]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Projects'])]
	#[SupportFederatedProject]
	public function autoSettlement(string $projectId, ?int $centeredOn = null, int $precision = 2, ?int $maxTimestamp = null): DataResponse {
		try {
			$this->projectService->autoSettlement($projectId, $centeredOn, $precision, $maxTimestamp);
			return new DataResponse('');
		} catch (ClientException $e) {
			return $this->getResponseFromClientException($e);
		} catch (CospendBasicException $e) {
			return new DataResponse($e->data, Http::STATUS_BAD_REQUEST);
		}
	}

	/**
	 * Get members
	 *
	 * @param string $projectId Project ID
	 * @param int|null $lastChanged Only return members changed after this UNIX timestamp
	 * @return DataResponse<Http::STATUS_OK, list<CospendMember>, array{}>|DataResponse<Http::STATUS_FAILED_DEPENDENCY, array<string, string>, array{}>
	 *
	 * 200: List of members
	 * 424: Failed to get the members
	 */
	#[NoAdminRequired]
	#[CospendUserPermissions(minimumLevel: Application::ACCESS_LEVEL_VIEWER)]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Members'])]
	#[SupportFederatedProject]
	public function getMembers(string $projectId, ?int $lastChanged = null): DataResponse {
		try {
			$members = $this->projectService->getMembers($projectId, null, $lastChanged);
			return new DataResponse($members);
		} catch (ClientException $e) {
			return $this->getResponseFromClientException($e);
		}
	}

	/**
	 * Delete or disable a member
	 *
	 * @param string $projectId Project ID
	 * @param int $memberId Member ID
	 * @return DataResponse<Http::STATUS_OK, '', array{}>|DataResponse<Http::STATUS_NOT_FOUND|Http::STATUS_FAILED_DEPENDENCY, array<string, string>, array{}>
	 *
	 * 200: Member was successfully disabled or deleted
	 * 404: Member does not exist
	 * 424: Failed to delete the member
	 */
	#[NoAdminRequired]
	#[CospendUserPermissions(minimumLevel: Application::ACCESS_LEVEL_MAINTAINER)]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Members'])]
	#[SupportFederatedProject]
	public function deleteMember(string $projectId, int $memberId): DataResponse {
		try {
			$this->projectService->deleteMember($projectId, $memberId);
			return new DataResponse('');
		} catch (ClientException $e) {
			return $this->getResponseFromClientException($e);
		} catch (CospendBasicException $e) {
			return new DataResponse($e->data, Http::STATUS_NOT_FOUND);
		}
	}

	/**
	 * Edit a member
	 *
	 * @param string $projectId Project ID
	 * @param int $memberId Member ID
	 * @param string|null $name New member name
	 * @param float|null $weight New member weight
	 * @param null $activated 'true' to enable the member, 'false' to disable it
	 * @param string|null $color New member color, hexadecimal like `#123456` or `#123`, with or without the leading `#`, empty to reset to the automatic color
	 * @param string|null $userId Nextcloud user ID to link the member with
	 * @return DataResponse<Http::STATUS_OK, ?CospendMember, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FAILED_DEPENDENCY, array<string, string>, array{}>
	 * @throws Exception
	 *
	 * 200: Member was successfully edited (and deleted if it was disabled and wasn't ower of any bill)
	 * 400: Failed to edit the member
	 * 424: Failed to edit the member
	 */
	#[NoAdminRequired]
	#[CospendUserPermissions(minimumLevel: Application::ACCESS_LEVEL_MAINTAINER)]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Members'])]
	#[SupportFederatedProject]
	public function editMember(
		string $projectId, int $memberId, ?string $name = null, ?float $weight = null, $activated = null,
		?string $color = null, ?string $userId = null,
	): DataResponse {
		if ($activated === 'true') {
			$activated = true;
		} elseif ($activated === 'false') {
			$activated = false;
		}
		try {
			$member = $this->projectService->editMember($projectId, $memberId, $name, $userId, $weight, $activated, $color);
			return new DataResponse($member);
		} catch (ClientException $e) {
			return $this->getResponseFromClientException($e);
		} catch (CospendBasicException $e) {
			return new DataResponse($e->data, Http::STATUS_BAD_REQUEST);
		}
	}

	/**
	 * Create a member
	 *
	 * @param string $projectId Project ID
	 * @param string $name Member name
	 * @param string|null $userId Nextcloud user ID to link the member with, this user will then have access to the project
	 * @param float $weight Member weight used to split bills, 0 is allowed for shared account members
	 * @param int $active 1 for an active member, 0 for a disabled one
	 * @param string|null $color Member color, hexadecimal like `#123456` or `#123`, with or without the leading `#`, empty for an automatic color
	 * @return DataResponse<Http::STATUS_OK, CospendMember, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FAILED_DEPENDENCY, array{error: string}, array{}>
	 * @throws Exception
	 *
	 * 200: The member was successfully created
	 * 400: Failed to create the member
	 * 424: Failed to create the member
	 */
	#[NoAdminRequired]
	#[CospendUserPermissions(minimumLevel: Application::ACCESS_LEVEL_MAINTAINER)]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Members'])]
	#[SupportFederatedProject]
	public function createMember(
		string $projectId, string $name, ?string $userId = null, float $weight = 1,
		int $active = 1, ?string $color = null,
	): DataResponse {
		try {
			$member = $this->projectService->createMember($projectId, $name, $weight, $active !== 0, $color, $userId);
			return new DataResponse($member);
		} catch (ClientException $e) {
			return $this->getResponseFromClientException($e);
		} catch (CospendBasicException $e) {
			return new DataResponse($e->data, Http::STATUS_BAD_REQUEST);
		}
	}

	/**
	 * Edit a bill
	 *
	 * @param string $projectId Project ID
	 * @param int $billId Bill ID
	 * @param string|null $date Date of the bill, format YYYY-MM-DD. Required if `timestamp` is not provided
	 * @param string|null $what Description of the bill
	 * @param int|null $payer Member ID of the payer
	 * @param string|null $payedFor Comma-separated list of member IDs the bill is paid for, for example `1,2,3`. Each member ID may appear only once
	 * @param float|null $amount Amount paid by the payer
	 * @param string|null $repeat How the bill repeats, one of: n (never), d (daily), w (weekly), b (bi-weekly), s (semi-monthly), m (monthly), y (yearly)
	 * @param string|null $paymentMode Legacy payment mode ID (single letter)
	 * @param int|null $paymentModeId Payment mode ID
	 * @param int|null $categoryId Category ID
	 * @param int|null $repeatAllActive 1 to automatically include new active members in the repetition
	 * @param string|null $repeatUntil Date until which the bill repeats, format YYYY-MM-DD
	 * @param int|null $timestamp Alternative to `date`, UNIX timestamp in seconds
	 * @param string|null $comment Additional comment for the bill
	 * @param int|null $repeatFreq Repetition frequency, related to the `repeat` value
	 * @param int|null $deleted 1 to move the bill to the trash bin, 0 to restore it
	 * @return DataResponse<Http::STATUS_OK, int, array{}>|DataResponse<Http::STATUS_FAILED_DEPENDENCY, array<string, string>, array{}>
	 *
	 * 200: The bill was successfully edited
	 * 424: Failed to edit the bill
	 * @throws OCSBadRequestException Invalid bill data, the reason is given in the OCS meta message
	 * @throws DoesNotExistException
	 * @throws Exception
	 * @throws MultipleObjectsReturnedException
	 */
	#[NoAdminRequired]
	#[CospendUserPermissions(minimumLevel: Application::ACCESS_LEVEL_PARTICIPANT)]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Bills'])]
	#[SupportFederatedProject]
	public function editBill(
		string $projectId, int $billId, ?string $date = null, ?string $what = null,
		?int $payer = null, ?string $payedFor = null, ?float $amount = null, ?string $repeat = null,
		?string $paymentMode = null, ?int $paymentModeId = null,
		?int $categoryId = null, ?int $repeatAllActive = null, ?string $repeatUntil = null,
		?int $timestamp = null, ?string $comment = null, ?int $repeatFreq = null, ?int $deleted = null,
	): DataResponse {
		try {
			$this->projectService->editBill(
				$projectId, $billId, $date, $what, $payer, $payedFor,
				$amount, $repeat, $paymentMode, $paymentModeId, $categoryId,
				$repeatAllActive, $repeatUntil, $timestamp, $comment, $repeatFreq, $deleted, true
			);
			return new DataResponse($billId);
		} catch (ClientException $e) {
			return $this->getResponseFromClientException($e);
		} catch (CospendBasicException $e) {
			throw new OCSBadRequestException($e->getResponseMessage());
		}
	}

	/**
	 * Edit multiple bills
	 *
	 * @param string $projectId Project ID
	 * @param list<int> $billIds IDs of the bills to edit
	 * @param int|null $categoryId Category ID
	 * @param string|null $date Date of the bill, format YYYY-MM-DD. Required if `timestamp` is not provided
	 * @param string|null $what Description of the bill
	 * @param int|null $payer Member ID of the payer
	 * @param string|null $payedFor Comma-separated list of member IDs the bill is paid for, for example `1,2,3`. Each member ID may appear only once
	 * @param float|null $amount Amount paid by the payer
	 * @param string|null $repeat How the bill repeats, one of: n (never), d (daily), w (weekly), b (bi-weekly), s (semi-monthly), m (monthly), y (yearly)
	 * @param string|null $paymentMode Legacy payment mode ID (single letter)
	 * @param int|null $paymentModeId Payment mode ID
	 * @param int|null $repeatAllActive 1 to automatically include new active members in the repetition
	 * @param string|null $repeatUntil Date until which the bill repeats, format YYYY-MM-DD
	 * @param int|null $timestamp Alternative to `date`, UNIX timestamp in seconds
	 * @param string|null $comment Additional comment for the bill
	 * @param int|null $repeatFreq Repetition frequency, related to the `repeat` value
	 * @param int|null $deleted 1 to move the bills to the trash bin, 0 to restore them
	 * @return DataResponse<Http::STATUS_OK, list<int>, array{}>|DataResponse<Http::STATUS_FAILED_DEPENDENCY, array<string, string>, array{}>
	 *
	 * 200: The bills were successfully edited
	 * 424: Failed to edit the bills
	 * @throws OCSBadRequestException Invalid bill data, the reason is given in the OCS meta message
	 * @throws Exception
	 */
	#[NoAdminRequired]
	#[CospendUserPermissions(minimumLevel: Application::ACCESS_LEVEL_PARTICIPANT)]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Bills'])]
	#[SupportFederatedProject]
	public function editBills(
		string $projectId, array $billIds, ?int $categoryId = null, ?string $date = null,
		?string $what = null, ?int $payer = null, ?string $payedFor = null,
		?float $amount = null, ?string $repeat = null,
		?string $paymentMode = null, ?int $paymentModeId = null,
		?int $repeatAllActive = null, ?string $repeatUntil = null, ?int $timestamp = null,
		?string $comment = null, ?int $repeatFreq = null, ?int $deleted = null,
	): DataResponse {
		try {
			$this->projectService->editBills(
				$projectId, $billIds, $date, $what, $payer, $payedFor,
				$amount, $repeat, $paymentMode, $paymentModeId, $categoryId,
				$repeatAllActive, $repeatUntil, $timestamp, $comment,
				$repeatFreq, $deleted, true
			);
		} catch (ClientException $e) {
			return $this->getResponseFromClientException($e);
		} catch (CospendBasicException $e) {
			throw new OCSBadRequestException($e->getResponseMessage());
		}
		return new DataResponse($billIds);
	}

	/**
	 * Move a bill
	 *
	 * Move a bill from one project to another
	 *
	 * @param string $projectId ID of the source project
	 * @param int $billId ID of the bill to move
	 * @param string $toProjectId ID of the target project
	 * @return DataResponse<Http::STATUS_OK, int, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_NOT_FOUND, array{message: string}, array{}>|DataResponse<Http::STATUS_UNAUTHORIZED, array{message: string}, array{}>
	 * @throws Exception
	 *
	 * 200: The bill was moved successfully
	 * 401: Current user is not allowed to access the source or the target project
	 * 400: Failed to move the bill
	 * 404: The bill to move was not found
	 */
	#[NoAdminRequired]
	#[CospendUserPermissions(minimumLevel: Application::ACCESS_LEVEL_PARTICIPANT)]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Bills'])]
	public function moveBill(string $projectId, int $billId, string $toProjectId): DataResponse {
		$userAccessLevel = $this->localProjectService->getUserMaxAccessLevel($this->userId, $projectId);
		if ($userAccessLevel < Application::ACCESS_LEVEL_PARTICIPANT) {
			return new DataResponse(['message' => $this->l->t('You are not allowed to access the source project')], Http::STATUS_UNAUTHORIZED);
		}
		$userAccessLevel = $this->localProjectService->getUserMaxAccessLevel($this->userId, $toProjectId);
		if ($userAccessLevel < Application::ACCESS_LEVEL_PARTICIPANT) {
			return new DataResponse(['message' => $this->l->t('You are not allowed to access the target project')], Http::STATUS_UNAUTHORIZED);
		}

		// get current bill from mapper for the activity manager
		$oldBillObj = $this->billMapper->getBillEntity($projectId, $billId);
		if ($oldBillObj === null) {
			return new DataResponse(['message' => $this->l->t('The bill was not found')], Http::STATUS_NOT_FOUND);
		}

		// update the bill information
		$result = $this->localProjectService->moveBill($projectId, $billId, $toProjectId);

		if (!isset($result['inserted_id'])) {
			return new DataResponse($result, Http::STATUS_BAD_REQUEST);
		}

		$newBillObj = $this->billMapper->find($result['inserted_id']);

		// add delete activity record
		$this->activityManager->triggerEvent(
			ActivityManager::COSPEND_OBJECT_BILL,
			$oldBillObj,
			ActivityManager::SUBJECT_BILL_DELETE,
			['author' => $this->userId],
		);

		// add create activity record
		$this->activityManager->triggerEvent(
			ActivityManager::COSPEND_OBJECT_BILL,
			$newBillObj,
			ActivityManager::SUBJECT_BILL_CREATE,
			['author' => $this->userId],
		);

		return new DataResponse($result['inserted_id']);
	}

	/**
	 * Repeat a bill
	 *
	 * Trigger bill repetition for a specific bill
	 *
	 * @param string $projectId Project ID
	 * @param int $billId Bill ID
	 * @return DataResponse<Http::STATUS_OK, list<array{new_bill_id: int, date_orig: string, date_repeat: string, what: string, project_name: string}>, array{}>|DataResponse<Http::STATUS_NOT_FOUND|Http::STATUS_FAILED_DEPENDENCY, array<string, string>, array{}>
	 *
	 * 200: The bill was successfully repeated
	 * 404: The bill was not found
	 * 424: Failed to repeat the bill
	 */
	#[NoAdminRequired]
	#[CospendUserPermissions(minimumLevel: Application::ACCESS_LEVEL_PARTICIPANT)]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Bills'])]
	#[SupportFederatedProject]
	public function repeatBill(string $projectId, int $billId): DataResponse {
		try {
			$result = $this->projectService->repeatBill($projectId, $billId);
			return new DataResponse($result);
		} catch (ClientException $e) {
			return $this->getResponseFromClientException($e);
		} catch (CospendBasicException $e) {
			return new DataResponse($e->data, Http::STATUS_NOT_FOUND);
		}
	}

	/**
	 * Create a bill
	 *
	 * @param string $projectId Project ID
	 * @param string|null $date Date of the bill, format YYYY-MM-DD. Required if `timestamp` is not provided
	 * @param string|null $what Description of the bill
	 * @param int|null $payer Member ID of the payer
	 * @param string|null $payedFor Comma-separated list of member IDs the bill is paid for, for example `1,2,3`. Each member ID may appear only once
	 * @param float|null $amount Amount paid by the payer
	 * @param string|null $repeat How the bill repeats, one of: n (never), d (daily), w (weekly), b (bi-weekly), s (semi-monthly), m (monthly), y (yearly)
	 * @param string|null $paymentMode Legacy payment mode ID (single letter)
	 * @param int|null $paymentModeId Payment mode ID
	 * @param int|null $categoryId Category ID
	 * @param int $repeatAllActive 1 to automatically include new active members in the repetition
	 * @param string|null $repeatUntil Date until which the bill repeats, format YYYY-MM-DD
	 * @param int|null $timestamp Alternative to `date`, UNIX timestamp in seconds
	 * @param string|null $comment Additional comment for the bill
	 * @param int|null $repeatFreq Repetition frequency, related to the `repeat` value
	 * @return DataResponse<Http::STATUS_OK, int, array{}>|DataResponse<Http::STATUS_FAILED_DEPENDENCY, array<string, string>, array{}>
	 *
	 * 200: The bill was successfully created
	 * 424: Failed to create the bill
	 * @throws OCSBadRequestException Invalid bill data, the reason is given in the OCS meta message
	 * @throws Exception
	 */
	#[NoAdminRequired]
	#[CospendUserPermissions(minimumLevel: Application::ACCESS_LEVEL_PARTICIPANT)]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Bills'])]
	#[SupportFederatedProject]
	public function createBill(
		string $projectId, ?string $date = null, ?string $what = null, ?int $payer = null, ?string $payedFor = null,
		?float $amount = null, ?string $repeat = null, ?string $paymentMode = null, ?int $paymentModeId = null,
		?int $categoryId = null, int $repeatAllActive = 0, ?string $repeatUntil = null, ?int $timestamp = null,
		?string $comment = null, ?int $repeatFreq = null,
	): DataResponse {
		try {
			$newBillId = $this->projectService->createBill(
				$projectId, $date, $what, $payer, $payedFor, $amount,
				$repeat, $paymentMode, $paymentModeId, $categoryId, $repeatAllActive,
				$repeatUntil, $timestamp, $comment, $repeatFreq, 0, true
			);
			return new DataResponse($newBillId);
		} catch (ClientException $e) {
			return $this->getResponseFromClientException($e);
		} catch (CospendBasicException $e) {
			throw new OCSBadRequestException($e->getResponseMessage());
		}
	}

	/**
	 * Clear the trash bin
	 *
	 * @param string $projectId Project ID
	 * @return DataResponse<Http::STATUS_OK, '', array{}>|DataResponse<Http::STATUS_FAILED_DEPENDENCY, array<string, string>, array{}>
	 *
	 * 200: The trash bin was successfully cleared
	 * 424: Failed to clear the trash bin
	 */
	#[NoAdminRequired]
	#[CospendUserPermissions(minimumLevel: Application::ACCESS_LEVEL_PARTICIPANT)]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Bills'])]
	#[SupportFederatedProject]
	public function clearTrashBin(string $projectId): DataResponse {
		try {
			$this->projectService->clearTrashBin($projectId);
			return new DataResponse('');
		} catch (ClientException $e) {
			return $this->getResponseFromClientException($e);
		}
	}

	/**
	 * Delete a bill
	 *
	 * @param string $projectId Project ID
	 * @param int $billId Bill ID
	 * @param bool $moveToTrash True to move the bill to the trash bin, false to delete it permanently
	 * @return DataResponse<Http::STATUS_OK, '', array{}>|DataResponse<Http::STATUS_NOT_FOUND|Http::STATUS_FORBIDDEN|Http::STATUS_FAILED_DEPENDENCY, array<string, string>, array{}>
	 * @throws DoesNotExistException
	 * @throws Exception
	 * @throws MultipleObjectsReturnedException
	 *
	 * 200: The bill was successfully deleted
	 * 403: Deleting bills is not allowed on this project
	 * 404: The bill was not found
	 * 424: Failed to delete the bill
	 */
	#[NoAdminRequired]
	#[CospendUserPermissions(minimumLevel: Application::ACCESS_LEVEL_PARTICIPANT)]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Bills'])]
	#[SupportFederatedProject]
	public function deleteBill(string $projectId, int $billId, bool $moveToTrash = true): DataResponse {
		try {
			$this->projectService->deleteBill($projectId, $billId, false, $moveToTrash, true);
			return new DataResponse('');
		} catch (ClientException $e) {
			return $this->getResponseFromClientException($e);
		} catch (CospendBasicException $e) {
			if ($e->getCode() === Http::STATUS_FORBIDDEN) {
				return new DataResponse($e->data, Http::STATUS_FORBIDDEN);
			}
			return new DataResponse($e->data, Http::STATUS_NOT_FOUND);
		}
	}

	/**
	 * Delete multiple bills
	 *
	 * @param string $projectId Project ID
	 * @param list<int> $billIds IDs of the bills to delete
	 * @param bool $moveToTrash True to move the bills to the trash bin, false to delete them permanently
	 * @return DataResponse<Http::STATUS_OK, '', array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_FAILED_DEPENDENCY, array<string, string>, array{}>
	 * @throws DoesNotExistException
	 * @throws Exception
	 * @throws MultipleObjectsReturnedException
	 *
	 * 200: Bills were successfully deleted
	 * 403: Deleting bills is not allowed on this project
	 * 404: The bill was not found
	 * 424: Failed to delete the bills
	 */
	#[NoAdminRequired]
	#[CospendUserPermissions(minimumLevel: Application::ACCESS_LEVEL_PARTICIPANT)]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Bills'])]
	#[SupportFederatedProject]
	public function deleteBills(string $projectId, array $billIds, bool $moveToTrash = true): DataResponse {
		try {
			$this->projectService->deleteBills($projectId, $billIds, $moveToTrash);
			return new DataResponse('');
		} catch (ClientException $e) {
			return $this->getResponseFromClientException($e);
		} catch (CospendBasicException $e) {
			if ($e->getCode() === Http::STATUS_FORBIDDEN) {
				return new DataResponse($e->data, Http::STATUS_FORBIDDEN);
			}
			return new DataResponse($e->data, Http::STATUS_NOT_FOUND);
		}
	}

	/**
	 * Get a project's bill list
	 *
	 * @param string $projectId Project ID
	 * @param int|null $lastChanged Only return bills whose last changed timestamp is after this UNIX timestamp
	 * @param int|null $offset Offset of the first returned bill in the filtered list
	 * @param int<1, 500>|null $limit Maximum number of returned bills, capped to 500
	 * @param bool $reverse Reverse the bill order, from oldest to newest instead of newest to oldest
	 * @param int|null $payerId Filter bills paid by this member ID
	 * @param int|null $categoryId Filter bills with this category ID
	 * @param int|null $paymentModeId Filter bills with this payment mode ID
	 * @param int|null $includeBillId Always include this bill ID in the returned list, even when it does not match the filters
	 * @param string|null $searchTerm Search term matched against the bill description and comment
	 * @param int|null $deleted 1 to get the bills from the trash bin instead of the normal bill list
	 * @param int|null $memberId bills this member paid or is among the owers of
	 * @return DataResponse<Http::STATUS_OK, array{nb_bills: int, allBillIds: list<int>, timestamp: int, bills: list<CospendBill>}, array{}>|DataResponse<Http::STATUS_FAILED_DEPENDENCY, array<string, string>, array{}>
	 *
	 * 200: The bill list
	 * 424: Failed to get the bills
	 */
	#[NoAdminRequired]
	#[CospendUserPermissions(minimumLevel: Application::ACCESS_LEVEL_VIEWER)]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Bills'])]
	#[SupportFederatedProject]
	public function getBills(
		string $projectId, ?int $lastChanged = null, ?int $offset = 0, ?int $limit = null, bool $reverse = false,
		?int $payerId = null, ?int $categoryId = null, ?int $paymentModeId = null, ?int $includeBillId = null,
		?string $searchTerm = null, ?int $deleted = 0, ?int $memberId = null,
	): DataResponse {
		// Nextcloud core already rejects limit values outside [1, 500] in the request dispatcher,
		// keep the cap as a safety net in case that core behavior changes
		if ($limit !== null) {
			$limit = min($limit, 500);
		}
		try {
			return new DataResponse(
				$this->projectService->getBills(
					$projectId, $lastChanged, $offset, $limit, $reverse, $payerId, $categoryId,
					$paymentModeId, $includeBillId, $searchTerm, $deleted, $memberId
				)
			);
		} catch (ClientException $e) {
			return $this->getResponseFromClientException($e);
		}
	}

	/**
	 * Get a bill
	 *
	 * @param string $projectId Project ID
	 * @param int $billId Bill ID
	 * @return DataResponse<Http::STATUS_OK, CospendBill, array{}>|DataResponse<Http::STATUS_NOT_FOUND|Http::STATUS_FAILED_DEPENDENCY, array<string, string>, array{}>
	 *
	 * 200: The bill was successfully obtained
	 * 404: The bill was not found
	 * 424: Failed to get the bill
	 */
	#[NoAdminRequired]
	#[CospendUserPermissions(minimumLevel: Application::ACCESS_LEVEL_VIEWER)]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Bills'])]
	#[SupportFederatedProject]
	public function getBill(string $projectId, int $billId): DataResponse {
		try {
			return new DataResponse($this->projectService->getBill($projectId, $billId));
		} catch (ClientException $e) {
			return $this->getResponseFromClientException($e);
		} catch (CospendBasicException $e) {
			return new DataResponse(['error' => 'bill not found'], Http::STATUS_NOT_FOUND);
		}
	}

	/**
	 * Edit a shared access level
	 *
	 * @param string $projectId Project ID
	 * @param int $shId Share ID
	 * @param int $accessLevel Access level: 0 (none), 1 (viewer), 2 (participant), 3 (maintainer), 4 (admin)
	 * @return DataResponse<Http::STATUS_OK, 'OK', array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_UNAUTHORIZED, array{message: string}, array{}>
	 * @throws Exception
	 *
	 * 200: The shared access level was successfully edited
	 * 401: The current user cannot set this access level
	 * 400: Failed to edit the access level
	 */
	#[NoAdminRequired]
	#[CospendUserPermissions(minimumLevel: Application::ACCESS_LEVEL_PARTICIPANT)]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Sharing'])]
	public function editSharedAccessLevel(string $projectId, int $shId, int $accessLevel): DataResponse {
		$result = $this->localProjectService->editShareAccessLevel($projectId, $shId, $this->userId, $accessLevel);
		if (isset($result['success'])) {
			return new DataResponse('OK');
		} elseif (isset($result['unauthorized'])) {
			return new DataResponse(['message' => $result['message']], Http::STATUS_UNAUTHORIZED);
		} else {
			return new DataResponse($result, Http::STATUS_BAD_REQUEST);
		}
	}

	/**
	 * Edit a shared access
	 *
	 * @param string $projectId Project ID
	 * @param int $shId Share ID
	 * @param string|null $label New share label
	 * @param string|null $password New share password, for public link shares
	 * @return DataResponse<Http::STATUS_OK, 'OK', array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_UNAUTHORIZED|Http::STATUS_FAILED_DEPENDENCY, array{message: string}, array{}>
	 * @throws DoesNotExistException
	 * @throws Exception
	 * @throws MultipleObjectsReturnedException
	 *
	 * 200: The shared access was successfully edited
	 * 401: The current user is not allowed to edit this shared access
	 * 400: Failed to edit the access level
	 * 424: Failed to edit the shared access
	 */
	#[NoAdminRequired]
	#[CospendUserPermissions(minimumLevel: Application::ACCESS_LEVEL_PARTICIPANT)]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Sharing'])]
	public function editSharedAccess(string $projectId, int $shId, ?string $label = null, ?string $password = null): DataResponse {
		$result = $this->localProjectService->editShareAccess($projectId, $shId, $this->userId, $label, $password);
		if (isset($result['success'])) {
			return new DataResponse('OK');
		} elseif (isset($result['unauthorized'])) {
			return new DataResponse(['message' => $result['message']], Http::STATUS_UNAUTHORIZED);
		}
		return new DataResponse($result, Http::STATUS_BAD_REQUEST);
	}

	/**
	 * Create a payment mode
	 *
	 * @param string $projectId Project ID
	 * @param string $name Payment mode name
	 * @param string|null $icon Payment mode icon (emoji)
	 * @param string $color Payment mode color, hexadecimal like `#123456`
	 * @param int|null $order Position in the manual sort order
	 * @return DataResponse<Http::STATUS_OK, int, array{}>|DataResponse<Http::STATUS_FAILED_DEPENDENCY, array<string, string>, array{}>
	 *
	 * 200: Payment mode was successfully created
	 * 424: Failed to create the payment mode
	 */
	#[NoAdminRequired]
	#[CospendUserPermissions(minimumLevel: Application::ACCESS_LEVEL_MAINTAINER)]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Payment-modes'])]
	#[SupportFederatedProject]
	public function createPaymentMode(string $projectId, string $name, ?string $icon, string $color, ?int $order = 0): DataResponse {
		try {
			$insertedId = $this->projectService->createPaymentMode($projectId, $name, $icon, $color, $order);
			return new DataResponse($insertedId);
		} catch (ClientException $e) {
			return $this->getResponseFromClientException($e);
		}
	}

	/**
	 * Edit a payment mode
	 *
	 * @param string $projectId Project ID
	 * @param int $pmId Payment mode ID
	 * @param string|null $name New payment mode name
	 * @param string|null $icon New payment mode icon
	 * @param string|null $color New payment mode color
	 * @return DataResponse<Http::STATUS_OK, CospendPaymentMode, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FAILED_DEPENDENCY, array<string, string>, array{}>
	 * @throws DoesNotExistException
	 * @throws Exception
	 * @throws MultipleObjectsReturnedException
	 *
	 * 200: The payment mode was successfully edited
	 * 400: Failed to edit the payment mode
	 * 424: Failed to edit the payment mode
	 */
	#[NoAdminRequired]
	#[CospendUserPermissions(minimumLevel: Application::ACCESS_LEVEL_MAINTAINER)]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Payment-modes'])]
	#[SupportFederatedProject]
	public function editPaymentMode(
		string $projectId, int $pmId, ?string $name = null, ?string $icon = null, ?string $color = null,
	): DataResponse {
		try {
			$pm = $this->projectService->editPaymentMode($projectId, $pmId, $name, $icon, $color);
			return new DataResponse($pm);
		} catch (ClientException $e) {
			return $this->getResponseFromClientException($e);
		} catch (CospendBasicException $e) {
			return new DataResponse($e->data, Http::STATUS_BAD_REQUEST);
		}
	}

	/**
	 * Save payment modes order
	 *
	 * @param string $projectId Project ID
	 * @param list<array{order: int, id: int}> $order Array of objects, each object contains the order number and the payment mode ID
	 * @return DataResponse<Http::STATUS_OK, '', array{}>|DataResponse<Http::STATUS_FAILED_DEPENDENCY, array<string, string>, array{}>
	 * @throws DoesNotExistException
	 * @throws Exception
	 * @throws MultipleObjectsReturnedException
	 *
	 * 200: The payment mode order was successfully saved
	 * 424: Failed to save the payment mode order
	 */
	#[NoAdminRequired]
	#[CospendUserPermissions(minimumLevel: Application::ACCESS_LEVEL_MAINTAINER)]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Payment-modes'])]
	#[SupportFederatedProject]
	public function savePaymentModeOrder(string $projectId, array $order): DataResponse {
		try {
			$this->projectService->savePaymentModeOrder($projectId, $order);
			return new DataResponse('');
		} catch (ClientException $e) {
			return $this->getResponseFromClientException($e);
		}
	}

	/**
	 * Delete a payment mode
	 *
	 * @param string $projectId Project ID
	 * @param int $pmId Payment mode ID
	 * @return DataResponse<Http::STATUS_OK, '', array{}>|DataResponse<Http::STATUS_FAILED_DEPENDENCY, array<string, string>, array{}>
	 * @throws DoesNotExistException
	 * @throws Exception
	 * @throws MultipleObjectsReturnedException
	 *
	 * 200: The payment mode was successfully deleted
	 * 424: Failed to delete the payment mode
	 */
	#[NoAdminRequired]
	#[CospendUserPermissions(minimumLevel: Application::ACCESS_LEVEL_MAINTAINER)]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Payment-modes'])]
	#[SupportFederatedProject]
	public function deletePaymentMode(string $projectId, int $pmId): DataResponse {
		try {
			$this->projectService->deletePaymentMode($projectId, $pmId);
			return new DataResponse('');
		} catch (ClientException $e) {
			return $this->getResponseFromClientException($e);
		}
	}

	/**
	 * Create a category
	 *
	 * @param string $projectId Project ID
	 * @param string $name Category name
	 * @param string|null $icon Category icon (emoji)
	 * @param string $color Category color, hexadecimal like `#123456`
	 * @param int|null $order Position in the manual sort order
	 * @return DataResponse<Http::STATUS_OK, int, array{}>|DataResponse<Http::STATUS_FAILED_DEPENDENCY, array<string, string>, array{}>
	 * @throws Exception
	 *
	 * 200: The category was successfully created
	 * 424: Failed to create the category
	 */
	#[NoAdminRequired]
	#[CospendUserPermissions(minimumLevel: Application::ACCESS_LEVEL_MAINTAINER)]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Categories'])]
	#[SupportFederatedProject]
	public function createCategory(string $projectId, string $name, ?string $icon, string $color, ?int $order = 0): DataResponse {
		try {
			$insertedId = $this->projectService->createCategory($projectId, $name, $icon, $color, $order);
			return new DataResponse($insertedId);
		} catch (ClientException $e) {
			return $this->getResponseFromClientException($e);
		}
	}

	/**
	 * Edit a category
	 *
	 * @param string $projectId Project ID
	 * @param int $categoryId Category ID
	 * @param string|null $name New category name
	 * @param string|null $icon New category icon
	 * @param string|null $color New category color
	 * @return DataResponse<Http::STATUS_OK, CospendCategory, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FAILED_DEPENDENCY, array<string, string>, array{}>
	 * @throws DoesNotExistException
	 * @throws Exception
	 * @throws MultipleObjectsReturnedException
	 *
	 * 200: The category was successfully edited
	 * 400: Failed to edit the category
	 * 424: Failed to edit the category
	 */
	#[NoAdminRequired]
	#[CospendUserPermissions(minimumLevel: Application::ACCESS_LEVEL_MAINTAINER)]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Categories'])]
	#[SupportFederatedProject]
	public function editCategory(
		string $projectId, int $categoryId, ?string $name = null, ?string $icon = null, ?string $color = null,
	): DataResponse {
		try {
			$category = $this->projectService->editCategory($projectId, $categoryId, $name, $icon, $color);
			return new DataResponse($category);
		} catch (ClientException $e) {
			return $this->getResponseFromClientException($e);
		} catch (CospendBasicException $e) {
			return new DataResponse($e->data, Http::STATUS_BAD_REQUEST);
		}
	}

	/**
	 * Save categories order
	 *
	 * @param string $projectId Project ID
	 * @param list<array{order: int, id: int}> $order Array of objects, each containing a category ID and its new order
	 * @return DataResponse<Http::STATUS_OK, true, array{}>|DataResponse<Http::STATUS_FAILED_DEPENDENCY, array<string, string>, array{}>
	 * @throws DoesNotExistException
	 * @throws Exception
	 * @throws MultipleObjectsReturnedException
	 *
	 * 200: The category order was successfully saved
	 * 424: Failed to save the category order
	 */
	#[NoAdminRequired]
	#[CospendUserPermissions(minimumLevel: Application::ACCESS_LEVEL_MAINTAINER)]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Categories'])]
	#[SupportFederatedProject]
	public function saveCategoryOrder(string $projectId, array $order): DataResponse {
		try {
			$this->projectService->saveCategoryOrder($projectId, $order);
			return new DataResponse(true);
		} catch (ClientException $e) {
			return $this->getResponseFromClientException($e);
		}
	}

	/**
	 * Delete a category
	 *
	 * @param string $projectId Project ID
	 * @param int $categoryId Category ID
	 * @return DataResponse<Http::STATUS_OK, '', array{}>|DataResponse<Http::STATUS_FAILED_DEPENDENCY, array<string, string>, array{}>
	 * @throws DoesNotExistException
	 * @throws Exception
	 * @throws MultipleObjectsReturnedException
	 *
	 * 200: The category was successfully deleted
	 * 424: Failed to delete the category
	 */
	#[NoAdminRequired]
	#[CospendUserPermissions(minimumLevel: Application::ACCESS_LEVEL_MAINTAINER)]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Categories'])]
	#[SupportFederatedProject]
	public function deleteCategory(string $projectId, int $categoryId): DataResponse {
		try {
			$this->projectService->deleteCategory($projectId, $categoryId);
			return new DataResponse('');
		} catch (ClientException $e) {
			return $this->getResponseFromClientException($e);
		}
	}

	/**
	 * Create a currency
	 *
	 * @param string $projectId Project ID
	 * @param string $name Currency name
	 * @param float $rate Exchange rate to convert this currency amount to the project main currency
	 * @return DataResponse<Http::STATUS_OK, int, array{}>|DataResponse<Http::STATUS_FAILED_DEPENDENCY, array<string, string>, array{}>
	 * @throws Exception
	 *
	 * 200: The currency was successfully created
	 * 424: Failed to create the currency
	 */
	#[NoAdminRequired]
	#[CospendUserPermissions(minimumLevel: Application::ACCESS_LEVEL_MAINTAINER)]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Currencies'])]
	#[SupportFederatedProject]
	public function createCurrency(string $projectId, string $name, float $rate): DataResponse {
		try {
			$insertedId = $this->projectService->createCurrency($projectId, $name, $rate);
			return new DataResponse($insertedId);
		} catch (ClientException $e) {
			return $this->getResponseFromClientException($e);
		}
	}

	/**
	 * Edit a currency
	 *
	 * @param string $projectId Project ID
	 * @param int $currencyId Currency ID
	 * @param string $name New currency name
	 * @param float $rate New exchange rate
	 * @return DataResponse<Http::STATUS_OK, CospendCurrency, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_NOT_FOUND|Http::STATUS_FAILED_DEPENDENCY, array<string, string>, array{}>
	 *
	 * 200: The currency was successfully edited
	 * 400: Failed to edit the currency
	 * 404: The currency was not found
	 * 424: Failed to edit the currency
	 */
	#[NoAdminRequired]
	#[CospendUserPermissions(minimumLevel: Application::ACCESS_LEVEL_MAINTAINER)]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Currencies'])]
	#[SupportFederatedProject]
	public function editCurrency(string $projectId, int $currencyId, string $name, float $rate): DataResponse {
		try {
			$currency = $this->projectService->editCurrency($projectId, $currencyId, $name, $rate);
			return new DataResponse($currency);
		} catch (ClientException $e) {
			return $this->getResponseFromClientException($e);
		} catch (CospendBasicException $e) {
			if ($e->getCode() == Http::STATUS_NOT_FOUND) {
				return new DataResponse($e->data, Http::STATUS_NOT_FOUND);
			}
			return new DataResponse($e->data, Http::STATUS_BAD_REQUEST);
		}
	}

	/**
	 * Delete a currency
	 *
	 * @param string $projectId Project ID
	 * @param int $currencyId Currency ID
	 * @return DataResponse<Http::STATUS_OK, '', array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FAILED_DEPENDENCY, array<string, string>, array{}>
	 * @throws Exception
	 *                   * @throws MultipleObjectsReturnedException
	 *
	 * 200: The currency was successfully deleted
	 * 400: Failed to delete the currency
	 * 424: Failed to delete the currency
	 */
	#[NoAdminRequired]
	#[CospendUserPermissions(minimumLevel: Application::ACCESS_LEVEL_MAINTAINER)]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Currencies'])]
	#[SupportFederatedProject]
	public function deleteCurrency(string $projectId, int $currencyId): DataResponse {
		try {
			$this->projectService->deleteCurrency($projectId, $currencyId);
			return new DataResponse('');
		} catch (ClientException $e) {
			return $this->getResponseFromClientException($e);
		} catch (CospendBasicException $e) {
			return new DataResponse($e->data, Http::STATUS_BAD_REQUEST);
		}
	}

	/**
	 * Create a federated user share
	 *
	 * @param string $projectId Project ID
	 * @param string $userCloudId Federated cloud ID of the user to share the project with
	 * @param int $accessLevel Access level: 0 (none), 1 (viewer), 2 (participant), 3 (maintainer), 4 (admin)
	 * @param bool $manuallyAdded Whether the share is manually created (1) or automatically generated when a federation invitation is accepted (0)
	 * @return DataResponse<Http::STATUS_OK, CospendUserShare, array{}>|DataResponse<Http::STATUS_BAD_REQUEST, array{error: string}, array{}>
	 * @throws Exception
	 * @throws DoesNotExistException
	 * @throws MultipleObjectsReturnedException
	 *
	 * 200: The federated share was successfully created
	 * 400: Failed to create the federated share
	 */
	#[NoAdminRequired]
	#[CospendUserPermissions(minimumLevel: Application::ACCESS_LEVEL_PARTICIPANT)]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Sharing'])]
	public function createFederatedShare(
		string $projectId, string $userCloudId, int $accessLevel = 2,
		bool $manuallyAdded = true,
	): DataResponse {
		try {
			$share = $this->localProjectService->createFederatedShare($projectId, $userCloudId, $this->userId, $accessLevel, $manuallyAdded);
			$jsonShare = $this->localProjectService->sanitizeJsonShare($share->jsonSerialize(), $share->getAccessLevel());
			return new DataResponse($jsonShare);
		} catch (CospendBasicException $e) {
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}
	}

	/**
	 * Delete a federated share (unshare)
	 *
	 * @param string $projectId Project ID
	 * @param int $shId Share ID
	 * @return DataResponse<Http::STATUS_OK, '', array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_UNAUTHORIZED, array{message: string}, array{}>
	 * @throws DoesNotExistException
	 * @throws Exception
	 * @throws MultipleObjectsReturnedException
	 *
	 * 200: The federated share was successfully deleted
	 * 400: Failed to delete the user share
	 */
	#[NoAdminRequired]
	#[CospendUserPermissions(minimumLevel: Application::ACCESS_LEVEL_PARTICIPANT)]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Sharing'])]
	public function deleteFederatedShare(string $projectId, int $shId): DataResponse {
		try {
			$this->localProjectService->deleteFederatedShare($projectId, $shId, $this->userId);
			return new DataResponse('');
		} catch (CospendBasicException $e) {
			$status = $e->getCode() === Http::STATUS_UNAUTHORIZED ? Http::STATUS_UNAUTHORIZED : Http::STATUS_BAD_REQUEST;
			return new DataResponse(['message' => $e->getMessage()], $status);
		}
	}

	/**
	 * Create a user share
	 *
	 * @param string $projectId Project ID
	 * @param string $userId Nextcloud user ID to share the project with
	 * @param int $accessLevel Access level: 0 (none), 1 (viewer), 2 (participant), 3 (maintainer), 4 (admin)
	 * @param bool $manuallyAdded Whether the share is manually created (1) or automatically generated when a federation invitation is accepted (0)
	 * @return DataResponse<Http::STATUS_OK, CospendUserShare, array{}>|DataResponse<Http::STATUS_BAD_REQUEST, array<string, string>, array{}>
	 * @throws CospendBasicException
	 * @throws DoesNotExistException
	 * @throws Exception
	 * @throws MultipleObjectsReturnedException
	 *
	 * 200: The user share was successfully created
	 * 400: Failed to create the user share
	 */
	#[NoAdminRequired]
	#[CospendUserPermissions(minimumLevel: Application::ACCESS_LEVEL_PARTICIPANT)]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Sharing'])]
	public function createUserShare(
		string $projectId, string $userId, int $accessLevel = 2,
		bool $manuallyAdded = true,
	): DataResponse {
		$result = $this->localProjectService->createUserShare($projectId, $userId, $this->userId, $accessLevel, $manuallyAdded);
		if (!isset($result['message'])) {
			return new DataResponse($result);
		}
		return new DataResponse($result, Http::STATUS_BAD_REQUEST);
	}

	/**
	 * Delete a user share
	 *
	 * @param string $projectId Project ID
	 * @param int $shId Share ID
	 * @return DataResponse<Http::STATUS_OK, '', array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_UNAUTHORIZED, array{message: string}, array{}>
	 * @throws CospendBasicException
	 * @throws DoesNotExistException
	 * @throws Exception
	 * @throws MultipleObjectsReturnedException
	 *
	 * 200: The user share was successfully deleted
	 * 400: Failed to delete the user share
	 */
	#[NoAdminRequired]
	#[CospendUserPermissions(minimumLevel: Application::ACCESS_LEVEL_PARTICIPANT)]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Sharing'])]
	public function deleteUserShare(string $projectId, int $shId): DataResponse {
		$result = $this->localProjectService->deleteUserShare($projectId, $shId, $this->userId);
		if (isset($result['success'])) {
			return new DataResponse('');
		} elseif (isset($result['unauthorized'])) {
			return new DataResponse(['message' => $result['message']], Http::STATUS_UNAUTHORIZED);
		}
		return new DataResponse($result, Http::STATUS_BAD_REQUEST);
	}

	/**
	 * Create a public share link
	 *
	 * @param string $projectId Project ID
	 * @param string|null $label Label of the public share link
	 * @param string|null $password Optional password to protect the public share link
	 * @param int $accessLevel Access level: 0 (none), 1 (viewer), 2 (participant), 3 (maintainer), 4 (admin)
	 * @return DataResponse<Http::STATUS_OK, CospendPublicShare, array{}>
	 * @throws Exception
	 *
	 * 200: The public share was successfully created
	 */
	#[NoAdminRequired]
	#[CospendUserPermissions(minimumLevel: Application::ACCESS_LEVEL_PARTICIPANT)]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Sharing'])]
	public function createPublicShare(
		string $projectId, ?string $label = null, ?string $password = null, int $accessLevel = 2,
	): DataResponse {
		$result = $this->localProjectService->createPublicShare(
			$projectId, $this->userId, $label, $password, $accessLevel,
		);
		return new DataResponse($result);
	}

	/**
	 * Delete a public share link
	 *
	 * @param string $projectId Project ID
	 * @param int $shId Share ID
	 * @return DataResponse<Http::STATUS_OK, '', array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_UNAUTHORIZED, array{message: string}, array{}>
	 * @throws DoesNotExistException
	 * @throws Exception
	 * @throws MultipleObjectsReturnedException
	 *
	 * 200: The public share was successfully deleted
	 * 400: Failed to delete the public share
	 * 401: The user is not authorized to delete this public share
	 */
	#[NoAdminRequired]
	#[CospendUserPermissions(minimumLevel: Application::ACCESS_LEVEL_PARTICIPANT)]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Sharing'])]
	public function deletePublicShare(string $projectId, int $shId): DataResponse {
		$result = $this->localProjectService->deletePublicShare($projectId, $shId, $this->userId);
		if (isset($result['success'])) {
			return new DataResponse('');
		} elseif (isset($result['unauthorized'])) {
			return new DataResponse(['message' => $result['message']], Http::STATUS_UNAUTHORIZED);
		}
		return new DataResponse($result, Http::STATUS_BAD_REQUEST);
	}

	/**
	 * Create a group share
	 *
	 * @param string $projectId Project ID
	 * @param string $groupId Nextcloud group ID to share the project with
	 * @param int $accessLevel Access level: 0 (none), 1 (viewer), 2 (participant), 3 (maintainer), 4 (admin)
	 * @return DataResponse<Http::STATUS_OK, CospendGroupShare, array{}>|DataResponse<Http::STATUS_BAD_REQUEST, array<string, string>, array{}>
	 * @throws Exception
	 * @throws MultipleObjectsReturnedException
	 *
	 * 200: The group share was successfully created
	 * 400: Failed to create the group share
	 */
	#[NoAdminRequired]
	#[CospendUserPermissions(minimumLevel: Application::ACCESS_LEVEL_PARTICIPANT)]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Sharing'])]
	public function createGroupShare(string $projectId, string $groupId, int $accessLevel = 2): DataResponse {
		$result = $this->localProjectService->createGroupShare($projectId, $groupId, $this->userId, $accessLevel);
		if (!isset($result['message'])) {
			return new DataResponse($result);
		}
		return new DataResponse($result, Http::STATUS_BAD_REQUEST);
	}

	/**
	 * Delete a group share
	 *
	 * @param string $projectId Project ID
	 * @param int $shId Share ID
	 * @return DataResponse<Http::STATUS_OK, '', array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_UNAUTHORIZED, array{message: string}, array{}>
	 * @throws DoesNotExistException
	 * @throws Exception
	 * @throws MultipleObjectsReturnedException
	 *
	 * 200: The group share was successfully deleted
	 * 400: Failed to delete the group share
	 */
	#[NoAdminRequired]
	#[CospendUserPermissions(minimumLevel: Application::ACCESS_LEVEL_PARTICIPANT)]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Sharing'])]
	public function deleteGroupShare(string $projectId, int $shId): DataResponse {
		$result = $this->localProjectService->deleteGroupShare($projectId, $shId, $this->userId);
		if (isset($result['success'])) {
			return new DataResponse('');
		} elseif (isset($result['unauthorized'])) {
			return new DataResponse(['message' => $result['message']], Http::STATUS_UNAUTHORIZED);
		}
		return new DataResponse($result, Http::STATUS_BAD_REQUEST);
	}

	/**
	 * Create a circle share
	 *
	 * @param string $projectId Project ID
	 * @param string $circleId Circle (team) ID to share the project with
	 * @param int $accessLevel Access level: 0 (none), 1 (viewer), 2 (participant), 3 (maintainer), 4 (admin)
	 * @return DataResponse<Http::STATUS_OK, CospendCircleShare, array{}>|DataResponse<Http::STATUS_BAD_REQUEST, array<string, string>, array{}>
	 * @throws Exception
	 * @throws MultipleObjectsReturnedException
	 *
	 * 200: The circle share was successfully created
	 * 400: Failed to create the circle share
	 */
	#[NoAdminRequired]
	#[CospendUserPermissions(minimumLevel: Application::ACCESS_LEVEL_PARTICIPANT)]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Sharing'])]
	public function createCircleShare(string $projectId, string $circleId, int $accessLevel = 2): DataResponse {
		$result = $this->localProjectService->createCircleShare($projectId, $circleId, $this->userId, $accessLevel);
		if (!isset($result['message'])) {
			return new DataResponse($result);
		}
		return new DataResponse($result, Http::STATUS_BAD_REQUEST);
	}

	/**
	 * Delete a circle share
	 *
	 * @param string $projectId Project ID
	 * @param int $shId Share ID
	 * @return DataResponse<Http::STATUS_OK, '', array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_UNAUTHORIZED, array{message: string}, array{}>
	 * @throws DoesNotExistException
	 * @throws Exception
	 * @throws MultipleObjectsReturnedException
	 *
	 * 200: The circle share was successfully deleted
	 * 400: Failed to delete the circle share
	 */
	#[NoAdminRequired]
	#[CospendUserPermissions(minimumLevel: Application::ACCESS_LEVEL_PARTICIPANT)]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Sharing'])]
	public function deleteCircleShare(string $projectId, int $shId): DataResponse {
		$result = $this->localProjectService->deleteCircleShare($projectId, $shId, $this->userId);
		if (isset($result['success'])) {
			return new DataResponse('');
		} elseif (isset($result['unauthorized'])) {
			return new DataResponse(['message' => $result['message']], Http::STATUS_UNAUTHORIZED);
		}
		return new DataResponse($result, Http::STATUS_BAD_REQUEST);
	}

	/**
	 * Get or create file share
	 *
	 * Get or create a public file share from a node path
	 *
	 * @param string $path Path of the file to share, relative to the user's files
	 * @return DataResponse<Http::STATUS_OK, array{token: string}, array{}>|DataResponse<Http::STATUS_UNAUTHORIZED, array{message: string}, array{}>
	 * @throws InvalidPathException
	 * @throws NotFoundException
	 * @throws NotPermittedException
	 * @throws NoUserException
	 *
	 * 200: The file share token
	 */
	#[NoAdminRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Sharing'])]
	public function getPublicFileShare(string $path): DataResponse {
		if (str_contains($path, '..')) {
			return new DataResponse(['message' => $this->l->t('Access denied')], Http::STATUS_UNAUTHORIZED);
		}
		$cleanPath = $path;
		$userFolder = $this->root->getUserFolder($this->userId);
		if (!$userFolder->nodeExists($cleanPath)) {
			return new DataResponse(['message' => $this->l->t('Access denied')], Http::STATUS_UNAUTHORIZED);
		}
		$file = $userFolder->get($cleanPath);
		if (!($file instanceof File)) {
			return new DataResponse(['message' => $this->l->t('Access denied')], Http::STATUS_UNAUTHORIZED);
		}
		if (!$file->isShareable()) {
			return new DataResponse(['message' => $this->l->t('Access denied')], Http::STATUS_UNAUTHORIZED);
		}
		$shares = $this->shareManager->getSharesBy($this->userId,
			IShare::TYPE_LINK, $file, false, 1, 0);
		if (count($shares) > 0) {
			foreach ($shares as $share) {
				if ($share->getPassword() === null) {
					$token = $share->getToken();
					break;
				}
			}
		} else {
			$share = $this->shareManager->newShare();
			$share->setNode($file);
			$share->setPermissions(Constants::PERMISSION_READ);
			$share->setShareType(IShare::TYPE_LINK);
			$share->setSharedBy($this->userId);
			$share = $this->shareManager->createShare($share);
			$token = $share->getToken();
		}
		return new DataResponse(['token' => $token]);
	}

	/**
	 * Export settlement plan
	 *
	 * Export settlement plan as CSV
	 *
	 * @param string $projectId Project ID
	 * @param int|null $centeredOn Center the settlement on this member ID, all suggested transactions will involve this member
	 * @param int|null $maxTimestamp Only consider bills before this UNIX timestamp, so balances are back to zero at this date
	 * @return DataResponse<Http::STATUS_OK, array{path: string}, array{}>|DataResponse<Http::STATUS_BAD_REQUEST, array{message: string}, array{}>
	 * @throws InvalidPathException
	 * @throws NoUserException
	 * @throws NotFoundException
	 * @throws NotPermittedException
	 * @throws LockedException
	 *
	 * 200: The settlement plan was successfully exported, the CSV file path is returned
	 * 400: Failed to export the settlement plan
	 */
	#[NoAdminRequired]
	#[CospendUserPermissions(minimumLevel: Application::ACCESS_LEVEL_VIEWER)]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Projects'])]
	#[SupportFederatedProject]
	public function exportCsvSettlement(string $projectId, ?int $centeredOn = null, ?int $maxTimestamp = null): DataResponse {
		$settlement = $this->projectService->getProjectSettlement($projectId, $centeredOn, $maxTimestamp);
		$members = $this->projectService->getMembers($projectId);
		$result = $this->cospendService->exportCsvSettlement($projectId, $this->userId, $settlement, $members);
		if (isset($result['path'])) {
			return new DataResponse(['path' => $result['path']]);
		}
		return new DataResponse(['message' => $result['message']], Http::STATUS_BAD_REQUEST);
	}

	/**
	 * Export statistics
	 *
	 * Export statistics to CSV
	 *
	 * @param string $projectId Project ID
	 * @param int|null $tsMin Only consider bills whose date is after this UNIX timestamp
	 * @param int|null $tsMax Only consider bills whose date is before this UNIX timestamp
	 * @param int|null $paymentModeId Only consider bills with this payment mode ID
	 * @param int|null $category Only consider bills with this category ID
	 * @param float|null $amountMin Only consider bills with an amount greater than this
	 * @param float|null $amountMax Only consider bills with an amount lower than this
	 * @param int $showDisabled '1' to include disabled members in the statistics, '0' to exclude them
	 * @param int|null $currencyId Convert the statistics values to this currency ID
	 * @return DataResponse<Http::STATUS_OK, array{path: string}, array{}>|DataResponse<Http::STATUS_BAD_REQUEST, array{message: string}, array{}>
	 * @throws Exception
	 * @throws InvalidPathException
	 * @throws LockedException
	 * @throws NoUserException
	 * @throws NotFoundException
	 * @throws NotPermittedException
	 *
	 * 200: The statistics were successfully exported, the CSV file path is returned
	 * 400: Failed to export the statistics
	 */
	#[NoAdminRequired]
	#[CospendUserPermissions(minimumLevel: Application::ACCESS_LEVEL_VIEWER)]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Projects'])]
	#[SupportFederatedProject]
	public function exportCsvStatistics(
		string $projectId, ?int $tsMin = null, ?int $tsMax = null,
		?int $paymentModeId = null, ?int $category = null,
		?float $amountMin = null, ?float $amountMax = null,
		int $showDisabled = 1, ?int $currencyId = null,
	): DataResponse {
		$statistics = $this->projectService->getStatistics($projectId, $tsMin, $tsMax, $paymentModeId, $category, $amountMin, $amountMax, $showDisabled !== 0, $currencyId);
		$result = $this->cospendService->exportCsvStatistics($projectId, $this->userId, $statistics);
		if (isset($result['path'])) {
			return new DataResponse(['path' => $result['path']]);
		}
		return new DataResponse(['message' => $result['message']], Http::STATUS_BAD_REQUEST);
	}

	/**
	 * Export project
	 *
	 * Export project to CSV
	 *
	 * @param string $projectId Project ID
	 * @param string|null $name Target file name (with optional path), relative to the user's files
	 * @return DataResponse<Http::STATUS_OK, array{path: string}, array{}>|DataResponse<Http::STATUS_BAD_REQUEST, array<string, string>, array{}>
	 *
	 * @throws DoesNotExistException
	 * @throws Exception
	 * @throws InvalidPathException
	 * @throws LockedException
	 * @throws MultipleObjectsReturnedException
	 * @throws NoUserException
	 * @throws NotFoundException
	 * @throws NotPermittedException
	 *
	 * 200: The project was successfully exported, the CSV file path is returned
	 * 400: Failed to export the project
	 */
	#[NoAdminRequired]
	#[CospendUserPermissions(minimumLevel: Application::ACCESS_LEVEL_VIEWER)]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Projects'])]
	#[SupportFederatedProject]
	public function exportCsvProject(string $projectId, ?string $name = null): DataResponse {
		try {
			$projectInfo = $this->projectService->getProjectInfoWithAccessLevel($projectId, $this->userId);
			$bills = $this->projectService->getBills($projectId, deleted: null);
			$result = $this->cospendService->exportCsvProject($projectId, $this->userId, $projectInfo, $bills['bills'], $name);
		} catch (CospendBasicException $e) {
			return new DataResponse($e->data, Http::STATUS_BAD_REQUEST);
		}
		if (isset($result['path'])) {
			return new DataResponse(['path' => $result['path']]);
		}
		return new DataResponse(['message' => $result['message']], Http::STATUS_BAD_REQUEST);
	}

	/**
	 * Export project in a readable CSV file
	 *
	 * Export the project bills to a human readable CSV file: one line per person sharing in a bill,
	 * names instead of IDs and the paid, spent and balance values of each member at the end
	 *
	 * @param string $projectId Project ID
	 * @param string|null $name Target file name (with optional path), relative to the user's files
	 * @return DataResponse<Http::STATUS_OK, array{path: string}, array{}>|DataResponse<Http::STATUS_BAD_REQUEST, array<string, string>, array{}>
	 *
	 * @throws DoesNotExistException
	 * @throws Exception
	 * @throws InvalidPathException
	 * @throws LockedException
	 * @throws MultipleObjectsReturnedException
	 * @throws NoUserException
	 * @throws NotFoundException
	 * @throws NotPermittedException
	 *
	 * 200: The project was successfully exported, the CSV file path is returned
	 * 400: Failed to export the project
	 */
	#[NoAdminRequired]
	#[CospendUserPermissions(minimumLevel: Application::ACCESS_LEVEL_VIEWER)]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Projects'])]
	#[SupportFederatedProject]
	public function exportCsvProjectReadable(string $projectId, ?string $name = null): DataResponse {
		try {
			$projectInfo = $this->projectService->getProjectInfoWithAccessLevel($projectId, $this->userId);
			$bills = $this->projectService->getBills($projectId);
			$statistics = $this->projectService->getStatistics($projectId);
			$result = $this->cospendService->exportCsvProjectReadable(
				$projectId, $this->userId, $projectInfo, $bills['bills'], $statistics['stats'], $name
			);
		} catch (CospendBasicException $e) {
			return new DataResponse($e->data, Http::STATUS_BAD_REQUEST);
		}
		if (isset($result['path'])) {
			return new DataResponse(['path' => $result['path']]);
		}
		return new DataResponse(['message' => $result['message']], Http::STATUS_BAD_REQUEST);
	}

	/**
	 * Import project
	 *
	 * Import a project from a Cospend CSV file
	 *
	 * @param string $path Path of the Cospend CSV file in the user's files
	 * @return DataResponse<Http::STATUS_OK, CospendFullProjectInfo, array{}>|DataResponse<Http::STATUS_BAD_REQUEST, array{message: string}, array{}>
	 * @throws Exception
	 * @throws NoUserException
	 * @throws NotFoundException
	 * @throws NotPermittedException
	 * @throws \Throwable
	 *
	 * 200: The project was successfully imported
	 * 400: Failed to import the project
	 */
	#[NoAdminRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Projects'])]
	public function importCsvProject(string $path): DataResponse {
		$result = $this->cospendService->importCsvProject($path, $this->userId);
		if (isset($result['project_id'])) {
			$projInfo = $this->localProjectService->getProjectInfoForAccessLevel($result['project_id'], Application::ACCESS_LEVEL_ADMIN);
			return new DataResponse($projInfo);
		}
		return new DataResponse(['message' => $result['message']], Http::STATUS_BAD_REQUEST);
	}

	/**
	 * Import a SplitWise project
	 *
	 * Import a project from a SplitWise CSV file
	 *
	 * @param string $path Path of the SplitWise CSV file in the user's files
	 * @return DataResponse<Http::STATUS_OK, CospendFullProjectInfo, array{}>|DataResponse<Http::STATUS_BAD_REQUEST, array{message: string}, array{}>
	 * @throws Exception
	 * @throws NoUserException
	 * @throws NotFoundException
	 * @throws NotPermittedException
	 *
	 * 200: The project was successfully imported
	 * 400: Failed to import the project
	 */
	#[NoAdminRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Projects'])]
	public function importSWProject(string $path): DataResponse {
		$result = $this->cospendService->importSWProject($path, $this->userId);
		if (isset($result['project_id'])) {
			$projInfo = $this->localProjectService->getProjectInfoForAccessLevel($result['project_id'], Application::ACCESS_LEVEL_ADMIN);
			return new DataResponse($projInfo);
		}
		return new DataResponse(['message' => $result['message']], Http::STATUS_BAD_REQUEST);
	}

	/**
	 * Ping
	 *
	 * Used by MoneyBuster to check if weblogin is valid
	 *
	 * @return DataResponse<Http::STATUS_OK, list<?string>, array{}>
	 *
	 * 200: Weblogin is valid, the current user ID is returned
	 */
	#[NoAdminRequired]
	public function ping(): DataResponse {
		return new DataResponse([$this->userId]);
	}
}
