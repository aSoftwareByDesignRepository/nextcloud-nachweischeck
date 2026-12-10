<?php

declare(strict_types=1);

/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Scoped partner API (FM-09): every route lives under
 * /api/portal/{token}/… where the token is the session bearer. Reads
 * resolve the session via PortalAuthGuard; mutations require the
 * `X-NW-Portal: 1` header AND re-validate the session inside the
 * write transaction (FM-Z5). Foreign-scope entities collapse into
 * the uniform 404; dead sessions into the uniform 401 (NN-05).
 */

namespace OCA\NachweisCheck\Controller;

use OCA\NachweisCheck\Exception\ValidationException;
use OCA\NachweisCheck\Service\PortalAuthGuard;
use OCA\NachweisCheck\Service\PortalSubmissionService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

class PortalApiController extends Controller
{
	public function __construct(
		string $appName,
		IRequest $request,
		private readonly PortalAuthGuard $guard,
		private readonly PortalSubmissionService $submissions,
	) {
		parent::__construct($appName, $request);
	}

	#[PublicPage]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function overview(string $token): JSONResponse
	{
		['partner' => $partner] = $this->guard->resolvePartner($token);
		return $this->ok($this->submissions->overview($partner));
	}

	#[PublicPage]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function createReport(string $token): JSONResponse
	{
		$this->guard->requirePortalHeader();
		$apId = (int)$this->request->getParam('ap_id', 0);
		$period = $this->strParam('period', '');
		$summary = $this->strParam('summary', '');
		$outcome = $this->strParam('outcome', '');
		$created = $this->guard->inWriteTx($token, fn($partner) => $this->submissions->createReport($partner, $apId, $period, $summary, $outcome));
		return $this->ok($created, Http::STATUS_CREATED);
	}

	#[PublicPage]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function deleteReport(string $token, int $id): JSONResponse
	{
		$this->guard->requirePortalHeader();
		$this->guard->inWriteTx($token, function ($partner) use ($id): void {
			$this->submissions->deleteReport($partner, $id);
		});
		return $this->ok(['id' => $id, 'deleted' => true]);
	}

	#[PublicPage]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function uploadDoc(string $token): JSONResponse
	{
		$this->guard->requirePortalHeader();
		$file = $this->request->getUploadedFile('file');
		if ($file === null || !isset($file['tmp_name']) || !is_string($file['tmp_name']) || $file['tmp_name'] === '') {
			throw new ValidationException(['file' => 'A file upload is required.']);
		}
		$tmpPath = $file['tmp_name'];
		$clientName = isset($file['name']) && is_string($file['name']) ? $file['name'] : 'upload';
		$label = $this->request->getParam('label');
		$created = $this->guard->inWriteTx($token, fn($partner) => $this->submissions->uploadDoc(
			$partner,
			$tmpPath,
			$clientName,
			is_string($label) ? $label : null,
		));
		return $this->ok($created, Http::STATUS_CREATED);
	}

	#[PublicPage]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function deleteDoc(string $token, int $id): JSONResponse
	{
		$this->guard->requirePortalHeader();
		$this->guard->inWriteTx($token, function ($partner) use ($id): void {
			$this->submissions->deleteDoc($partner, $id);
		});
		return $this->ok(['id' => $id, 'deleted' => true]);
	}

	private function ok(mixed $data, int $status = Http::STATUS_OK): JSONResponse
	{
		return new JSONResponse(['success' => true, 'data' => $data], $status);
	}

	private function strParam(string $name, string $default): string
	{
		$v = $this->request->getParam($name, $default);
		return is_string($v) ? $v : $default;
	}
}
