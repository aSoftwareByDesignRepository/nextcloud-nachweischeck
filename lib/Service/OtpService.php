<?php

declare(strict_types=1);

/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Partner-portal OTP (FM-09). Copied shape from kanzleicheck OtpService,
 * adapted to nachweischeck partners.
 *
 * Security invariants (spec TH-01/03/09): 6 digits random_int, SHA-256 at
 * rest, TTL 10 min, <=5 verify attempts, single active code per
 * (email,purpose). Attempt increment happens BEFORE compare (parallel-burst
 * safe); used_at CAS gives exactly-once consumption. Callers MUST keep the
 * public response constant-path (no existence oracle).
 */

namespace OCA\NachweisCheck\Service;

use OCA\NachweisCheck\Db\Otp;
use OCA\NachweisCheck\Db\OtpMapper;
use OCP\IDBConnection;

class OtpService
{
	public const MAX_ATTEMPTS = 5;
	public const TTL_MINUTES = 10;
	public const PURPOSE_LOGIN = 'login';
	public const MAIL_WINDOW_SECONDS = 600; // 1 / 10 min
	public const MAIL_DAY_CAP = 5;
	public const GLOBAL_DAY_CAP = 100;
	/** Secondary per-IP cap (rotation-resistant primary is per-mail). */
	public const IP_WINDOW_CAP = 3;
	public const IP_WINDOW_SECONDS = 900; // 15 min

	public function __construct(
		private readonly OtpMapper $otps,
		private readonly TokenService $tokens,
		private readonly IDBConnection $db,
	) {
	}

	/**
	 * Issue a fresh code (+ magic token). Invalidates prior unused code for
	 * the same (email, purpose). Returns [code, magicToken, otpId].
	 * Caller mails it, never stores plaintext.
	 * @return array{0:string,1:string,2:int}
	 */
	public function issue(string $email, string $purpose, string $ip, bool $withMagic = true): array
	{
		$email = strtolower(trim($email));
		$code = $this->tokens->mintOtp();
		[$magicToken, $magicHash] = $withMagic ? $this->tokens->mint() : ['', null];
		$now = new \DateTimeImmutable();

		$this->db->beginTransaction();
		try {
			$this->otps->invalidateActive($email, $purpose);
			$o = new Otp();
			$o->setEmail($email);
			$o->setPurpose($purpose);
			$o->setCodeHash($this->tokens->hash($code));
			$o->setMagicHash($magicHash);
			$o->setAttempts(0);
			$o->setCreatedAt(new \DateTime());
			$o->setExpiresAt((new \DateTime())->modify('+' . self::TTL_MINUTES . ' minutes'));
			$o->setIpHash($ip !== '' ? hash('sha256', $ip) : null);
			$inserted = $this->otps->insert($o);
			$this->db->commit();
			return [$code, $magicToken, (int)$inserted->getId()];
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
	}

	/**
	 * Caps for a real (deliverable) OTP request.
	 * Per-mail: <=1 per 10min and <=5 per day. Global: <=100 per day.
	 */
	public function canSendToEmail(string $email): bool
	{
		$email = strtolower(trim($email));
		if ($email === '') {
			return false;
		}
		$dayCount = $this->otps->countRecentForEmail($email, new \DateTime('-1 day'));
		if ($dayCount >= self::MAIL_DAY_CAP) {
			return false;
		}
		$tenMinCount = $this->otps->countRecentForEmail($email, new \DateTime('-' . self::MAIL_WINDOW_SECONDS . ' seconds'));
		if ($tenMinCount >= 1) {
			return false;
		}
		$global = $this->countGlobalRecent(new \DateTime('-1 day'));
		if ($global >= self::GLOBAL_DAY_CAP) {
			return false;
		}
		return true;
	}



	/**
	 * Secondary per-IP throttle: at most IP_WINDOW_CAP codes per 15 min
	 * from one source address, whatever the target mailbox.
	 */
	public function canSendFromIp(string $ip): bool
	{
		if ($ip === '') {
			return true; // unresolvable address — per-mail caps still apply
		}
		$since = new \DateTime('-' . self::IP_WINDOW_SECONDS . ' seconds');
		return $this->otps->countRecentForIpHash(hash('sha256', $ip), $since) < self::IP_WINDOW_CAP;
	}

	/**
	 * Verify a presented code. Consumes on success and counts attempts
	 * BEFORE compare. Returns consumed row id on success, null on any miss.
	 */
	public function verify(string $email, string $purpose, string $code): ?int
	{
		$row = $this->otps->findActive(strtolower(trim($email)), $purpose);
		if ($row === null) {
			return null;
		}
		if ((int)$row->getAttempts() >= self::MAX_ATTEMPTS) {
			return null;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->update('nw_otp')->set('attempts', $qb->createFunction('attempts + 1'))
			->where($qb->expr()->eq('id', $qb->createNamedParameter((int)$row->getId())))
			->andWhere($qb->expr()->lt('attempts', $qb->createNamedParameter(self::MAX_ATTEMPTS)))
			->andWhere($qb->expr()->isNull('used_at'));
		if ($qb->executeStatement() === 0) {
			return null;
		}
		if (!$this->tokens->verify($code, (string)$row->getCodeHash())) {
			return null;
		}
		return $this->consume((int)$row->getId()) ? (int)$row->getId() : null;
	}

	/** Magic-link consume: single use, hashed lookup. */
	public function consumeMagic(string $token): ?Otp
	{
		if ($token === '' || strlen($token) > 256) {
			return null;
		}
		$row = $this->otps->findByMagicHash($this->tokens->hash($token));
		if ($row === null) {
			return null;
		}
		return $this->consume((int)$row->getId()) ? $row : null;
	}

	private function consume(int $id): bool
	{
		$qb = $this->db->getQueryBuilder();
		$qb->update('nw_otp')->set('used_at', $qb->createNamedParameter(new \DateTime(), 'datetime'))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id)))
			->andWhere($qb->expr()->isNull('used_at'));
		return $qb->executeStatement() === 1;
	}

	private function countGlobalRecent(\DateTime $since): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'cnt'))->from('nw_otp')
			->where($qb->expr()->gte('created_at', $qb->createNamedParameter($since, 'datetime')));
		$result = $qb->executeQuery();
		$count = (int)$result->fetchOne();
		$result->closeCursor();
		return $count;
	}
}
