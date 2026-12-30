<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Cospend\Controller;

use DateTime;
use OCA\Cospend\Activity\ActivityManager;
use OCA\Cospend\AppInfo\Application;
use OCA\Cospend\Attribute\CospendPublicAuth;
use OCA\Cospend\Db\BillMapper;
use OCA\Cospend\Db\ShareMapper;
use OCA\Cospend\Exception\CospendBasicException;
use OCA\Cospend\ResponseDefinitions;
use OCA\Cospend\Service\LocalProjectService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\BruteForceProtection;
use OCP\AppFramework\Http\Attribute\CORS;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCS\OCSBadRequestException;
use OCP\AppFramework\OCSController;
use OCP\DB\Exception;
use OCP\IL10N;
use OCP\IRequest;

/**
 * @psalm-import-type CospendBill from ResponseDefinitions
 * @psalm-import-type CospendFullPublicProjectInfo from ResponseDefinitions
 * @psalm-import-type CospendProjectSettlement from ResponseDefinitions
 * @psalm-import-type CospendProjectStatistics from ResponseDefinitions
 * @psalm-import-type CospendMember from ResponseDefinitions
 * @psalm-import-type CospendCurrency from ResponseDefinitions
 * @psalm-import-type CospendPaymentMode from ResponseDefinitions
 * @psalm-import-type CospendCategory from ResponseDefinitions
 */
class PublicApiController extends OCSController {

	public string $projectId;

	public function __construct(
		string $appName,
		IRequest $request,
		private IL10N $trans,
		private BillMapper $billMapper,
		private ShareMapper $shareMapper,
		private LocalProjectService $localProjectService,
		private ActivityManager $activityManager,
	) {
		parent::__construct($appName, $request, 'PUT, POST, GET, DELETE, PATCH, OPTIONS');
	}

	/**
	 * Delete a project
	 *
	 * @param string $token Project share token
	 * @return DataResponse<Http::STATUS_OK|Http::STATUS_NOT_FOUND, array<string, string>, array{}>
	 *
	 * 200: The project was successfully deleted
	 * 404: The project was not found
	 */
	#[NoAdminRequired]
	#[PublicPage]
	#[CORS]
	#[CospendPublicAuth(minimumLevel: Application::ACCESS_LEVEL_ADMIN)]
	#[BruteForceProtection(action: 'CospendPublicDeleteProject')]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Public-API_Projects'])]
	public function publicDeleteProject(string $token): DataResponse {
		try {
			$this->localProjectService->deleteProject($this->projectId);
			return new DataResponse(['message' => 'DELETED']);
		} catch (CospendBasicException $e) {
			return new DataResponse($e->data, Http::STATUS_NOT_FOUND);
		}
	}

	/**
	 * Clear the trash bin
	 *
	 * @param string $token Project share token
	 * @return DataResponse<Http::STATUS_OK, '', array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_BAD_REQUEST, array<string, string>, array{}>
	 *
	 * 200: The trash bin was successfully cleared
	 * 403: Deleting bills is not allowed on this project
	 * 400: Failed to clear the trash bin
	 */
	#[NoAdminRequired]
	#[PublicPage]
	#[CORS]
	#[CospendPublicAuth(minimumLevel: Application::ACCESS_LEVEL_PARTICIPANT)]
	#[BruteForceProtection(action: 'CospendPublicClearTrashBin')]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Public-API_Projects'])]
	public function publicClearTrashBin(string $token): DataResponse {
		try {
			$this->localProjectService->clearTrashBin($this->projectId);
			return new DataResponse('');
		} catch (CospendBasicException $e) {
			if ($e->getCode() === Http::STATUS_FORBIDDEN) {
				return new DataResponse($e->data, Http::STATUS_FORBIDDEN);
			}
			return new DataResponse($e->data, Http::STATUS_BAD_REQUEST);
		} catch (\Exception|\Throwable $e) {
			return new DataResponse('', Http::STATUS_BAD_REQUEST);
		}
	}

	/**
	 * Delete a bill
	 *
	 * @param string $token Project share token
	 * @param int $billId Bill ID
	 * @param bool $moveToTrash True to move the bill to the trash bin, false to delete it permanently
	 * @return DataResponse<Http::STATUS_OK, '', array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, array<string, string>, array{}>
	 * @throws DoesNotExistException
	 * @throws Exception
	 * @throws MultipleObjectsReturnedException
	 *
	 * 200: The bill was successfully deleted
	 * 403: Deleting bills is not allowed on this project
	 * 404: The bill was not found
	 */
	#[NoAdminRequired]
	#[PublicPage]
	#[CORS]
	#[CospendPublicAuth(minimumLevel: Application::ACCESS_LEVEL_PARTICIPANT)]
	#[BruteForceProtection(action: 'CospendPublicDeleteBill')]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Public-API_Bills'])]
	public function publicDeleteBill(string $token, int $billId, bool $moveToTrash = true): DataResponse {
		$share = $this->shareMapper->getLinkOrFederatedShareByToken($token);
		$billObj = null;
		if ($this->billMapper->getBill($this->projectId, $billId) !== null) {
			$billObj = $this->billMapper->find($billId);
		}

		try {
			$this->localProjectService->deleteBill($this->projectId, $billId, false, $moveToTrash);
			if (!is_null($billObj)) {
				$this->activityManager->triggerEvent(
					ActivityManager::COSPEND_OBJECT_BILL, $billObj,
					ActivityManager::SUBJECT_BILL_DELETE,
					['share_label' => $share->getLabel()],
				);
			}
			return new DataResponse('');
		} catch (CospendBasicException $e) {
			if ($e->getCode() === Http::STATUS_NOT_FOUND) {
				return new DataResponse($e->data, Http::STATUS_NOT_FOUND);
			}
			return new DataResponse($e->data, Http::STATUS_FORBIDDEN);
		}
	}

