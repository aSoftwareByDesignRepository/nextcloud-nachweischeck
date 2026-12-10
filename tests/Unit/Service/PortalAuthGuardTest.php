<?php

declare(strict_types=1);

namespace OCA\NachweisCheck\Tests\Unit\Service;

use OCA\NachweisCheck\Db\Partner;
use OCA\NachweisCheck\Db\PartnerMapper;
use OCA\NachweisCheck\Db\PortalSession;
use OCA\NachweisCheck\Db\PortalSessionMapper;
use OCA\NachweisCheck\Exception\NwException;
use OCA\NachweisCheck\Service\PortalAuthGuard;
use OCA\NachweisCheck\Service\PortalSessionService;
use OCA\NachweisCheck\Service\TokenService;
use OCP\IDBConnection;
use OCP\IRequest;
use PHPUnit\Framework\TestCase;

class PortalAuthGuardTest extends TestCase
{
	public function testRequirePortalHeaderRejectsMissing(): void
	{
		$request = $this->createMock(IRequest::class);
		$request->method('getHeader')->with('X-NW-Portal')->willReturn('');
		$guard = new PortalAuthGuard(
			$this->createMock(PortalSessionService::class),
			$this->createMock(PortalSessionMapper::class),
			$this->createMock(PartnerMapper::class),
			$this->createMock(TokenService::class),
			$this->createMock(IDBConnection::class),
			$request,
		);
		$this->expectException(NwException::class);
		$this->expectExceptionMessage('This endpoint requires the X-NW-Portal header.');
		$guard->requirePortalHeader();
	}

	public function testRequirePortalHeaderAcceptsOne(): void
	{
		$request = $this->createMock(IRequest::class);
		$request->method('getHeader')->with('X-NW-Portal')->willReturn('1');
		$guard = new PortalAuthGuard(
			$this->createMock(PortalSessionService::class),
			$this->createMock(PortalSessionMapper::class),
			$this->createMock(PartnerMapper::class),
			$this->createMock(TokenService::class),
			$this->createMock(IDBConnection::class),
			$request,
		);
		$guard->requirePortalHeader();
		$this->assertTrue(true);
	}

	/**
	 * FM-Z5 (spec §13): a revoke landing between resolve and write wins —
	 * inWriteTx re-reads the session + partner state inside the transaction
	 * and refuses before $fn runs. Added by independent review 2026-12-10.
	 */
	public function testInWriteTxRefusesWhenPartnerRevokedInsideTransaction(): void
	{
		$session = new PortalSession();
		$session->setPartnerId(7);
		$session->setExpiresAt(new \DateTime('+1 hour'));
		$session->setAbsExpiresAt(new \DateTime('+1 day'));

		$sessionMapper = $this->createMock(PortalSessionMapper::class);
		$sessionMapper->method('findByTokenHash')->with('hash-of-token')->willReturn($session);

		$revokedPartner = new Partner();
		$revokedPartner->setState(Partner::STATE_REVOKED);
		$partnerMapper = $this->createMock(PartnerMapper::class);
		$partnerMapper->method('findById')->with(7)->willReturn($revokedPartner);

		$tokens = $this->createMock(TokenService::class);
		$tokens->method('hash')->with('valid-token')->willReturn('hash-of-token');

		$db = $this->createMock(IDBConnection::class);
		$db->expects($this->once())->method('beginTransaction');
		$db->expects($this->never())->method('commit');
		$db->expects($this->once())->method('rollBack');

		$guard = new PortalAuthGuard(
			$this->createMock(PortalSessionService::class),
			$sessionMapper,
			$partnerMapper,
			$tokens,
			$db,
			$this->createMock(IRequest::class),
		);

		$writeRan = false;
		try {
			$guard->inWriteTx('valid-token', function () use (&$writeRan): void {
				$writeRan = true;
			});
			$this->fail('revoked partner inside the write transaction must refuse');
		} catch (NwException $e) {
			$this->assertSame(401, $e->getHttpStatus());
			$this->assertSame('UNAUTHORIZED', $e->getErrorCode());
		}
		$this->assertFalse($writeRan, 'the write callable must never run for a revoked partner');
	}

	/** FM-Z5 happy path: live session + active partner → $fn runs, commits. */
	public function testInWriteTxRunsAndCommitsForActivePartner(): void
	{
		$session = new PortalSession();
		$session->setPartnerId(7);
		$session->setExpiresAt(new \DateTime('+1 hour'));
		$session->setAbsExpiresAt(new \DateTime('+1 day'));

		$sessionMapper = $this->createMock(PortalSessionMapper::class);
		$sessionMapper->method('findByTokenHash')->willReturn($session);

		$activePartner = new Partner();
		$activePartner->setState(Partner::STATE_ACTIVE);
		$partnerMapper = $this->createMock(PartnerMapper::class);
		$partnerMapper->method('findById')->with(7)->willReturn($activePartner);

		$tokens = $this->createMock(TokenService::class);
		$tokens->method('hash')->willReturn('hash-of-token');

		$db = $this->createMock(IDBConnection::class);
		$db->expects($this->once())->method('beginTransaction');
		$db->expects($this->once())->method('commit');
		$db->expects($this->never())->method('rollBack');

		$guard = new PortalAuthGuard(
			$this->createMock(PortalSessionService::class),
			$sessionMapper,
			$partnerMapper,
			$tokens,
			$db,
			$this->createMock(IRequest::class),
		);

		$result = $guard->inWriteTx('valid-token', static fn (Partner $p): string => 'wrote-for-' . $p->getState());
		$this->assertSame('wrote-for-active', $result);
	}
}
