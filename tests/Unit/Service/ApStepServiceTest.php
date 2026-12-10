<?php

declare(strict_types=1);

namespace OCA\NachweisCheck\Tests\Unit\Service;

use OCA\NachweisCheck\Db\ApStep;
use OCA\NachweisCheck\Db\ApStepMapper;
use OCA\NachweisCheck\Db\WorkPackage;
use OCA\NachweisCheck\Db\WorkPackageMapper;
use OCA\NachweisCheck\Exception\NotFoundException;
use OCA\NachweisCheck\Exception\ValidationException;
use OCA\NachweisCheck\Service\ApStepService;
use OCA\NachweisCheck\Service\AuditService;
use Test\TestCase;

class ApStepServiceTest extends TestCase
{
	private function svc(?WorkPackage $ap = null): array
	{
		$mapper = $this->createMock(ApStepMapper::class);
		$apMapper = $this->createMock(WorkPackageMapper::class);
		$apMapper->method('findById')->willReturn($ap);
		$audit = $this->createMock(AuditService::class);
		return [new ApStepService($mapper, $apMapper, $audit), $mapper, $audit];
	}

	private function ap(int $projectId = 1): WorkPackage
	{
		$ap = new WorkPackage();
		$ap->setId(9);
		$ap->setProjectId($projectId);
		return $ap;
	}

	public function testCreateInDraftOkAndAudited(): void
	{
		[$svc, $mapper, $audit] = $this->svc($this->ap());
		$mapper->method('countByAp')->willReturn(3);
		$mapper->expects($this->once())->method('insert')
			->willReturnCallback(static function (ApStep $s): ApStep {
				$s->setId(11);
				return $s;
			});
		$audit->expects($this->once())->method('record')
			->with(1, 'ap_step', 11, 'create', 'admin');
		$step = $svc->create(1, 9, 'Kickoff', 'Agenda', null, 'admin');
		$this->assertFalse($step->getDone());
		$this->assertSame(3, $step->getSort());
	}

	public function testCreateForeignApIs404(): void
	{
		[$svc] = $this->svc($this->ap(2));
		$this->expectException(NotFoundException::class);
		$svc->create(1, 9, 'Kickoff', null, null, 'admin');
	}

	public function testCreateLongTitleRejected(): void
	{
		[$svc] = $this->svc($this->ap());
		$this->expectException(ValidationException::class);
		$svc->create(1, 9, str_repeat('a', 191), null, null, 'admin');
	}

	public function testDoneToggleIsAuditFree(): void
	{
		[$svc, $mapper, $audit] = $this->svc($this->ap());
		$step = new ApStep();
		$step->setId(5);
		$step->setApId(9);
		$mapper->method('findById')->willReturn($step);
		$mapper->method('update')->willReturnCallback(static fn(ApStep $s): ApStep => $s);
		$audit->expects($this->never())->method('record');
		$out = $svc->setDone(1, 9, 5, true);
		$this->assertTrue($out->getDone());
	}

	public function testDeleteAudited(): void
	{
		[$svc, $mapper, $audit] = $this->svc($this->ap());
		$step = new ApStep();
		$step->setId(5);
		$step->setApId(9);
		$step->setTitle('Old');
		$mapper->method('findById')->willReturn($step);
		$mapper->expects($this->once())->method('delete')->with($step);
		$audit->expects($this->once())->method('record')
			->with(1, 'ap_step', 5, 'delete', 'admin');
		$svc->delete(1, 9, 5, 'admin');
	}
}