	/**
	 * Delete multiple bills
	 *
	 * @param string $token Project share token
	 * @param list<int> $billIds IDs of the bills to delete
	 * @param bool $moveToTrash True to move the bills to the trash bin, false to delete them permanently
	 * @return DataResponse<Http::STATUS_OK, '', array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, array<string, string>, array{}>
	 * @throws DoesNotExistException
	 * @throws Exception
	 * @throws MultipleObjectsReturnedException
	 *
	 * 200: The bills were successfully deleted
	 * 403: Deleting bills is not allowed on this project
	 * 404: A bill was not found
	 */
	#[NoAdminRequired]
	#[PublicPage]
	#[CORS]
	#[CospendPublicAuth(minimumLevel: Application::ACCESS_LEVEL_PARTICIPANT)]
	#[BruteForceProtection(action: 'CospendPublicDeleteBills')]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Public-API_Bills'])]
	public function publicDeleteBills(string $token, array $billIds, bool $moveToTrash = true): DataResponse {
		$share = $this->shareMapper->getLinkOrFederatedShareByToken($token);
		foreach ($billIds as $billId) {
			if ($this->billMapper->getBill($this->projectId, $billId) === null) {
				return new DataResponse([], Http::STATUS_NOT_FOUND);
			}
		}

		foreach ($billIds as $billId) {
			$billObj = $this->billMapper->find($billId);
			try {
				$this->localProjectService->deleteBill($this->projectId, $billId, false, $moveToTrash);
				$this->activityManager->triggerEvent(
					ActivityManager::COSPEND_OBJECT_BILL, $billObj,
					ActivityManager::SUBJECT_BILL_DELETE,
					['share_label' => $share->getLabel()],
				);
			} catch (CospendBasicException $e) {
				if ($e->getCode() === Http::STATUS_NOT_FOUND) {
					return new DataResponse($e->data, Http::STATUS_NOT_FOUND);
				}
				return new DataResponse($e->data, Http::STATUS_FORBIDDEN);
			}
		}
		return new DataResponse('');
	}

	/**
	 * Get project information
	 *
	 * @param string $token Project share token
	 * @return DataResponse<Http::STATUS_OK, CospendFullPublicProjectInfo, array{}>|DataResponse<Http::STATUS_NOT_FOUND, array{message: string}, array{}>
	 * @throws CospendBasicException
	 * @throws DoesNotExistException
	 * @throws Exception
	 * @throws MultipleObjectsReturnedException
	 *
	 * 200: Project info
	 * 404: The project was not found
	 */
	#[NoAdminRequired]
	#[PublicPage]
	#[CORS]
	#[CospendPublicAuth(minimumLevel: Application::ACCESS_LEVEL_VIEWER)]
	#[BruteForceProtection(action: 'CospendPublicProjectInfo')]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Public-API_Projects'])]
	public function publicGetProjectInfo(string $token): DataResponse {
		$share = $this->shareMapper->getLinkOrFederatedShareByToken($token);
		try {
			$projectInfo = $this->localProjectService->getProjectInfoForAccessLevel($share->getProjectId(), $share->getAccessLevel());
		} catch (CospendBasicException $e) {
			return new DataResponse(['message' => $this->trans->t('Project not found')], Http::STATUS_NOT_FOUND);
		}
		unset($projectInfo['userid']);
		return new DataResponse($projectInfo);
	}

	/**
	 * Get statistics data
	 *
	 * @param string $token Project share token
	 * @param int|null $tsMin Only consider bills whose date is after this UNIX timestamp
	 * @param int|null $tsMax Only consider bills whose date is before this UNIX timestamp
	 * @param int|null $paymentModeId Only consider bills with this payment mode ID
	 * @param int|null $categoryId Only consider bills with this category ID
	 * @param float|null $amountMin Only consider bills with an amount greater than this
	 * @param float|null $amountMax Only consider bills with an amount lower than this
	 * @param string $showDisabled '1' to include disabled members in the statistics, '0' to exclude them
	 * @param int|null $currencyId Convert the statistics values to this currency ID
	 * @param int|null $payerId Only consider bills paid by this member ID
	 * @return DataResponse<Http::STATUS_OK, CospendProjectStatistics, array{}>
	 * @throws Exception
	 *
	 * 200: Statistics data
	 */
	#[NoAdminRequired]
	#[PublicPage]
	#[CORS]
	#[CospendPublicAuth(minimumLevel: Application::ACCESS_LEVEL_VIEWER)]
	#[BruteForceProtection(action: 'CospendPublicGetStats')]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Public-API_Projects'])]
	public function publicGetProjectStatistics(
		string $token, ?int $tsMin = null, ?int $tsMax = null,
		?int $paymentModeId = null, ?int $categoryId = null,
		?float $amountMin = null, ?float $amountMax = null,
		string $showDisabled = '1', ?int $currencyId = null, ?int $payerId = null,
	): DataResponse {
		$result = $this->localProjectService->getStatistics(
			$this->projectId, $tsMin, $tsMax,
			$paymentModeId, $categoryId, $amountMin, $amountMax, $showDisabled === '1', $currencyId,
			$payerId
		);
		return new DataResponse($result);
	}

