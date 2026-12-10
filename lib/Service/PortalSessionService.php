<?php

declare(strict_types=1);

/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Partner portal sessions (FM-09). Hash-only bearer token; 24h sliding
 * expiry, 7d absolute cap. Revocation is checked on resolve.
 */

namespace OCA\NachweisCheck\Service;

use OCA\NachweisCheck\Db\PortalSession;
use OCA\NachweisCheck\Db\PortalSessionMapper;
use OCP\DB\Exception as DbException;
use OCP\IDBConnection;

class PortalSessionService
{
	private const SLIDE_DAYS = 1; // 24h sliding
	private const ABS_CAP_DAYS = 7;
	/** Max simultaneously live sessions per partner (rotation, FM-09 §7). */
	public const MAX_ACTIVE_SESSIONS = 5;
	/** Session token entropy: 128 bit (spec TH-10). */
	private const TOKEN_BYTES = 16;

	public function __construct(
		private readonly PortalSessionMapper $sessions,
		private readonly TokenService $tokens,
		private readonly IDBConnection $db,
	) {
	}

	/**
	 * Mint a session and rotate: with 5 live sessions already present the
	 * oldest are revoked first, so a partner never holds more than
	 * MAX_ACTIVE_SESSIONS live tokens.
	 * @return array{0:string,1:PortalSession} plaintext token + row
	 */
	public function create(int $partnerId, string $ua): array
	{
		$this->rotate($partnerId);
		[$token, $hash] = $this->tokens->mint(self::TOKEN_BYTES);
		$now = new \DateTimeImmutable();
		$s = new PortalSession();
		$s->setTokenHash($hash);
		$s->setPartnerId($partnerId);
		$s->setCreatedAt(new \DateTime());
		$s->setLastSeenAt(new \DateTime());
		$s->setExpiresAt((new \DateTime())->modify('+' . self::SLIDE_DAYS . ' day'));
		$s->setAbsExpiresAt((new \DateTime())->modify('+' . self::ABS_CAP_DAYS . ' days'));
		$s->setUaShort(mb_substr($ua, 0, 190));
		for ($attempt = 0; ; $attempt++) {
			try {
				$this->sessions->insert($s);
				break;
			} catch (DbException $e) {
				if ($e->getReason() !== DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION || $attempt >= 2) {
					throw $e;
				}
				[$token, $hash] = $this->tokens->mint(self::TOKEN_BYTES);
				$s->setTokenHash($hash);
			}
		}
		return [$token, $s];
	}

	/**
	 * Resolve a presented cookie token. Sliding renewal extends expires_at,
	 * never beyond abs_expires_at. Returns null for invalid/expired/revoked.
	 */
	public function resolve(string $token): ?PortalSession
	{
		if ($token === '' || strlen($token) > 256) {
			return null;
		}
		$row = $this->sessions->findByTokenHash($this->tokens->hash($token));
		if ($row === null || $row->getRevokedAt() !== null) {
			return null;
		}
		$now = new \DateTime();
		$abs = $row->getAbsExpiresAt();
		$exp = $row->getExpiresAt();
		if ($abs !== null && $abs < $now) {
			return null;
		}
		if ($exp !== null && $exp < $now) {
			return null;
		}
		$newExp = (new \DateTime())->modify('+' . self::SLIDE_DAYS . ' day');
		if ($abs !== null && $newExp > $abs) {
			$newExp = $abs;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->update('nw_psess')
			->set('expires_at', $qb->createNamedParameter($newExp, 'datetime'))
			->set('last_seen_at', $qb->createNamedParameter(new \DateTime(), 'datetime'))
			->where($qb->expr()->eq('id', $qb->createNamedParameter((int)$row->getId())));
		$qb->executeStatement();
		return $row;
	}

	/** Revoke the oldest live sessions until one more fits under the cap. */
	private function rotate(int $partnerId): void
	{
		$active = $this->sessions->findActiveByPartner($partnerId);
		$evict = count($active) - self::MAX_ACTIVE_SESSIONS + 1;
		for ($i = 0; $i < $evict; $i++) {
			$this->sessions->revokeById((int)$active[$i]->getId());
		}
	}

	public function revokeByToken(string $token): void
	{
		if ($token === '' || strlen($token) > 256) {
			return;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->update('nw_psess')
			->set('revoked_at', $qb->createNamedParameter(new \DateTime(), 'datetime'))
			->where($qb->expr()->eq('token_hash', $qb->createNamedParameter($this->tokens->hash($token))))
			->andWhere($qb->expr()->isNull('revoked_at'));
		$qb->executeStatement();
	}

	public function revokeAllForPartner(int $partnerId): int
	{
		return $this->sessions->revokeForPartner($partnerId);
	}
}
