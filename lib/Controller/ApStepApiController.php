<?php

declare(strict_types=1);

/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Work steps under a work package (FM-05). Reads are member-scoped;
 * writes share the work-package management gate (finance).
 */

namespace OCA\NachweisCheck\Controller;

use OCA\NachweisCheck\Db\ApStep;
use OCA\NachweisCheck\Service\AccessDoorService;
use OCA\NachweisCheck\Service\ApStepService;
use OCA\NachweisCheck\Service\PermissionService;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;

class ApStepApiController extends NwApiController
{
	public function __construct(
		string $appName, IRequest $request, IUserSession $userSession,
		AccessDoorService $door, PermissionService $perm,
		private readonly ApStepService $steps,
	) {
		parent::__construct($appName, $request, $userSession, $door, $perm);
	}

	#[NoAdminRequired]
	public function index(int $projectId, int $apId): JSONResponse
	{
		$uid = $this->uid();
		$this->perm->requireView($projectId, $uid);
		$out = [];
		foreach ($this->steps->list($projectId, $apId) as $s) {
			$out[] = $this->serialize($s);
		}
		return $this->ok($out);
	}

	#[NoAdminRequired]
	public function create(int $projectId, int $apId): JSONResponse
	{
		$uid = $this->uid();
		$this->perm->requireFinance($projectId, $uid);
		$in = $this->params();
		$step = $this->steps->create(
			$projectId, $apId,
			(string)($in['title'] ?? ''),
			isset($in['text']) ? (string)$in['text'] : null,
			isset($in['sort']) && is_numeric($in['sort']) ? (int)$in['sort'] : null,
			$uid,
		);
		return $this->ok($this->serialize($step), 201);
	}

	#[NoAdminRequired]
	public function update(int $projectId, int $apId, int $stepId): JSONResponse
	{
		$uid = $this->uid();
		$this->perm->requireFinance($projectId, $uid);
		$step = $this->steps->update($projectId, $apId, $stepId, $this->params(), $uid);
		return $this->ok($this->serialize($step));
	}

	#[NoAdminRequired]
	public function setDone(int $projectId, int $apId, int $stepId): JSONResponse
	{
		$uid = $this->uid();
		$this->perm->requireFinance($projectId, $uid);
		$in = $this->params();
		$step = $this->steps->setDone($projectId, $apId, $stepId, !empty($in['done']));
		return $this->ok($this->serialize($step));
	}

	#[NoAdminRequired]
	public function destroy(int $projectId, int $apId, int $stepId): JSONResponse
	{
		$uid = $this->uid();
		$this->perm->requireFinance($projectId, $uid);
		$this->steps->delete($projectId, $apId, $stepId, $uid);
		return $this->ok(['deleted' => true]);
	}

	private function serialize(ApStep $s): array
	{
		return [
			'id' => (int)$s->getId(),
			'ap_id' => $s->getApId(),
			'title' => $s->getTitle(),
			'text' => $s->getText(),
			'sort' => $s->getSort(),
			'done' => (bool)$s->getDone(),
			'created_at' => $s->getCreatedAt()?->format(\DateTime::ATOM),
			'updated_at' => $s->getUpdatedAt()?->format(\DateTime::ATOM),
		];
	}
}