	/**
	 * Get project settlement info
	 *
	 * @param string $token Project share token
	 * @param int|null $centeredOn Center the settlement on this member ID, all suggested transactions will involve this member
	 * @param int|null $maxTimestamp Only consider bills before this UNIX timestamp, so balances are back to zero at this date
	 * @return DataResponse<Http::STATUS_OK, CospendProjectSettlement, array{}>
	 *
	 * 200: Settlement data
	 */
	#[NoAdminRequired]
	#[PublicPage]
	#[CORS]
	#[CospendPublicAuth(minimumLevel: Application::ACCESS_LEVEL_VIEWER)]
	#[BruteForceProtection(action: 'CospendPublicGetSettlement')]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Public-API_Projects'])]
	public function publicGetProjectSettlement(string $token, ?int $centeredOn = null, ?int $maxTimestamp = null): DataResponse {
		$result = $this->localProjectService->getProjectSettlement(
			$this->projectId, $centeredOn, $maxTimestamp
		);
		return new DataResponse($result);
	}

	/**
	 * Get automatic settlement plan
	 *
	 * @param string $token Project share token
	 * @param int|null $centeredOn Center the settlement on this member ID, all suggested transactions will involve this member
	 * @param int $precision Number of decimal digits for the suggested transaction amounts
	 * @param int|null $maxTimestamp Only consider bills before this UNIX timestamp, so balances are back to zero at this date
	 * @return DataResponse<Http::STATUS_OK, '', array{}>|DataResponse<Http::STATUS_FORBIDDEN, array<string, string>, array{}>
	 *
	 * 200: The project was successfully settled
	 * 403: Failed to settle the project
	 */
	#[NoAdminRequired]
	#[PublicPage]
	#[CORS]
	#[CospendPublicAuth(minimumLevel: Application::ACCESS_LEVEL_PARTICIPANT)]
	#[BruteForceProtection(action: 'CospendPublicAutoSettlement')]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Public-API_Projects'])]
	public function publicAutoSettlement(
		string $token, ?int $centeredOn = null, int $precision = 2, ?int $maxTimestamp = null,
	): DataResponse {
		try {
			$this->localProjectService->autoSettlement(
				$this->projectId, $centeredOn, $precision, $maxTimestamp
			);
			return new DataResponse('');
		} catch (CospendBasicException $e) {
			return new DataResponse($e->data, Http::STATUS_FORBIDDEN);
		} catch (\Throwable $e) {
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		}
	}

	/**
	 * Edit a bill
	 *
	 * @param string $token Project share token
	 * @param int $billId Bill ID
	 * @param string|null $date Date of the bill, format YYYY-MM-DD. Required if `timestamp` is not provided
	 * @param string|null $what Description of the bill
	 * @param int|null $payer Member ID of the payer
	 * @param string|null $payedFor Comma-separated list of member IDs the bill is paid for, for example `1,2,3`. Each member ID may appear only once
	 * @param float|null $amount Amount paid by the payer
	 * @param string $repeat How the bill repeats, one of: n (never), d (daily), w (weekly), b (bi-weekly), s (semi-monthly), m (monthly), y (yearly)
	 * @param string|null $paymentMode Legacy payment mode ID (single letter)
	 * @param int|null $paymentModeId Payment mode ID
	 * @param int|null $categoryId Category ID
	 * @param int|null $repeatAllActive 1 to automatically include new active members in the repetition
	 * @param string|null $repeatUntil Date until which the bill repeats, format YYYY-MM-DD
	 * @param int|null $timestamp Alternative to `date`, UNIX timestamp in seconds
	 * @param string|null $comment Additional comment for the bill
	 * @param int|null $repeatFreq Repetition frequency, related to the `repeat` value
	 * @param int|null $deleted 1 to move the bill to the trash bin, 0 to restore it
	 * @return DataResponse<Http::STATUS_OK, int, array{}>
	 *
	 * 200: The bill was successfully edited
	 * @throws OCSBadRequestException Invalid bill data, the reason is given in the OCS meta message
	 * @throws Exception
	 */
	#[NoAdminRequired]
	#[PublicPage]
	#[CORS]
	#[CospendPublicAuth(minimumLevel: Application::ACCESS_LEVEL_PARTICIPANT)]
	#[BruteForceProtection(action: 'CospendPublicEditBill')]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Public-API_Bills'])]
	public function publicEditBill(
		string $token, int $billId, ?string $date = null, ?string $what = null,
		?int $payer = null, ?string $payedFor = null, ?float $amount = null, string $repeat = 'n',
		?string $paymentMode = null, ?int $paymentModeId = null,
		?int $categoryId = null, ?int $repeatAllActive = null,
		?string $repeatUntil = null, ?int $timestamp = null, ?string $comment = null,
		?int $repeatFreq = null, ?int $deleted = null,
	): DataResponse {
		$share = $this->shareMapper->getLinkOrFederatedShareByToken($token);
		try {
			$this->localProjectService->editBill(
				$this->projectId, $billId, $date, $what, $payer, $payedFor,
				$amount, $repeat, $paymentMode, $paymentModeId, $categoryId,
				$repeatAllActive, $repeatUntil, $timestamp, $comment, $repeatFreq, $deleted
			);
			$billObj = $this->billMapper->find($billId);
			$this->activityManager->triggerEvent(
				ActivityManager::COSPEND_OBJECT_BILL, $billObj,
				ActivityManager::SUBJECT_BILL_UPDATE,
				['share_label' => $share->getLabel()],
			);

			return new DataResponse($billId);
		} catch (CospendBasicException $e) {
			throw new OCSBadRequestException($e->getResponseMessage());
		} catch (\Throwable $e) {
			throw new OCSBadRequestException($e->getMessage());
		}
	}

