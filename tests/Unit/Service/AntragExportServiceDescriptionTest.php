<?php

declare(strict_types=1);

namespace OCA\NachweisCheck\Tests\Unit\Service;

use OCA\NachweisCheck\Db\CofunderMapper;
use OCA\NachweisCheck\Db\FinplanVersion;
use OCA\NachweisCheck\Db\Position;
use OCA\NachweisCheck\Db\Project;
use OCA\NachweisCheck\Db\WorkPackage;
use OCA\NachweisCheck\Db\WorkPackageMapper;
use OCA\NachweisCheck\Service\AntragExportService;
use OCA\NachweisCheck\Service\FinplanService;
use OCA\NachweisCheck\Service\ProjectDescriptionService;
use PHPUnit\Framework\TestCase;

class AntragExportServiceDescriptionTest extends TestCase
{
	public function testCsvIncludesDescriptionAndEscapesFormula(): void
	{
		$project = new Project();
		$project->setId(1);
		$project->setName('Projekt =X');
		$project->setUid('alice');

		$ver = new FinplanVersion();
		$ver->setId(10);
		$pos = new Position();
		$pos->setCode('P1');
		$pos->setTitle('Position');
		$pos->setKind('personal');
		$pos->setBudgetMinor(12345);

		$finplan = $this->createMock(FinplanService::class);
		$finplan->method('draftFor')->willReturn($ver);
		$finplan->method('positions')->willReturn([$pos]);

		$ap = new WorkPackage();
		$ap->setCode('AP1');
		$ap->setTitle('AP');
		$aps = $this->createMock(WorkPackageMapper::class);
		$aps->method('findByProject')->willReturn([$ap]);

		$cofunders = $this->createMock(CofunderMapper::class);
		$cofunders->method('findByProject')->willReturn([]);

		$desc = $this->createMock(ProjectDescriptionService::class);
		$desc->method('getForProject')->with(1)->willReturn([
			'ausgangslage' => '=CMD("calc")',
			'ziele' => '+SUM(A1:A2)',
			'inhalt' => 'Normal text',
			'mehrwert' => '@HYPERLINK("x")',
			'updated_at' => null,
		]);

		$svc = new AntragExportService($finplan, $aps, $cofunders, $desc);
		$csv = $svc->buildCsv($project);

		$this->assertStringContainsString('Projektbeschreibung', $csv);
		$this->assertStringContainsString('Normal text', $csv);
		// formula-prefixed values must be neutralized (apostrophe prefix by CsvCell::escape)
		$this->assertStringNotContainsString(';=CMD', $csv);
		$this->assertStringNotContainsString(';+SUM', $csv);
		$this->assertStringNotContainsString(';@HYPERLINK', $csv);
		$this->assertStringContainsString("\"'=CMD(\"\"calc\"\")\"", $csv);
		$this->assertStringContainsString("'+SUM(A1:A2)", $csv);
		$this->assertStringContainsString("\"'@HYPERLINK(\"\"x\"\")\"", $csv);
	}

	public function testPdfIncludesDescription(): void
	{
		$project = new Project();
		$project->setId(1);
		$project->setName('Projekt');
		$project->setUid('alice');
		$ver = new FinplanVersion();
		$ver->setId(10);
		$finplan = $this->createMock(FinplanService::class);
		$finplan->method('draftFor')->willReturn($ver);
		$finplan->method('positions')->willReturn([]);
		$aps = $this->createMock(WorkPackageMapper::class);
		$aps->method('findByProject')->willReturn([]);
		$cofunders = $this->createMock(CofunderMapper::class);
		$cofunders->method('findByProject')->willReturn([]);
		$desc = $this->createMock(ProjectDescriptionService::class);
		$desc->method('getForProject')->willReturn([
			'ausgangslage' => 'Ausgangslage Text',
			'ziele' => null,
			'inhalt' => null,
			'mehrwert' => null,
			'updated_at' => null,
		]);
		$svc = new AntragExportService($finplan, $aps, $cofunders, $desc);
		$pdf = $svc->buildPdf($project);
		$this->assertStringContainsString('Projektbeschreibung', $pdf);
		$this->assertStringContainsString('Ausgangslage Text', $pdf);
	}
}
