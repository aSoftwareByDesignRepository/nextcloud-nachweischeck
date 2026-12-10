<?php

declare(strict_types=1);

namespace OCA\NachweisCheck\Tests\Unit;

use OCA\NachweisCheck\Support\DeadlineCalculator;
use Test\TestCase;

class DeadlineCalculatorTest extends TestCase
{
	private const FLAGS = [
		'final_months' => 6, 'zwischen_enabled' => true,
		'zwischen_months' => 2, 'bew_end_warn_days' => 30,
	];

	public function testFinalAndWarningAndZwischen(): void
	{
		$out = DeadlineCalculator::forProject(1, '2026-01-01', '2027-06-30', self::FLAGS, []);
		$byKind = [];
		foreach ($out as $d) {
			$byKind[$d['kind']][] = $d;
		}
		// final: end of month 6 months after 2027-06-30 -> 2027-12-31
		$this->assertSame('2027-12-31', $byKind['nachweis_frist'][0]['due_date']);
		// warning 30d before end
		$this->assertSame('2027-05-31', $byKind['bew_end_warning'][0]['due_date']);
		// one zwischen for 2026 year boundary: due end of Feb 2027
		$this->assertCount(1, $byKind['zwischennachweis']);
		$this->assertSame('2027-02-28', $byKind['zwischennachweis'][0]['due_date']);
	}

	public function testDedupeKeysStable(): void
	{
		$a = DeadlineCalculator::forProject(7, '2026-01-01', '2026-12-31', self::FLAGS, []);
		$b = DeadlineCalculator::forProject(7, '2026-01-01', '2026-12-31', self::FLAGS, []);
		$this->assertSame(array_column($a, 'dedupe_key'), array_column($b, 'dedupe_key'));
	}

	public function testNoEndNoDeadlines(): void
	{
		$this->assertSame([], DeadlineCalculator::forProject(1, '2026-01-01', null, self::FLAGS, []));
	}

	public function testApEndsIncluded(): void
	{
		$out = DeadlineCalculator::forProject(1, '2026-01-01', '2026-12-31', self::FLAGS,
			[['id' => 9, 'end_date' => '2026-08-15']]);
		$kinds = array_column($out, 'kind');
		$this->assertContains('ap_end', $kinds);
	}

	// FM-07 report cadence ---------------------------------------------------

	public function testReportMonthlyNextTwoAfterToday(): void
	{
		$out = DeadlineCalculator::reportFor('monthly', null, '2026-01-15', '2026-12-10');
		$this->assertCount(2, $out);
		$this->assertSame(['report_2026-12-15', 'report_2027-01-15'], array_column($out, 'dedupe_key'));
		$this->assertSame(['report', 'report'], array_column($out, 'kind'));
	}

	public function testReportWeeklyAndCustom(): void
	{
		$weekly = DeadlineCalculator::reportFor('weekly', null, '2026-12-01', '2026-12-10');
		$this->assertSame(['2026-12-15', '2026-12-22'], array_column($weekly, 'due_date'));
		$custom = DeadlineCalculator::reportFor('custom', 30, '2026-11-20', '2026-12-10');
		$this->assertSame(['2026-12-20', '2027-01-19'], array_column($custom, 'due_date'));
	}

	public function testReportNullOrInvalidCadenceIsOptOut(): void
	{
		$this->assertSame([], DeadlineCalculator::reportFor(null, null, '2026-01-01', '2026-12-10'));
		$this->assertSame([], DeadlineCalculator::reportFor('', null, '2026-01-01', '2026-12-10'));
		$this->assertSame([], DeadlineCalculator::reportFor('custom', null, '2026-01-01', '2026-12-10'));
		$this->assertSame([], DeadlineCalculator::reportFor('custom', 0, '2026-01-01', '2026-12-10'));
		$this->assertSame([], DeadlineCalculator::reportFor('custom', 366, '2026-01-01', '2026-12-10'));
		$this->assertSame([], DeadlineCalculator::reportFor('yearly', null, '2026-01-01', '2026-12-10'));
	}

	public function testZwischenSkippedWhenYearEndEqualsBewEnd(): void
	{
		$out = DeadlineCalculator::forProject(1, '2026-01-01', '2026-12-31', self::FLAGS, []);
		$kinds = array_column($out, 'kind');
		$this->assertNotContains('zwischennachweis', $kinds);
		$this->assertContains('nachweis_frist', $kinds);
	}

}