	/**
	 * Edit multiple bills
	 *
	 * @param string $token Project share token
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
	 * @return DataResponse<Http::STATUS_OK, list<int>, array{}>
	 *
	 * 200: The bills were successfully edited
	 * @throws OCSBadRequestException Invalid bill data, the reason is given in the OCS meta message
	 * @throws DoesNotExistException
	 * @throws Exception
	 * @throws MultipleObjectsReturnedException
	 */
	#[NoAdminRequired]
	#[PublicPage]
	#[CORS]
	#[CospendPublicAuth(minimumLevel: Application::ACCESS_LEVEL_PARTICIPANT)]
	#[BruteForceProtection(action: 'CospendPublicEditBills')]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Public-API_Bills'])]
	public function publicEditBills(
		string $token, array $billIds, ?int $categoryId = null, ?string $date = null,
		?string $what = null, ?int $payer = null, ?string $payedFor = null, ?float $amount = null,
		?string $repeat = 'n', ?string $paymentMode = null, ?int $paymentModeId = null,
		?int $repeatAllActive = null, ?string $repeatUntil = null, ?int $timestamp = null,
		?string $comment = null, ?int $repeatFreq = null, ?int $deleted = null,
	): DataResponse {
		$share = $this->shareMapper->getLinkOrFederatedShareByToken($token);
		foreach ($billIds as $billId) {
			try {
				$this->localProjectService->editBill(
					$this->projectId, $billId, $date, $what, $payer, $payedFor,
					$amount, $repeat, $paymentMode, $paymentModeId, $categoryId,
					$repeatAllActive, $repeatUntil, $timestamp, $comment, $repeatFreq, $deleted
				);
				$billObj = $this->billMapper->find($billId);
				$this->activityManager->triggerEvent(
					ActivityManager::COSPEND_OBJECT_BILL, $billObj,
					ActivityManager::SUBJECT_BILL_UPDATE,
					['share_label' => $share->getLabel()],
				);
			} catch (CospendBasicException $e) {
				throw new OCSBadRequestException($e->getResponseMessage());
			}
		}
		return new DataResponse($billIds);
	}

	/**
	 * Trigger bill repetition for a specific bill
	 *
	 * @param string $token Project share token
	 * @param int $billId Bill ID
	 * @return DataResponse<Http::STATUS_OK, list<array{new_bill_id: int, date_orig: string, date_repeat: string, what: string, project_name: string}>, array{}>|DataResponse<Http::STATUS_NOT_FOUND, '', array{}>
	 *
	 * 200: The bill was successfully repeated
	 * 404: The bill was not found
	 */
	#[NoAdminRequired]
	#[PublicPage]
	#[CORS]
	#[CospendPublicAuth(minimumLevel: Application::ACCESS_LEVEL_PARTICIPANT)]
	#[BruteForceProtection(action: 'CospendPublicRepeatBill')]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Public-API_Bills'])]
	public function publicRepeatBill(string $token, int $billId): DataResponse {
		$bill = $this->billMapper->getBill($this->projectId, $billId);
		if ($bill === null) {
			return new DataResponse('', Http::STATUS_NOT_FOUND);
		}
		$result = $this->localProjectService->cronRepeatBills($billId);
		return new DataResponse($result);
	}

	/**
	 * Edit a project
	 *
	 * @param string $token Project share token
	 * @param string|null $name New project name
	 * @param string|null $autoExport 'd' (daily), 'w' (weekly), 'm' (monthly) or 'y' (yearly) to enable automatic CSV export, 'n' or null to disable it
	 * @param string|null $currencyName Main project currency name
	 * @param bool|null $deletionDisabled 1 to prevent project members from deleting bills
	 * @param string|null $categorySort Category sort method: 'a' (alphabetical), 'm' (manual), 'mu' (most used), 'ru' (recently used)
	 * @param string|null $paymentModeSort Payment mode sort method, same values as the category sort method
	 * @param int|null $archivedTs UNIX timestamp to archive the project, 0 to unarchive
	 * @return DataResponse<Http::STATUS_OK, '', array{}>|DataResponse<Http::STATUS_BAD_REQUEST, array<string, string>, array{}>
	 *
	 * 200: The project was successfully edited
	 * 400: Failed to edit the project
	 */
	#[NoAdminRequired]
	#[PublicPage]
	#[CORS]
	#[CospendPublicAuth(minimumLevel: Application::ACCESS_LEVEL_ADMIN)]
	#[BruteForceProtection(action: 'CospendPublicEditProject')]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Public-API_Projects'])]
	public function publicEditProject(
		string $token, ?string $name = null,
		?string $autoExport = null, ?string $currencyName = null, ?bool $deletionDisabled = null,
		?string $categorySort = null, ?string $paymentModeSort = null, ?int $archivedTs = null,
	): DataResponse {
		try {
			$this->localProjectService->editProject(
				$this->projectId, $name, null, $autoExport,
				$currencyName, $deletionDisabled, $categorySort, $paymentModeSort, $archivedTs
			);
			return new DataResponse('');
		} catch (CospendBasicException $e) {
			return new DataResponse($e->data, Http::STATUS_BAD_REQUEST);
		}
	}

