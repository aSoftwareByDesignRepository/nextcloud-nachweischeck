<?php

declare(strict_types=1);

namespace OCA\NachweisCheck\Tests\Unit\Service;

use OCA\NachweisCheck\Db\PortalSession;
use OCA\NachweisCheck\Db\PortalSessionMapper;
use OCA\NachweisCheck\Service\PortalSessionService;
use OCA\NachweisCheck\Service\TokenService;
use OCP\AppFramework\Db\Entity;
use OCP\DB\Exception as DbException;
use OCP\IDBConnection;
use PHPUnit\Framework\TestCase;

class PortalSessionServiceTest extends TestCase
{
	public function testCreateRemintsAndRetriesWhenTokenHashHitsUniqueIndex(): void
	{
		$mapper = $this->createMock(PortalSessionMapper::class);
		$mapper->method('findActiveByPartner')->with(7)->willReturn([]);
		$unique = $this->createMock(DbException::class);
		$unique->method('getReason')->willReturn(DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION);
		$mapper->expects($this->exactly(2))->method('insert')
			->willReturnCallback(function (Entity $entity) use ($unique): Entity {
				static $call = 0;
				$call++;
				if ($call === 1) {
					throw $unique;
				}
				return $entity;
			});
		$tokens = $this->createMock(TokenService::class);
		$tokens->expects($this->exactly(2))->method('mint')
			->willReturnOnConsecutiveCalls(['token-one', 'hash-one'], ['token-two', 'hash-two']);

		$svc = new PortalSessionService($mapper, $tokens, $this->createMock(IDBConnection::class));
		[$token, $row] = $svc->create(7, 'UA-Test');
		$this->assertSame('token-two', $token);
		$this->assertInstanceOf(PortalSession::class, $row);
		$this->assertSame('hash-two', $row->getTokenHash());
	}
}
