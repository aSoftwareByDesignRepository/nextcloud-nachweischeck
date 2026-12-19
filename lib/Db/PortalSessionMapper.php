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
 * unique-conflict:ok revoke/slide updates in this mapper never SET the
 * unique-indexed token_hash column; session INSERTs execute only through
 * PortalSessionService::create(), which catches REASON_UNIQUE and remints.
 *
 * @template-extends QBMapper<PortalSession>
 */
class PortalSessionMapper extends QBMapper
{
	public function __construct(IDBConnection $db)
	{
		parent::__construct($db, 'nw_psess', PortalSession::class);
	}

	public function findByTokenHash(string $tokenHash): ?PortalSession
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('token_hash', $qb->createNamedParameter($tokenHash)));
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	/**
	 * Live (unrevoked, not absolutely expired) sessions of one partner,
	 * oldest first — the rotation source (max 5 active per partner).
	 * @return list<PortalSession>
	 */
	public function findActiveByPartner(int $partnerId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('partner_id', $qb->createNamedParameter($partnerId)))
			->andWhere($qb->expr()->isNull('revoked_at'))
			->andWhere($qb->expr()->gt('abs_expires_at', $qb->createNamedParameter(new \DateTime(), 'datetime')))
			->orderBy('created_at', 'ASC')
			->addOrderBy('id', 'ASC');
		return $this->findEntities($qb);
	}

	/** Revoke one session row by id (rotation eviction). */
	public function revokeById(int $id): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('revoked_at', $qb->createNamedParameter(new \DateTime(), 'datetime'))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id)))
			->andWhere($qb->expr()->isNull('revoked_at'));
		$qb->executeStatement();
	}

	public function revokeForPartner(int $partnerId): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('revoked_at', $qb->createNamedParameter(new \DateTime(), 'datetime'))
			->where($qb->expr()->eq('partner_id', $qb->createNamedParameter($partnerId)))
			->andWhere($qb->expr()->isNull('revoked_at'));
		return $qb->executeStatement();
	}
}