	/**
	 * Create a bill
	 *
	 * @param string $token Project share token
	 * @param string|null $date Date of the bill, format YYYY-MM-DD. Required if `timestamp` is not provided
	 * @param string|null $what Description of the bill
	 * @param int|null $payer Member ID of the payer
	 * @param string|null $payedFor Comma-separated list of member IDs the bill is paid for, for example `1,2,3`. Each member ID may appear only once
	 * @param float|null $amount Amount paid by the payer
	 * @param string $repeat How the bill repeats, one of: n (never), d (daily), w (weekly), b (bi-weekly), s (semi-monthly), m (monthly), y (yearly)
	 * @param string|null $paymentMode Legacy payment mode ID (single letter)
	 * @param int|null $paymentModeId Payment mode ID
	 * @param int|null $categoryId Category ID
	 * @param int $repeatAllActive 1 to automatically include new active members in the repetition
	 * @param string|null $repeatUntil Date until which the bill repeats, format YYYY-MM-DD
	 * @param int|null $timestamp Alternative to `date`, UNIX timestamp in seconds
	 * @param string|null $comment Additional comment for the bill
	 * @param int|null $repeatFreq Repetition frequency, related to the `repeat` value
	 * @return DataResponse<Http::STATUS_OK, int, array{}>
	 *
	 * 200: The bill was successfully created
	 * @throws OCSBadRequestException Invalid bill data, the reason is given in the OCS meta message
	 * @throws DoesNotExistException
	 * @throws Exception
	 * @throws MultipleObjectsReturnedException
	 */
	#[NoAdminRequired]
	#[PublicPage]
	#[CORS]
	#[CospendPublicAuth(minimumLevel: Application::ACCESS_LEVEL_PARTICIPANT)]
	#[BruteForceProtection(action: 'CospendPublicCreateBill')]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Public-API_Bills'])]
	public function publicCreateBill(
		string $token, ?string $date = null, ?string $what = null, ?int $payer = null,
		?string $payedFor = null, ?float $amount = null, string $repeat = 'n',
		?string $paymentMode = null, ?int $paymentModeId = null,
		?int $categoryId = null, int $repeatAllActive = 0, ?string $repeatUntil = null, ?int $timestamp = null,
		?string $comment = null, ?int $repeatFreq = null,
	): DataResponse {
		$share = $this->shareMapper->getLinkOrFederatedShareByToken($token);
		try {
			$insertedId = $this->localProjectService->createBill(
				$this->projectId, $date, $what, $payer, $payedFor, $amount,
				$repeat, $paymentMode, $paymentModeId, $categoryId, $repeatAllActive,
				$repeatUntil, $timestamp, $comment, $repeatFreq
			);
			$billObj = $this->billMapper->find($insertedId);
			$this->activityManager->triggerEvent(
				ActivityManager::COSPEND_OBJECT_BILL,
				$billObj,
				ActivityManager::SUBJECT_BILL_CREATE,
				['share_label' => $share->getLabel()],
			);
			return new DataResponse($insertedId);
		} catch (CospendBasicException $e) {
			throw new OCSBadRequestException($e->getResponseMessage());
		} catch (\Throwable $e) {
			throw new OCSBadRequestException($e->getMessage());
		}
	}

	/**
	 * Get a project's bill list
	 *
	 * @param string $token Project share token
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
	 * @return DataResponse<Http::STATUS_OK, array{nb_bills: int, allBillIds: list<int>, timestamp: int, bills: list<CospendBill>}, array{}>
	 * @throws Exception
	 *
	 * 200: The bill list
	 */
	#[NoAdminRequired]
	#[PublicPage]
	#[CORS]
	#[CospendPublicAuth(minimumLevel: Application::ACCESS_LEVEL_VIEWER)]
	#[BruteForceProtection(action: 'CospendPublicGetBills')]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Public-API_Bills'])]
	public function publicGetBills(
		string $token, ?int $lastChanged = null, ?int $offset = 0, ?int $limit = null, bool $reverse = false,
		?int $payerId = null, ?int $categoryId = null, ?int $paymentModeId = null, ?int $includeBillId = null,
		?string $searchTerm = null, ?int $deleted = 0, ?int $memberId = null,
	): DataResponse {
		// Nextcloud core already rejects limit values outside [1, 500] in the request dispatcher,
		// keep the cap as a safety net in case that core behavior changes
		if ($limit !== null) {
			$limit = min($limit, 500);
		}
		if ($limit) {
			$bills = $this->billMapper->getBillsWithLimit(
				$this->projectId, null, null,
				null, $paymentModeId, $categoryId, null, null,
				$lastChanged, $limit, $reverse, $offset, $payerId, $includeBillId, $searchTerm, $deleted, $memberId
			);
		} else {
			$bills = $this->billMapper->getBillsClassic(
				$this->projectId, null, null,
				null, $paymentModeId, $categoryId, null, null,
				$lastChanged, null, $reverse, $payerId, $deleted, $memberId
			);
		}
		$billIds = $this->billMapper->getAllBillIds($this->projectId, $deleted);
		$ts = (new DateTime())->getTimestamp();
		$result = [
			'nb_bills' => $this->billMapper->countBills(
				$this->projectId, $payerId, $categoryId, $paymentModeId, $deleted, $memberId
			),
			'bills' => $bills,
			'allBillIds' => $billIds,
			'timestamp' => $ts,
		];
		return new DataResponse($result);
	}

	/**
	 * Get a bill
	 *
	 * Get a bill
	 *
	 * @param string $token Project share token
	 * @param int $billId Bill ID
	 * @return DataResponse<Http::STATUS_OK, CospendBill, array{}>|DataResponse<Http::STATUS_NOT_FOUND, '', array{}>
	 *
	 * 200: The bill was successfully obtained
	 * 404: The bill was not found
	 */
	#[NoAdminRequired]
	#[PublicPage]
	#[CORS]
	#[CospendPublicAuth(minimumLevel: Application::ACCESS_LEVEL_VIEWER)]
	#[BruteForceProtection(action: 'CospendPublicGetBill')]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Public-API_Bills'])]
	public function publicGetBill(string $token, int $billId): DataResponse {
		$dbBillArray = $this->billMapper->getBill($this->projectId, $billId);
		if ($dbBillArray === null) {
			return new DataResponse('', Http::STATUS_NOT_FOUND);
		}
		return new DataResponse($dbBillArray);
	}

