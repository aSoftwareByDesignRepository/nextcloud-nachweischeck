<?php

declare(strict_types=1);

/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Partner-portal session gate (FM-09). The scoped API is token-in-path:
 * every call resolves the `nw_psess` row (hash lookup) and the bound
 * partner row; a revoked partner or dead session collapses into the
 * uniform 401. Mutations additionally require the `X-NW-Portal: 1`
 * header (TH-06 CSRF hardening on top of SameSite=Lax) and re-validate
 * the session INSIDE the write transaction (FM-Z5: a revoke racing a
 * submit must win).
 */

namespace OCA\NachweisCheck\Service;

use OCA\NachweisCheck\Db\Partner;
use OCA\NachweisCheck\Db\PartnerMapper;
use OCA\NachweisCheck\Db\PortalSession;
use OCA\NachweisCheck\Db\PortalSessionMapper;
use OCA\NachweisCheck\Exception\NwException;
use OCP\IDBConnection;
use OCP\IRequest;

class PortalAuthGuard
{
	public const HEADER = 'X-NW-Portal';

	public function __construct(
		private readonly PortalSessionService $sessions,
		private readonly PortalSessionMapper $sessionMapper,
		private readonly PartnerMapper $partners,
		private readonly TokenService $tokens,
		private readonly IDBConnection $db,
		private readonly IRequest $request,
	) {
	}

	/**
	 * Resolve a presented path/cookie token to its live partner.
	 * @return array{session:PortalSession,partner:Partner}
	 * @throws NwException 401 UNAUTHORIZED on any miss (no oracle split)
	 */
	public function resolvePartner(string $token): array
	{
		$session = $this->sessions->resolve($token);
		if ($session === null) {
			throw new NwException('UNAUTHORIZED', 'Authentication required.', 401);
		}
		$partner = $this->livePartner((int)$session->getPartnerId());
		return ['session' => $session, 'partner' => $partner];
	}

	/** Mutations must carry the portal header (simple-request CSRF wall). */
	public function requirePortalHeader(): void
	{
		if (trim((string)$this->request->getHeader(self::HEADER)) !== '1') {
			throw new NwException('PORTAL_HEADER_REQUIRED', 'This endpoint requires the X-NW-Portal header.', 403);
		}
	}

	/**
	 * Run $fn(partner, session) inside a transaction after re-validating
	 * the session and partner state against fresh rows — a revoke that
	 * lands between resolve and write aborts the write (FM-Z5).
	 * @template T
	 * @param callable(Partner, PortalSession):T $fn
	 * @return T
	 */
	public function inWriteTx(string $token, callable $fn): mixed
	{
		$this->db->beginTransaction();
		try {
			$session = $this->freshSession($token);
			$partner = $this->livePartner((int)$session->getPartnerId());
			$result = $fn($partner, $session);
			$this->db->commit();
			return $result;
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
	}

	/** Raw (non-sliding) session re-read for the write-transaction check. */
	private function freshSession(string $token): PortalSession
	{
		if ($token === '' || strlen($token) > 256) {
			throw new NwException('UNAUTHORIZED', 'Authentication required.', 401);
		}
		$row = $this->sessionMapper->findByTokenHash($this->tokens->hash($token));
		$now = new \DateTime();
		if ($row === null
			|| $row->getRevokedAt() !== null
			|| ($row->getAbsExpiresAt() !== null && $row->getAbsExpiresAt() < $now)
			|| ($row->getExpiresAt() !== null && $row->getExpiresAt() < $now)) {
			throw new NwException('UNAUTHORIZED', 'Authentication required.', 401);
		}
		return $row;
	}

	private function livePartner(int $partnerId): Partner
	{
		$partner = $this->partners->findById($partnerId);
		if ($partner === null || $partner->getState() === Partner::STATE_REVOKED) {
			throw new NwException('UNAUTHORIZED', 'Authentication required.', 401);
		}
		return $partner;
	}
}
