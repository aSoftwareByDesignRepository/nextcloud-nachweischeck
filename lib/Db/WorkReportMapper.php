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
 * @extends QBMapper<WorkReport>
 */
class WorkReportMapper extends QBMapper
{
	public const TABLE = 'nw_workreport';

	public function __construct(IDBConnection $db)
	{
		parent::__construct($db, self::TABLE, WorkReport::class);
	}

	public function findById(int $id): ?WorkReport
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
	 * @return list<WorkReport>
	 */
	public function findAll(): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())->orderBy('id', 'ASC');
		return $this->findEntities($qb);
	}

	public function findByAp(int $apId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('ap_id', $qb->createNamedParameter($apId)))
			->orderBy('period', 'ASC');
		return $this->findEntities($qb);
	}

	/** @return list<WorkReport> reports written by one author (portal list) */
	public function findByAuthor(string $authorUid): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('author_uid', $qb->createNamedParameter($authorUid)))
			->orderBy('period', 'DESC')
			->addOrderBy('id', 'DESC');
		return $this->findEntities($qb);
	}}
