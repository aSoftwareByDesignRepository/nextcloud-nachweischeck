<?php

declare(strict_types=1);

/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Work steps under a work package (FM-05). Soft gate: steps are editable
 * in every project state; from `active` the readiness checklist warns
 * `ap_steps_missing` (never a blocker). The done toggle is audit-free.
 */

namespace OCA\NachweisCheck\Service;

use OCA\NachweisCheck\Db\ApStep;
use OCA\NachweisCheck\Db\ApStepMapper;
use OCA\NachweisCheck\Db\WorkPackage;
use OCA\NachweisCheck\Db\WorkPackageMapper;
use OCA\NachweisCheck\Exception\NotFoundException;
use OCA\NachweisCheck\Exception\ValidationException;

class ApStepService
{
	public const TITLE_MAX = 190;

	public function __construct(
		private readonly ApStepMapper $mapper,
		private readonly WorkPackageMapper $apMapper,
		private readonly AuditService $audit,
	) {
	}

	/** @return list<ApStep> */
	public function list(int $projectId, int $apId): array
	{
		$this->apOrFail($projectId, $apId);
		return $this->mapper->findByAp($apId);
	}

	public function create(int $projectId, int $apId, string $title, ?string $text, ?int $sort, string $actor): ApStep
	{
		$this->apOrFail($projectId, $apId);
		$title = trim($title);
		if ($title === '') {
			throw new ValidationException(['title' => 'Title is required.']);
		}
		if (mb_strlen($title) > self::TITLE_MAX) {
			throw new ValidationException(['title' => 'Title is too long (max 190 characters).']);
		}
		$step = new ApStep();
		$step->setApId($apId);
		$step->setTitle($title);
		$step->setText($text !== null && trim($text) !== '' ? $text : null);
		$step->setSort($sort ?? $this->mapper->countByAp($apId));
		$step->setDone(false);
		$now = new \DateTime();
		$step->setCreatedAt($now);
		$step->setUpdatedAt($now);
		$step = $this->mapper->insert($step);
		$this->audit->record($projectId, 'ap_step', (int)$step->getId(), 'create', $actor, null, [
			'ap_id' => $apId, 'title' => $title, 'sort' => $step->getSort(),
		]);
		return $step;
	}

	/** @param array<string,mixed> $in partial: title/text/sort */
	public function update(int $projectId, int $apId, int $stepId, array $in, string $actor): ApStep
	{
		$this->apOrFail($projectId, $apId);
		$step = $this->stepOrFail($apId, $stepId);
		$before = ['title' => $step->getTitle(), 'sort' => $step->getSort()];
		if (array_key_exists('title', $in)) {
			$title = trim((string)$in['title']);
			if ($title === '') {
				throw new ValidationException(['title' => 'Title is required.']);
			}
			if (mb_strlen($title) > self::TITLE_MAX) {
				throw new ValidationException(['title' => 'Title is too long (max 190 characters).']);
			}
			$step->setTitle($title);
		}
		if (array_key_exists('text', $in)) {
			$text = $in['text'] === null ? null : (string)$in['text'];
			$step->setText($text !== null && trim($text) !== '' ? $text : null);
		}
		if (array_key_exists('sort', $in) && is_numeric($in['sort'])) {
			$step->setSort((int)$in['sort']);
		}
		$step->setUpdatedAt(new \DateTime());
		$step = $this->mapper->update($step);
		$this->audit->record($projectId, 'ap_step', $stepId, 'update', $actor, $before, [
			'title' => $step->getTitle(), 'sort' => $step->getSort(),
		]);
		return $step;
	}

	/** Done toggle — intentionally audit-free (FM-05). */
	public function setDone(int $projectId, int $apId, int $stepId, bool $done): ApStep
	{
		$this->apOrFail($projectId, $apId);
		$step = $this->stepOrFail($apId, $stepId);
		$step->setDone($done);
		$step->setUpdatedAt(new \DateTime());
		return $this->mapper->update($step);
	}

	public function delete(int $projectId, int $apId, int $stepId, string $actor): void
	{
		$this->apOrFail($projectId, $apId);
		$step = $this->stepOrFail($apId, $stepId);
		$this->mapper->delete($step);
		$this->audit->record($projectId, 'ap_step', $stepId, 'delete', $actor, [
			'title' => $step->getTitle(), 'ap_id' => $apId,
		], null);
	}

	private function apOrFail(int $projectId, int $apId): WorkPackage
	{
		$ap = $this->apMapper->findById($apId);
		if ($ap === null || $ap->getProjectId() !== $projectId) {
			throw new NotFoundException();
		}
		return $ap;
	}

	private function stepOrFail(int $apId, int $stepId): ApStep
	{
		$step = $this->mapper->findById($stepId);
		if ($step === null || $step->getApId() !== $apId) {
			throw new NotFoundException();
		}
		return $step;
	}
}
