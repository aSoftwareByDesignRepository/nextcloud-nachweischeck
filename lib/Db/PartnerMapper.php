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
 * @extends QBMapper<Partner>
 */
class PartnerMapper extends QBMapper
{
	public const TABLE = 'nw_partner';

	public function __construct(IDBConnection $db)
	{
		parent::__construct($db, self::TABLE, Partner::class);
	}

	public function findById(int $id): ?Partner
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

	public function findByProjectAndEmail(int $projectId, string $emailLower): ?Partner
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('project_id', $qb->createNamedParameter($projectId)))
			->andWhere($qb->expr()->eq('email', $qb->createNamedParameter($emailLower)));
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	/**
	 * Every partner row carrying this e-mail across ALL projects (portal
	 * login resolves the identity first, then the project scope). Callers
	 * filter state — revoked rows must never authenticate.
	 * @return list<Partner>
	 */
	public function findByEmail(string $emailLower): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('email', $qb->createNamedParameter(strtolower(trim($emailLower)))))
			->orderBy('created_at', 'ASC')
			->addOrderBy('id', 'ASC');
		return $this->findEntities($qb);
	}

	public function countByProject(int $projectId): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*'))->from($this->getTableName())
			->where($qb->expr()->eq('project_id', $qb->createNamedParameter($projectId)));
		return (int)$qb->executeQuery()->fetchOne();
	}

	/** @return list<Partner> */
	public function findByProject(int $projectId, ?string $state = null): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('project_id', $qb->createNamedParameter($projectId)))
			->orderBy('created_at', 'ASC')
			->addOrderBy('id', 'ASC');
		if ($state !== null) {
			$qb->andWhere($qb->expr()->eq('state', $qb->createNamedParameter($state)));
		}
		return $this->findEntities($qb);
	}
}
