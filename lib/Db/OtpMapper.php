<?php

declare(strict_types=1);

/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NachweisCheck\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\IDBConnection;

/** @template-extends QBMapper<Otp> */
class OtpMapper extends QBMapper
{
	public function __construct(IDBConnection $db)
	{
		parent::__construct($db, 'nw_otp', Otp::class);
	}

	public function findActive(string $email, string $purpose): ?Otp
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('email', $qb->createNamedParameter(strtolower(trim($email)))))
			->andWhere($qb->expr()->eq('purpose', $qb->createNamedParameter($purpose)))
			->andWhere($qb->expr()->isNull('used_at'))
			->andWhere($qb->expr()->gte('expires_at', $qb->createNamedParameter(new \DateTime(), 'datetime')))
			->orderBy('id', 'DESC')
			->setMaxResults(1);
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	public function invalidateActive(string $email, string $purpose): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('used_at', $qb->createNamedParameter(new \DateTime(), 'datetime'))
			->where($qb->expr()->eq('email', $qb->createNamedParameter(strtolower(trim($email)))))
			->andWhere($qb->expr()->eq('purpose', $qb->createNamedParameter($purpose)))
			->andWhere($qb->expr()->isNull('used_at'));
		$qb->executeStatement();
	}

	public function findByMagicHash(string $magicHash): ?Otp
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('magic_hash', $qb->createNamedParameter($magicHash)))
			->andWhere($qb->expr()->isNull('used_at'))
			->andWhere($qb->expr()->gte('expires_at', $qb->createNamedParameter(new \DateTime(), 'datetime')));
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	/** OTP rows issued from one IP-hash since $since (secondary IP cap). */
	public function countRecentForIpHash(string $ipHash, \DateTime $since): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'cnt'))->from($this->getTableName())
			->where($qb->expr()->eq('ip_hash', $qb->createNamedParameter($ipHash)))
			->andWhere($qb->expr()->gte('created_at', $qb->createNamedParameter($since, 'datetime')));
		$result = $qb->executeQuery();
		$count = (int)$result->fetchOne();
		$result->closeCursor();
		return $count;
	}

	public function countRecentForEmail(string $email, \DateTime $since): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'cnt'))->from($this->getTableName())
			->where($qb->expr()->eq('email', $qb->createNamedParameter(strtolower(trim($email)))))
			->andWhere($qb->expr()->gte('created_at', $qb->createNamedParameter($since, 'datetime')));
		$result = $qb->executeQuery();
		$count = (int)$result->fetchOne();
		$result->closeCursor();
		return $count;
	}
}
