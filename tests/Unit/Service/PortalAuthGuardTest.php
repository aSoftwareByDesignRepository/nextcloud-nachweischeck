<?php

declare(strict_types=1);

namespace OCA\NachweisCheck\Tests\Unit\Service;

use OCA\NachweisCheck\Db\PartnerMapper;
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
}
