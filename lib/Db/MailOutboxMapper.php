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
 * @extends QBMapper<MailOutbox>
 */
class MailOutboxMapper extends QBMapper
{
	public const TABLE = 'nw_outbox';

	public function __construct(IDBConnection $db)
	{
		parent::__construct($db, self::TABLE, MailOutbox::class);
	}

	public function findByIdemKey(string $idemKey): ?MailOutbox
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('idem_key', $qb->createNamedParameter($idemKey)));
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	/** Row-claim CAS: only one drainer wins a pending row. */
	public function claim(int $id): bool
	{
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('state', $qb->createNamedParameter('sending'))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id)))
			->andWhere($qb->expr()->eq('state', $qb->createNamedParameter('pending')));
		return $qb->executeStatement() === 1;
	}

	/** @return list<MailOutbox> due pending rows, oldest first */
	public function dueBatch(\DateTime $now, int $limit = 50): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('state', $qb->createNamedParameter('pending')))
			->andWhere($qb->expr()->lte('next_try_at', $qb->createNamedParameter($now, 'datetime')))
			->orderBy('id', 'ASC')
			->setMaxResults(max(1, min(200, $limit)));
		return $this->findEntities($qb);
	}

	public function pendingCount(): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*'))->from($this->getTableName())
			->where($qb->expr()->eq('state', $qb->createNamedParameter('pending')));
		return (int)$qb->executeQuery()->fetchOne();
	}

	/** All mails enqueued for one project since $since (per-project daily cap, FM-08). */
	public function countProjectCreatedSince(int $projectId, \DateTime $since): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*'))->from($this->getTableName())
			->where($qb->expr()->eq('project_id', $qb->createNamedParameter($projectId)))
			->andWhere($qb->expr()->gte('created_at', $qb->createNamedParameter($since, 'datetime')));
		return (int)$qb->executeQuery()->fetchOne();
	}

	/** Queued mails whose idempotency key starts with $prefix (invite caps). */
	public function countByIdemPrefix(string $prefix): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*'))->from($this->getTableName())
			->where($qb->expr()->like('idem_key', $qb->createNamedParameter($prefix . '%')));
		return (int)$qb->executeQuery()->fetchOne();
	}

	/** Creation time of the newest mail under an idem prefix, or null. */
	public function latestCreatedByIdemPrefix(string $prefix): ?\DateTime
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->max('created_at', 'mx'))->from($this->getTableName())
			->where($qb->expr()->like('idem_key', $qb->createNamedParameter($prefix . '%')));
		$v = $qb->executeQuery()->fetchOne();
		if ($v === false || $v === null || $v === '') {
			return null;
		}
		return new \DateTime((string)$v);
	}

	/** Mails enqueued for one project of one kind since $since (daily cap, FM-08). */
	public function countCreatedSince(int $projectId, string $kind, \DateTime $since): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*'))->from($this->getTableName())
			->where($qb->expr()->eq('project_id', $qb->createNamedParameter($projectId)))
			->andWhere($qb->expr()->eq('kind', $qb->createNamedParameter($kind)))
			->andWhere($qb->expr()->gte('created_at', $qb->createNamedParameter($since, 'datetime')));
		return (int)$qb->executeQuery()->fetchOne();
	}
}
