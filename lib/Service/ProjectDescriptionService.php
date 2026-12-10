<?php

declare(strict_types=1);

/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Project description (FM-03): Antragstext in four fields, last-writer-wins
 * on the project_id UNIQUE row. Dependencies resolve via Server::get so the
 * class needs no constructor (kept intentionally thin for testability).
 */

namespace OCA\NachweisCheck\Service;

use OCA\NachweisCheck\Db\ProjectDescription;
use OCA\NachweisCheck\Db\ProjectDescriptionMapper;
use OCA\NachweisCheck\Exception\NwException;
use OCA\NachweisCheck\Exception\ValidationException;
use OCP\Server;

class ProjectDescriptionService
{
	/** @var list<string> */
	public const FIELDS = ['ausgangslage', 'ziele', 'inhalt', 'mehrwert'];

	public const MAX_CHARS = 20000;

	public const ERR_TOO_LONG = 'desc_too_long';

	/** @return array{ausgangslage:?string,ziele:?string,inhalt:?string,mehrwert:?string,updated_at:?string} */
	public function getForProject(int $projectId): array
	{
		return $this->shape($this->mapper()->findByProject($projectId));
	}

	/**
	 * @param array<string,mixed> $in only FIELDS keys are read; absent keys keep their value
	 * @return array{ausgangslage:?string,ziele:?string,inhalt:?string,mehrwert:?string,updated_at:?string}
	 */
	public function update(int $projectId, array $in, string $actor): array
	{
		$values = [];
		$typeFields = [];
		$tooLong = [];
		foreach (self::FIELDS as $field) {
			if (!array_key_exists($field, $in)) {
				continue;
			}
			$v = $in[$field];
			if ($v !== null && !is_string($v)) {
				$typeFields[$field] = 'Field must be text.';
				continue;
			}
			if ($v !== null && mb_strlen($v) > self::MAX_CHARS) {
				$tooLong[$field] = 'Field is too long (max 20,000 characters).';
				continue;
			}
			$values[$field] = ($v === null || trim($v) === '') ? null : $v;
		}
		if ($typeFields !== []) {
			throw new ValidationException($typeFields);
		}
		if ($tooLong !== []) {
			throw new NwException(self::ERR_TOO_LONG, 'A field exceeds the 20,000 character limit.', 422, $tooLong);
		}

		$row = $this->mapper()->findByProject($projectId);
		$before = $this->lengthsOf($row);
		if ($row === null) {
			$row = new ProjectDescription();
			$row->setProjectId($projectId);
		}
		$this->applyValues($row, $values);
		$row->setUpdatedAt(new \DateTime());
		try {
			$row = ((int)($row->getId() ?? 0) === 0)
				? $this->mapper()->insert($row)
				: $this->mapper()->update($row);
		} catch (\OCP\DB\Exception $e) {
			// Two concurrent first saves raced for nw_pdesc_p_uidx — the
			// winner's row owns the project; apply this call as an update.
			if ($e->getReason() !== \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION
				|| ($row = $this->mapper()->findByProject($projectId)) === null) {
				throw $e;
			}
			$before = $this->lengthsOf($row);
			$this->applyValues($row, $values);
			$row->setUpdatedAt(new \DateTime());
			$row = $this->mapper()->update($row);
		}
		$this->audit()->record($projectId, 'project_description', (int)$row->getId(), 'desc:update', $actor, $before, $this->lengthsOf($row));
		return $this->shape($row);
	}

	public function isFilled(int $projectId): bool
	{
		$row = $this->mapper()->findByProject($projectId);
		if ($row === null) {
			return false;
		}
		foreach ($this->lengthsOf($row) as $len) {
			if ($len > 0) {
				return true;
			}
		}
		return false;
	}

	/** @return array<string,int> */
	public function fieldLengths(int $projectId): array
	{
		return $this->lengthsOf($this->mapper()->findByProject($projectId));
	}

	/** @param array<string, ?string> $values */
	private function applyValues(ProjectDescription $row, array $values): void
	{
		foreach ($values as $field => $v) {
			match ($field) {
				'ausgangslage' => $row->setAusgangslage($v),
				'ziele' => $row->setZiele($v),
				'inhalt' => $row->setInhalt($v),
				'mehrwert' => $row->setMehrwert($v),
			};
		}
	}

	private function mapper(): ProjectDescriptionMapper
	{
		return Server::get(ProjectDescriptionMapper::class);
	}

	private function audit(): AuditService
	{
		return Server::get(AuditService::class);
	}

	/** @return array{ausgangslage:?string,ziele:?string,inhalt:?string,mehrwert:?string,updated_at:?string} */
	private function shape(?ProjectDescription $row): array
	{
		return [
			'ausgangslage' => $row?->getAusgangslage(),
			'ziele' => $row?->getZiele(),
			'inhalt' => $row?->getInhalt(),
			'mehrwert' => $row?->getMehrwert(),
			'updated_at' => $row?->getUpdatedAt()?->format(\DateTime::ATOM),
		];
	}

	/** @return array<string,int> */
	private function lengthsOf(?ProjectDescription $row): array
	{
		$out = [];
		foreach (self::FIELDS as $field) {
			$v = match ($field) {
				'ausgangslage' => $row?->getAusgangslage(),
				'ziele' => $row?->getZiele(),
				'inhalt' => $row?->getInhalt(),
				default => $row?->getMehrwert(),
			};
			$out[$field] = $v === null ? 0 : mb_strlen($v);
		}
		return $out;
	}
}
