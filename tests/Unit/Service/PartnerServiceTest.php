<?php

declare(strict_types=1);

namespace OCA\NachweisCheck\Tests\Unit\Service;

use OCA\NachweisCheck\Db\Partner;
use OCA\NachweisCheck\Db\PartnerMapper;
use OCA\NachweisCheck\Db\ProjectMember;
use OCA\NachweisCheck\Db\ProjectMemberMapper;
use OCA\NachweisCheck\Db\MailOutboxMapper;
use OCA\NachweisCheck\Db\ProjectMapper;
use OCA\NachweisCheck\Exception\ValidationException;
use OCA\NachweisCheck\Service\AuditService;
use OCA\NachweisCheck\Service\MailOutboxService;
use OCA\NachweisCheck\Service\PartnerService;
use OCA\NachweisCheck\Service\PortalSessionService;
use OCP\IURLGenerator;
use OCP\IDBConnection;
use Test\TestCase;

class PartnerServiceTest extends TestCase
{
	private function svc(): array
	{
		$partners = $this->createMock(PartnerMapper::class);
		$members = $this->createMock(ProjectMemberMapper::class);
		$audit = $this->createMock(AuditService::class);
		$db = $this->createMock(IDBConnection::class);
		$outbox = $this->createMock(MailOutboxService::class);
		$outboxMapper = $this->createMock(MailOutboxMapper::class);
		$projects = $this->createMock(ProjectMapper::class);
		$urls = $this->createMock(IURLGenerator::class);
		$portalSessions = $this->createMock(PortalSessionService::class);
		$svc = new PartnerService($partners, $members, $audit, $db, $outbox, $outboxMapper, $projects, $urls, $portalSessions);
		return [$svc, $partners, $members, $audit];
	}

	public function testCreateNormalizesAndMirrorsMemberRow(): void
	{
		[$svc, $partners, $members, $audit] = $this->svc();
		$partners->method('findByProjectAndEmail')->willReturn(null);
		$partners->expects($this->once())->method('insert')
			->willReturnCallback(static function (Partner $p): Partner {
				$p->setId(42);
				return $p;
			});
		$members->expects($this->once())->method('insert')
			->willReturnCallback(static function (ProjectMember $m): ProjectMember {
				// partner mirror row: uid partner:<id>, role partner
				if ($m->getUid() !== 'partner:42' || $m->getRole() !== 'partner') {
					throw new \RuntimeException('bad mirror row');
				}
				$m->setId(7);
				return $m;
			});
		$audit->expects($this->once())->method('record')
			->with(1, 'partner', 42, 'create', 'lead');
		$partner = $svc->create(1, '  Partner@Example.ORG ', 'Petra Partner', 'ACME', null, 'lead');
		$this->assertSame('partner@example.org', $partner->getEmail());
		$this->assertSame(Partner::STATE_INVITED, $partner->getState());
		$this->assertTrue($partner->getMailRemind());
		$this->assertSame('partner:42', PartnerService::memberUid(42));
	}

	public function testCreateInvalidEmailRejected(): void
	{
		[$svc, $partners] = $this->svc();
		$partners->expects($this->never())->method('insert');
		$this->expectException(ValidationException::class);
		$svc->create(1, 'not-an-email', null, null, null, 'lead');
	}

	public function testCreateDuplicateRejected(): void
	{
		[$svc, $partners] = $this->svc();
		$existing = new Partner();
		$partners->method('findByProjectAndEmail')->willReturn($existing);
		$partners->expects($this->never())->method('insert');
		$this->expectException(ValidationException::class);
		$svc->create(1, 'dup@example.org', null, null, null, 'lead');
	}

	public function testRevokeSetsStateAndAudits(): void
	{
		[$svc, $partners, $members, $audit] = $this->svc();
		$p = new Partner();
		$p->setId(3);
		$p->setProjectId(1);
		$p->setState(Partner::STATE_ACTIVE);
		$partners->method('findById')->willReturn($p);
		$partners->method('update')->willReturnCallback(static fn(Partner $x): Partner => $x);
		$audit->expects($this->once())->method('record')
			->with(1, 'partner', 3, 'revoke', 'lead');
		$out = $svc->revoke(1, 3, 'lead');
		$this->assertSame(Partner::STATE_REVOKED, $out->getState());
	}

	public function testMailRemindSyncsMirrorMember(): void
	{
		[$svc, $partners, $members, $audit] = $this->svc();
		$p = new Partner();
		$p->setId(3);
		$p->setProjectId(1);
		$p->setMailRemind(true);
		$partners->method('findById')->willReturn($p);
		$partners->method('update')->willReturnCallback(static fn(Partner $x): Partner => $x);
		$m = new ProjectMember();
		$m->setUid('partner:3');
		$m->setMailRemind(true);
		$members->method('findByProjectAndUid')->willReturn($m);
		$members->method('update')->willReturnCallback(static fn(ProjectMember $x): ProjectMember => $x);
		$audit->expects($this->once())->method('record')
			->with(1, 'partner', 3, 'mail_remind', 'lead');
		$out = $svc->setMailRemind(1, 3, false, 'lead');
		$this->assertFalse($out->getMailRemind());
		$this->assertFalse($m->getMailRemind());
	}
}
