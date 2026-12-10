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
 * @extends QBMapper<ProjectDescription>
 */
class ProjectDescriptionMapper extends QBMapper
{
	public const TABLE = 'nw_pdesc';

	public function __construct(IDBConnection $db)
	{
		parent::__construct($db, self::TABLE, ProjectDescription::class);
	}

	public function findByProject(int $projectId): ?ProjectDescription
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('project_id', $qb->createNamedParameter($projectId)));
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}
}
