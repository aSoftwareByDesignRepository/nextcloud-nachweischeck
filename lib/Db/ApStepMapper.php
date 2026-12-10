<?php

declare(strict_types=1);

/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NachweisCheck\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\IDBConnection;

/**
 * @extends QBMapper<ApStep>
 */
class ApStepMapper extends QBMapper
{
	public const TABLE = 'nw_apstep';

	public function __construct(IDBConnection $db)
	{
		parent::__construct($db, self::TABLE, ApStep::class);
	}

	public function findById(int $id): ?ApStep
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id)));
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	/** @return list<ApStep> */
	public function findByAp(int $apId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('ap_id', $qb->createNamedParameter($apId)))
			->orderBy('sort', 'ASC')
			->addOrderBy('id', 'ASC');
		return $this->findEntities($qb);
	}

	/** @return list<ApStep> steps of every AP of a project (readiness scan) */
	public function findByProject(int $projectId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('s.*')->from($this->getTableName(), 's')
			->innerJoin('s', 'nw_workpackage', 'w', $qb->expr()->eq('s.ap_id', 'w.id'))
			->where($qb->expr()->eq('w.project_id', $qb->createNamedParameter($projectId)));
		return $this->findEntities($qb);
	}

	public function countByAp(int $apId): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*'))->from($this->getTableName())
			->where($qb->expr()->eq('ap_id', $qb->createNamedParameter($apId)));
		return (int)$qb->executeQuery()->fetchOne();
	}
}
