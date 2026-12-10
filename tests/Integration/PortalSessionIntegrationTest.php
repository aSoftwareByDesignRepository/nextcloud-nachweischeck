<?php

declare(strict_types=1);

/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * FM-09 Slice-3 proof (DB-backed): PortalSessionService against the real
 * `nw_psess` table — hash-only storage, 24h sliding expiry capped by the
 * 7d absolute expiry, idle/abs death, revoke, and the ≤5-live-sessions
 * rotation (spec TH-10, AC-3 session legs).
 */

namespace OCA\NachweisCheck\Tests\Integration;

use OCA\NachweisCheck\Db\PortalSessionMapper;
use OCA\NachweisCheck\Service\PartnerService;
use OCA\NachweisCheck\Service\PortalSessionService;
use Test\TestCase;

class PortalSessionIntegrationTest extends TestCase
{
	use NwFixture;

	private PortalSessionService $sessions;
	private PortalSessionMapper $mapper;
	private int $partnerId = 0;

	protected function setUp(): void
	{
		parent::setUp();
		$this->nwInit();
		$this->sessions = \OCP\Server::get(PortalSessionService::class);
		$this->mapper = \OCP\Server::get(PortalSessionMapper::class);
		$p = $this->nwProject('__nw_it_psess__');
		$partner = \OCP\Server::get(PartnerService::class)->create(
			$p->getId(),
			'nwt-psess-' . bin2hex(random_bytes(4)) . '@example.org',
			'Session Partner',
			'Org',
			null,
			'lead',
		);
		$this->partnerId = (int)$partner->getId();
	}

	protected function tearDown(): void
	{
		$this->nwPurge();
		parent::tearDown();
	}

	/** Rewrite one session row's timestamps (sliding/abs shaping). */
	private function shift(string $tokenHash, array $cols): void
	{
		$qb = $this->nwDb->getQueryBuilder();
		$upd = $qb->update('nw_psess');
		foreach ($cols as $col => $when) {
			$upd->set($col, $qb->createNamedParameter(new \DateTime($when), 'datetime'));
		}
		$upd->where($qb->expr()->eq('token_hash', $qb->createNamedParameter($tokenHash)))
			->executeStatement();
	}

	public function testCreateStoresOnlyHashAndResolveSlides(): void
	{
		[$token, $row] = $this->sessions->create($this->partnerId, 'UA-Test');
		self::assertGreaterThanOrEqual(16, strlen($token));
		self::assertNotSame($token, $row->getTokenHash(), 'plaintext never persisted (NN-03)');

		// Slide shaping: idle expiry 1h out → resolve extends to ~24h.
		$this->shift($row->getTokenHash(), ['expires_at' => '+1 hour']);
		$resolved = $this->sessions->resolve($token);
		self::assertNotNull($resolved);
		$fresh = $this->mapper->findByTokenHash($row->getTokenHash());
		self::assertNotNull($fresh);
		self::assertGreaterThan((new \DateTime('+12 hours'))->getTimestamp(), $fresh->getExpiresAt()->getTimestamp(), 'sliding renewal applied');
	}

	public function testSlideNeverExceedsAbsoluteCapAndAbsDeath(): void
	{
		[$token, $row] = $this->sessions->create($this->partnerId, 'UA-Test');
		// Abs cap inside the next slide window (+12h < now+24h): the slide
		// must clamp to abs_expires_at, never beyond it.
		$abs = (new \DateTime('+12 hours'))->format('Y-m-d H:i:s');
		$this->shift($row->getTokenHash(), ['abs_expires_at' => $abs, 'expires_at' => '+1 hour']);
		$resolved = $this->sessions->resolve($token);
		self::assertNotNull($resolved);
		$fresh = $this->mapper->findByTokenHash($row->getTokenHash());
		self::assertSame($abs, $fresh->getExpiresAt()->format('Y-m-d H:i:s'), 'slide capped at abs_expires_at');

		$this->shift($row->getTokenHash(), ['abs_expires_at' => '-1 minute']);
		self::assertNull($this->sessions->resolve($token), 'abs-expired session dead (AC-3)');
	}

	public function testIdleExpiryAndRevokeKillSession(): void
	{
		[$idleToken, $idleRow] = $this->sessions->create($this->partnerId, 'UA-Test');
		$this->shift($idleRow->getTokenHash(), ['expires_at' => '-1 minute']);
		self::assertNull($this->sessions->resolve($idleToken), 'idle-expired session dead');

		[$revToken] = $this->sessions->create($this->partnerId, 'UA-Test');
		self::assertNotNull($this->sessions->resolve($revToken));
		$this->sessions->revokeByToken($revToken);
		self::assertNull($this->sessions->resolve($revToken), 'revoked session dead (AC-3)');
		self::assertNull($this->sessions->resolve('bogus-token'));
		self::assertNull($this->sessions->resolve(''));
	}

	public function testRotationKeepsAtMostFiveLiveSessions(): void
	{
		$tokens = [];
		for ($i = 0; $i < PortalSessionService::MAX_ACTIVE_SESSIONS + 1; $i++) {
			[$t] = $this->sessions->create($this->partnerId, 'UA-Test');
			$tokens[] = $t;
		}
		self::assertCount(
			PortalSessionService::MAX_ACTIVE_SESSIONS,
			$this->mapper->findActiveByPartner($this->partnerId),
			'rotation caps live sessions at 5 (spec §7)',
		);
		self::assertNull($this->sessions->resolve($tokens[0]), 'oldest session rotated out');
		self::assertNotNull($this->sessions->resolve($tokens[count($tokens) - 1]), 'newest session live');
	}
}
