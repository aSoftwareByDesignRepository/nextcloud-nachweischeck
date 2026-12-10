<?php

declare(strict_types=1);

namespace OCA\NachweisCheck\Tests\Unit\Service;

use OCA\NachweisCheck\Db\ApStep;
use OCA\NachweisCheck\Db\ApStepMapper;
use OCA\NachweisCheck\Db\Deadline;
use OCA\NachweisCheck\Db\DeadlineMapper;
use OCA\NachweisCheck\Db\Partner;
use OCA\NachweisCheck\Db\Project;
use OCA\NachweisCheck\Db\ProjectDocument;
use OCA\NachweisCheck\Db\ProjectDocumentMapper;
use OCA\NachweisCheck\Db\ProjectMapper;
use OCA\NachweisCheck\Db\WorkPackage;
use OCA\NachweisCheck\Db\WorkPackageMapper;
use OCA\NachweisCheck\Db\WorkReport;
use OCA\NachweisCheck\Db\WorkReportMapper;
use OCA\NachweisCheck\Service\AuditService;
use OCA\NachweisCheck\Service\PortalSubmissionService;
use OCP\Files\IRootFolder;
use PHPUnit\Framework\TestCase;

class PortalSubmissionServiceOverviewTest extends TestCase
{
	public function testOverviewIsWhitelistOnlyAndScopedToOwnSubmissions(): void
	{
		$partner = new Partner();
		$partner->setId(7);
		$partner->setProjectId(42);
		$partner->setDisplayName('Max Partner');
		$partner->setOrgName('Org');
		$partner->setState('active');

		$project = new Project();
		$project->setId(42);
		$project->setName('Projekt X');
		$project->setState('active');
		$project->setFunderRef('SECRET-REF'); // must not leak

		$ap = new WorkPackage();
		$ap->setId(5);
		$ap->setProjectId(42);
		$ap->setCode('AP1');
		$ap->setTitle('Arbeitspaket 1');

		$step = new ApStep();
		$step->setId(9);
		$step->setApId(5);
		$step->setTitle('Schritt');
		$step->setDone(false);

		$deadline = new Deadline();
		$deadline->setId(11);
		$deadline->setProjectId(42);
		$deadline->setKind('report');
		$deadline->setDueDate(new \DateTime('+10 days'));

		$report = new WorkReport();
		$report->setId(3);
		$report->setApId(5);
		$report->setPeriod('2026-12');
		$report->setState('submitted');
		$report->setSummary('s');
		$report->setOutcome('o');
		$report->setCreatedAt(new \DateTime('2026-12-01T10:00:00Z'));

		$doc = new ProjectDocument();
		$doc->setId(8);
		$doc->setProjectId(42);
		$doc->setKind('partner_in');
		$doc->setLabel('report.pdf');
		$doc->setNeedsReview(true);
		$doc->setCreatedAt(new \DateTime('2026-12-02T10:00:00Z'));

		$projects = $this->createMock(ProjectMapper::class);
		$projects->method('findById')->with(42)->willReturn($project);
		$aps = $this->createMock(WorkPackageMapper::class);
		$aps->method('findByProject')->with(42)->willReturn([$ap]);
		$steps = $this->createMock(ApStepMapper::class);
		$steps->method('findByAp')->with(5)->willReturn([$step]);
		$deadlines = $this->createMock(DeadlineMapper::class);
		$deadlines->method('findByProject')->with(42)->willReturn([$deadline]);
		$reports = $this->createMock(WorkReportMapper::class);
		$reports->expects($this->once())->method('findByAuthor')->with('partner:7')->willReturn([$report]);
		$documents = $this->createMock(ProjectDocumentMapper::class);
		$documents->expects($this->once())->method('findByUploader')->with(42, 'partner:7')->willReturn([$doc]);

		$svc = new PortalSubmissionService(
			$projects, $aps, $steps, $deadlines, $reports, $documents,
			$this->createMock(AuditService::class),
			$this->createMock(IRootFolder::class),
		);

		$out = $svc->overview($partner);

		$this->assertSame(['id', 'name', 'state'], array_keys($out['project']));
		$this->assertSame(['id', 'display_name', 'org_name', 'state'], array_keys($out['partner']));
		$this->assertSame(['id', 'code', 'title', 'steps'], array_keys($out['workpackages'][0]));
		$this->assertSame(['id', 'title', 'done'], array_keys($out['workpackages'][0]['steps'][0]));
		$this->assertSame(['id', 'kind', 'due_date'], array_keys($out['deadlines'][0]));
		$this->assertSame(['id', 'ap_id', 'ap_code', 'period', 'state', 'summary', 'outcome', 'created_at'], array_keys($out['reports'][0]));
		$this->assertSame(['id', 'kind', 'label', 'needs_review', 'created_at'], array_keys($out['documents'][0]));

		$json = json_encode($out);
		$this->assertStringNotContainsString('SECRET-REF', (string)$json);
		$this->assertStringNotContainsString('budget', (string)$json);
		$this->assertStringNotContainsString('salary', (string)$json);
		$this->assertStringNotContainsString('rate', (string)$json);
		$this->assertStringNotContainsString('finance', (string)$json);
		$this->assertStringNotContainsString('payment', (string)$json);
		$this->assertStringNotContainsString('funderRef', (string)$json);
	}
}