	/**
	 * Get a project's member list
	 *
	 * @param string $token Project share token
	 * @param int|null $lastChanged Only return bills whose last changed timestamp is after this UNIX timestamp
	 * @return DataResponse<Http::STATUS_OK, list<CospendMember>, array{}>
	 *
	 * 200: List of members
	 */
	#[NoAdminRequired]
	#[PublicPage]
	#[CORS]
	#[CospendPublicAuth(minimumLevel: Application::ACCESS_LEVEL_VIEWER)]
	#[BruteForceProtection(action: 'CospendPublicGetMembers')]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Public-API_Members'])]
	public function publicGetMembers(string $token, ?int $lastChanged = null): DataResponse {
		$members = $this->localProjectService->getMembers($this->projectId, null, $lastChanged);
		return new DataResponse($members);
	}

	/**
	 * Delete or disable a member
	 *
	 * @param string $token Project share token
	 * @param int $memberId Member ID
	 * @return DataResponse<Http::STATUS_OK, '', array{}>|DataResponse<Http::STATUS_NOT_FOUND, array{error: string}, array{}>
	 *
	 * 200: The member was successfully deleted
	 * 404: The member was not found
	 */
	#[NoAdminRequired]
	#[PublicPage]
	#[CORS]
	#[CospendPublicAuth(minimumLevel: Application::ACCESS_LEVEL_MAINTAINER)]
	#[BruteForceProtection(action: 'CospendPublicDeleteMember')]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Public-API_Members'])]
	public function publicDeleteMember(string $token, int $memberId): DataResponse {
		try {
			$this->localProjectService->deleteMember($this->projectId, $memberId);
			return new DataResponse('');
		} catch (CospendBasicException $e) {
			return new DataResponse($e->data, Http::STATUS_NOT_FOUND);
		}
	}

	/**
	 * Edit a project member
	 *
	 * @param string $token Project share token
	 * @param int $memberId Member ID
	 * @param string|null $name New member name
	 * @param float|null $weight New member weight
	 * @param null $activated 'true' to enable the member, 'false' to disable it
	 * @param string|null $color New member color, hexadecimal like `#123456` or `#123`, with or without the leading `#`, empty to reset to the automatic color
	 * @param string|null $userId Nextcloud user ID to link the member with
	 * @return DataResponse<Http::STATUS_OK, ?CospendMember, array{}>|DataResponse<Http::STATUS_FORBIDDEN, array<string, string>, array{}>
	 *
	 * 200: The member was successfully edited
	 * 403: Failed to edit the member
	 */
	#[NoAdminRequired]
	#[PublicPage]
	#[CORS]
	#[CospendPublicAuth(minimumLevel: Application::ACCESS_LEVEL_MAINTAINER)]
	#[BruteForceProtection(action: 'CospendPublicEditMember')]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Public-API_Members'])]
	public function publicEditMember(
		string $token, int $memberId, ?string $name = null, ?float $weight = null,
		$activated = null, ?string $color = null, ?string $userId = null,
	): DataResponse {
		if ($activated === 'true') {
			$activated = true;
		} elseif ($activated === 'false') {
			$activated = false;
		}
		try {
			$member = $this->localProjectService->editMember(
				$this->projectId, $memberId, $name, $userId, $weight, $activated, $color
			);
			return new DataResponse($member);
		} catch (CospendBasicException $e) {
			return new DataResponse($e->data, Http::STATUS_FORBIDDEN);
		} catch (\Throwable $e) {
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		}
	}

	/**
	 * Create a project member
	 *
	 * @param string $token Project share token
	 * @param string $name Member name
	 * @param float $weight Member weight used to split bills, 0 is allowed for shared account members
	 * @param int $active 1 for an active member, 0 for a disabled one
	 * @param string|null $color Member color, hexadecimal like `#123456` or `#123`, with or without the leading `#`, empty for an automatic color
	 * @param string|null $userId Nextcloud user ID to link the member with, the user's avatar and display name will be used for this member
	 * @return DataResponse<Http::STATUS_OK, CospendMember, array{}>|DataResponse<Http::STATUS_BAD_REQUEST, string, array{}>
	 * @throws Exception
	 *
	 * 200: The member was successfully created
	 * 400: Failed to create the member
	 */
	#[NoAdminRequired]
	#[PublicPage]
	#[CORS]
	#[CospendPublicAuth(minimumLevel: Application::ACCESS_LEVEL_MAINTAINER)]
	#[BruteForceProtection(action: 'CospendPublicCreateMember')]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Public-API_Members'])]
	public function publicCreateMember(
		string $token, string $name, float $weight = 1, int $active = 1,
		?string $color = null, ?string $userId = null,
	): DataResponse {
		try {
			$member = $this->localProjectService->createMember(
				$this->projectId, $name, $weight, $active !== 0, $color, $userId
			);
			return new DataResponse($member);
		} catch (CospendBasicException $e) {
			return new DataResponse($e->data['error'] ?? '', Http::STATUS_BAD_REQUEST);
		}
	}

	/**
	 * Create a payment mode
	 *
	 * @param string $token Project share token
	 * @param string $name Payment mode name
	 * @param string|null $icon Payment mode icon (emoji)
	 * @param string $color Payment mode color, hexadecimal like `#123456`
	 * @param int|null $order Position in the manual sort order
	 * @return DataResponse<Http::STATUS_OK, int, array{}>
	 * @throws Exception
	 *
	 * 200: The payment mode was successfully created
	 */
	#[NoAdminRequired]
	#[PublicPage]
	#[CORS]
	#[CospendPublicAuth(minimumLevel: Application::ACCESS_LEVEL_MAINTAINER)]
	#[BruteForceProtection(action: 'CospendPublicCreatePaymentMode')]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Public-API_Payment-modes'])]
	public function publicCreatePaymentMode(string $token, string $name, ?string $icon, string $color, ?int $order = 0): DataResponse {
		$insertedId = $this->localProjectService->createPaymentMode(
			$this->projectId, $name, $icon, $color, $order
		);
		return new DataResponse($insertedId);
	}

