<?php

declare(strict_types=1);

/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Planning surface (Slice 1): project description (FM-03) and typed
 * project documents (FM-04). Reads are member-scoped (requireView, so
 * auditor grants included); writes are project-admin — the `lead` role
 * that shares this gate arrives with FM-06 (Slice 2), and until then the
 * stricter admin gate is the honest subset.
 */

namespace OCA\NachweisCheck\Controller;

use OCA\NachweisCheck\Service\AccessDoorService;
use OCA\NachweisCheck\Service\PermissionService;
use OCA\NachweisCheck\Service\ProjectDescriptionService;
use OCA\NachweisCheck\Service\ProjectDocumentService;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;

class ProjectPlanningApiController extends NwApiController
{
	public function __construct(
		string $appName, IRequest $request, IUserSession $userSession,
		AccessDoorService $door, PermissionService $perm,
		private readonly ProjectDescriptionService $descriptions,
		private readonly ProjectDocumentService $documents,
	) {
		parent::__construct($appName, $request, $userSession, $door, $perm);
	}

	#[NoAdminRequired]
	public function getDescription(int $projectId): JSONResponse
	{
		$uid = $this->uid();
		$this->perm->requireView($projectId, $uid);
		return $this->ok($this->descriptions->getForProject($projectId));
	}

	#[NoAdminRequired]
	public function updateDescription(int $projectId): JSONResponse
	{
		$uid = $this->uid();
		$this->perm->requireAdmin($projectId, $uid);
		return $this->ok($this->descriptions->update($projectId, $this->params(), $uid));
	}

	#[NoAdminRequired]
	public function listDocuments(int $projectId): JSONResponse
	{
		$uid = $this->uid();
		$this->perm->requireView($projectId, $uid);
		return $this->ok($this->documents->list($projectId, $uid));
	}

	#[NoAdminRequired]
	public function createDocument(int $projectId): JSONResponse
	{
		$uid = $this->uid();
		$this->perm->requireAdmin($projectId, $uid);
		$in = $this->params();
		$doc = $this->documents->createInternal(
			$projectId,
			(string)($in['kind'] ?? 'sonstiges'),
			isset($in['file_id']) && $in['file_id'] !== '' ? (int)$in['file_id'] : 0,
			isset($in['label']) ? (string)$in['label'] : null,
			$uid,
		);
		return $this->ok($doc, 201);
	}

	#[NoAdminRequired]
	public function deleteDocument(int $projectId, int $id): JSONResponse
	{
		$uid = $this->uid();
		$this->perm->requireAdmin($projectId, $uid);
		$this->documents->delete($projectId, $id, $uid);
		return $this->ok(['deleted' => true]);
	}

	#[NoAdminRequired]
	public function reviewDocument(int $projectId, int $id): JSONResponse
	{
		$uid = $this->uid();
		$this->perm->requireAdmin($projectId, $uid);
		return $this->ok($this->documents->markReviewed($projectId, $id, $uid));
	}
}
