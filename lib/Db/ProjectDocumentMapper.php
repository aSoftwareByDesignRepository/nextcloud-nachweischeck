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
 * @extends QBMapper<ProjectDocument>
 */
class ProjectDocumentMapper extends QBMapper
{
	public const TABLE = 'nw_pdoc';

	public function __construct(IDBConnection $db)
	{
		parent::__construct($db, self::TABLE, ProjectDocument::class);
	}

	public function findById(int $id): ?ProjectDocument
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

	/**
	 * @return list<ProjectDocument>
	 */
	public function findByProject(int $projectId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('project_id', $qb->createNamedParameter($projectId)))
			->orderBy('created_at', 'ASC')
			->addOrderBy('id', 'ASC');
		return $this->findEntities($qb);
	}

	/** @return list<ProjectDocument> rows one uploader filed in a project */
	public function findByUploader(int $projectId, string $uid): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('project_id', $qb->createNamedParameter($projectId)))
			->andWhere($qb->expr()->eq('uploaded_by', $qb->createNamedParameter($uid)))
			->orderBy('created_at', 'DESC')
			->addOrderBy('id', 'DESC');
		return $this->findEntities($qb);
	}

	/** Rows of one kind in a project (NH-01 readiness check). */
	public function countByProjectKind(int $projectId, string $kind): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*'))->from($this->getTableName())
			->where($qb->expr()->eq('project_id', $qb->createNamedParameter($projectId)))
			->andWhere($qb->expr()->eq('kind', $qb->createNamedParameter($kind)));
		return (int)$qb->executeQuery()->fetchOne();
	}

	/** Rows one uploader created since $since (portal upload daily cap). */
	public function countByUploaderSince(int $projectId, string $uid, \DateTime $since): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*'))->from($this->getTableName())
			->where($qb->expr()->eq('project_id', $qb->createNamedParameter($projectId)))
			->andWhere($qb->expr()->eq('uploaded_by', $qb->createNamedParameter($uid)))
			->andWhere($qb->expr()->gte('created_at', $qb->createNamedParameter($since, 'datetime')));
		return (int)$qb->executeQuery()->fetchOne();
	}
}