	/**
	 * Edit a payment mode
	 *
	 * @param string $token Project share token
	 * @param int $pmId Payment mode ID
	 * @param string|null $name New payment mode name
	 * @param string|null $icon New payment mode icon
	 * @param string|null $color New payment mode color
	 * @return DataResponse<Http::STATUS_OK, CospendPaymentMode, array{}>|DataResponse<Http::STATUS_FORBIDDEN, array<string, string>, array{}>
	 *
	 * 200: The payment mode was successfully edited
	 * 403: Failed to edit the payment mode
	 */
	#[NoAdminRequired]
	#[PublicPage]
	#[CORS]
	#[CospendPublicAuth(minimumLevel: Application::ACCESS_LEVEL_MAINTAINER)]
	#[BruteForceProtection(action: 'CospendPublicEditPaymentMode')]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Public-API_Payment-modes'])]
	public function publicEditPaymentMode(
		string $token, int $pmId, ?string $name = null, ?string $icon = null, ?string $color = null,
	): DataResponse {
		try {
			$pm = $this->localProjectService->editPaymentMode(
				$this->projectId, $pmId, $name, $icon, $color
			);
			return new DataResponse($pm);
		} catch (CospendBasicException $e) {
			return new DataResponse($e->data, Http::STATUS_FORBIDDEN);
		} catch (\Throwable $e) {
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		}
	}

	/**
	 * Save payment modes order
	 *
	 * @param string $token Project share token
	 * @param list<array{order: int, id: int}> $order Array of objects, each containing a payment mode ID and its new order
	 * @return DataResponse<Http::STATUS_OK, '', array{}>
	 * @throws DoesNotExistException
	 * @throws Exception
	 * @throws MultipleObjectsReturnedException
	 *
	 * 200: The payment mode order was successfully saved
	 */
	#[NoAdminRequired]
	#[PublicPage]
	#[CORS]
	#[CospendPublicAuth(minimumLevel: Application::ACCESS_LEVEL_MAINTAINER)]
	#[BruteForceProtection(action: 'CospendPublicSavePMOrder')]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Public-API_Payment-modes'])]
	public function publicSavePaymentModeOrder(string $token, array $order): DataResponse {
		$this->localProjectService->savePaymentModeOrder($this->projectId, $order);
		return new DataResponse('');
	}

	/**
	 * Delete a payment mode
	 *
	 * @param string $token Project share token
	 * @param int $pmId Payment mode ID
	 * @return DataResponse<Http::STATUS_OK, int, array{}>|DataResponse<Http::STATUS_BAD_REQUEST, array<string, string>, array{}>
	 *
	 * 200: The payment mode was successfully deleted
	 * 400: Failed to delete the payment mode
	 */
	#[NoAdminRequired]
	#[PublicPage]
	#[CORS]
	#[CospendPublicAuth(minimumLevel: Application::ACCESS_LEVEL_MAINTAINER)]
	#[BruteForceProtection(action: 'CospendPublicDeletePM')]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Public-API_Payment-modes'])]
	public function publicDeletePaymentMode(string $token, int $pmId): DataResponse {
		try {
			$this->localProjectService->deletePaymentMode($this->projectId, $pmId);
			return new DataResponse($pmId);
		} catch (\Throwable $e) {
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}
	}

	/**
	 * Create a category
	 *
	 * @param string $token Project share token
	 * @param string $name Category name
	 * @param string|null $icon Category icon (emoji)
	 * @param string $color Category color, hexadecimal like `#123456`
	 * @param int|null $order Position in the manual sort order
	 * @return DataResponse<Http::STATUS_OK, int, array{}>
	 * @throws Exception
	 *
	 * 200: The category was successfully created
	 */
	#[NoAdminRequired]
	#[PublicPage]
	#[CORS]
	#[CospendPublicAuth(minimumLevel: Application::ACCESS_LEVEL_MAINTAINER)]
	#[BruteForceProtection(action: 'CospendPublicCreateCat')]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Public-API_Categories'])]
	public function publicCreateCategory(string $token, string $name, ?string $icon, string $color, ?int $order = 0): DataResponse {
		$insertedId = $this->localProjectService->createCategory(
			$this->projectId, $name, $icon, $color, $order
		);
		return new DataResponse($insertedId);
	}

	/**
	 * Edit a category
	 *
	 * @param string $token Project share token
	 * @param int $categoryId Category ID
	 * @param string|null $name New category name
	 * @param string|null $icon New category icon
	 * @param string|null $color New category color
	 * @return DataResponse<Http::STATUS_OK, CospendCategory, array{}>|DataResponse<Http::STATUS_FORBIDDEN, array<string, string>, array{}>
	 *
	 * 200: The category was successfully edited
	 * 403: Failed to edit the category
	 */
	#[NoAdminRequired]
	#[PublicPage]
	#[CORS]
	#[CospendPublicAuth(minimumLevel: Application::ACCESS_LEVEL_MAINTAINER)]
	#[BruteForceProtection(action: 'CospendPublicEditCat')]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Public-API_Categories'])]
	public function publicEditCategory(
		string $token, int $categoryId,
		?string $name = null, ?string $icon = null, ?string $color = null,
	): DataResponse {
		try {
			$category = $this->localProjectService->editCategory(
				$this->projectId, $categoryId, $name, $icon, $color
			);
			return new DataResponse($category);
		} catch (CospendBasicException $e) {
			return new DataResponse($e->data, Http::STATUS_FORBIDDEN);
		} catch (\Throwable $e) {
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		}
	}

	/**
	 * Save categories order
	 *
	 * @param string $token Project share token
	 * @param list<array{order: int, id: int}> $order Array describing the categories ordering
	 * @return DataResponse<Http::STATUS_OK, '', array{}>|DataResponse<Http::STATUS_BAD_REQUEST, array<string, string>, array{}>
	 *
	 * 200: Categories order is saved
	 * 400: Not saved
	 */
	#[NoAdminRequired]
	#[PublicPage]
	#[CORS]
	#[CospendPublicAuth(minimumLevel: Application::ACCESS_LEVEL_MAINTAINER)]
	#[BruteForceProtection(action: 'CospendPublicSaveCatOrder')]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Public-API_Categories'])]
	public function publicSaveCategoryOrder(string $token, array $order): DataResponse {
		try {
			$this->localProjectService->saveCategoryOrder($this->projectId, $order);
			return new DataResponse('');
		} catch (\Throwable $e) {
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}
	}

	/**
	 * Delete a category
	 *
	 * @param string $token Project share token
	 * @param int $categoryId Category ID
	 * @return DataResponse<Http::STATUS_OK, int, array{}>|DataResponse<Http::STATUS_BAD_REQUEST, array<string, string>, array{}>
	 *
	 * 200: Category is deleted
	 * 400: Category is not deleted
	 */
	#[NoAdminRequired]
	#[PublicPage]
	#[CORS]
	#[CospendPublicAuth(minimumLevel: Application::ACCESS_LEVEL_MAINTAINER)]
	#[BruteForceProtection(action: 'CospendPublicDeleteCat')]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Public-API_Categories'])]
	public function publicDeleteCategory(string $token, int $categoryId): DataResponse {
		try {
			$this->localProjectService->deleteCategory($this->projectId, $categoryId);
			return new DataResponse($categoryId);
		} catch (\Throwable $e) {
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}
	}

	/**
	 * Create a currency
	 *
	 * @param string $token Project share token
	 * @param string $name Currency name
	 * @param float $rate Exchange rate to convert this currency amount to the project main currency
	 * @return DataResponse<Http::STATUS_OK, int, array{}>|DataResponse<Http::STATUS_BAD_REQUEST, array<string, string>, array{}>
	 *
	 * 200: The currency was successfully created
	 * 400: Failed to create the currency
	 */
	#[NoAdminRequired]
	#[PublicPage]
	#[CORS]
	#[CospendPublicAuth(minimumLevel: Application::ACCESS_LEVEL_MAINTAINER)]
	#[BruteForceProtection(action: 'CospendPublicCreateCur')]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Public-API_Currencies'])]
	public function publicCreateCurrency(string $token, string $name, float $rate): DataResponse {
		try {
			$result = $this->localProjectService->createCurrency($this->projectId, $name, $rate);
			return new DataResponse($result);
		} catch (\Throwable $e) {
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}
	}

	/**
	 * Edit a currency
	 *
	 * @param string $token Project share token
	 * @param int $currencyId Currency ID
	 * @param string $name New currency name
	 * @param float $rate New exchange rate
	 * @return DataResponse<Http::STATUS_OK, CospendCurrency, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_BAD_REQUEST, array<string, string>, array{}>
	 * @throws Exception
	 * @throws MultipleObjectsReturnedException
	 *
	 * 200: The currency was successfully edited
	 * 403: Not allowed to edit this currency
	 * 404: The currency was not found
	 * 400: Failed to edit the currency
	 */
	#[NoAdminRequired]
	#[PublicPage]
	#[CORS]
	#[CospendPublicAuth(minimumLevel: Application::ACCESS_LEVEL_MAINTAINER)]
	#[BruteForceProtection(action: 'CospendPublicEditCur')]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Public-API_Currencies'])]
	public function publicEditCurrency(string $token, int $currencyId, string $name, float $rate): DataResponse {
		try {
			$currency = $this->localProjectService->editCurrency(
				$this->projectId, $currencyId, $name, $rate
			);
			return new DataResponse($currency);
		} catch (CospendBasicException $e) {
			if ($e->getCode() == Http::STATUS_FORBIDDEN) {
				return new DataResponse($e->data, Http::STATUS_FORBIDDEN);
			} elseif ($e->getCode() == Http::STATUS_NOT_FOUND) {
				return new DataResponse($e->data, Http::STATUS_NOT_FOUND);
			}
			return new DataResponse($e->data, Http::STATUS_BAD_REQUEST);
		}
	}

	/**
	 * Delete a currency
	 *
	 * @param string $token Project share token
	 * @param int $currencyId Currency ID
	 * @return DataResponse<Http::STATUS_OK, '', array{}>|DataResponse<Http::STATUS_BAD_REQUEST, array<string, string>, array{}>
	 *
	 * 200: The currency was successfully deleted
	 * 400: Failed to delete the currency
	 */
	#[NoAdminRequired]
	#[PublicPage]
	#[CORS]
	#[CospendPublicAuth(minimumLevel: Application::ACCESS_LEVEL_MAINTAINER)]
	#[BruteForceProtection(action: 'CospendPublicDeleteCur')]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['Public-API_Currencies'])]
	public function publicDeleteCurrency(string $token, int $currencyId): DataResponse {
		try {
			$this->localProjectService->deleteCurrency($this->projectId, $currencyId);
			return new DataResponse('');
		} catch (CospendBasicException $e) {
			return new DataResponse($e->data, Http::STATUS_BAD_REQUEST);
		} catch (\Throwable $e) {
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}
	}
}
