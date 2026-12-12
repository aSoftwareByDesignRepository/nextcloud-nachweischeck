<?php

declare(strict_types=1);

/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NachweisCheck\Tests\Integration;

use OCA\NachweisCheck\Db\ProjectMapper;
use OCA\NachweisCheck\Exception\ConflictException;
use OCA\NachweisCheck\Service\DeadlineService;
use OCA\NachweisCheck\Service\ProjectService;
use Test\TestCase;

class ProjectDraftDeleteIntegrationTest extends TestCase
{
	use NwFixture;

	private const DIRECT_PROJECT_TABLES = [
		'nw_project_member', 'nw_finplan_ver', 'nw_workpackage', 'nw_rate_history',
		'nw_time_entry', 'nw_receipt', 'nw_deviation', 'nw_reallocation',
		'nw_incoming_payment', 'nw_carryover', 'nw_timesheet', 'nw_nachweis',
		'nw_auditor_grant', 'nw_deadline', 'nw_import_batch', 'nw_cofunder',
		'nw_drawdown', 'nw_claim', 'nw_pdesc', 'nw_pdoc', 'nw_partner', 'nw_outbox',
	];

	protected function setUp(): void
	{
		parent::setUp();
		$this->nwInit();
	}

	protected function tearDown(): void
	{
		$this->nwPurge();
		parent::tearDown();
	}

	public function testDeleteDraftRemovesWholeProjectTreeAndKeepsExplicitAuditLog(): void
	{
		$uid = '__nw_it_deldraft__';
		$projectService = \OCP\Server::get(ProjectService::class);
		$p = $this->nwProject($uid);
		$ver = $this->nwActivatePlan($p, [
			['code' => 'PK', 'title' => 'Personal', 'kind' => 'personal', 'budget_minor' => 50000],
			['code' => 'SK', 'title' => 'Sach', 'kind' => 'sach', 'budget_minor' => 20000],
		], $uid);
		$seededPositionIds = array_map(static fn($pos): int => (int)$pos->getId(), $this->nwPositions($ver));
		$this->nwAp($p, 'AP1', array_slice($seededPositionIds, 0, 1), $uid);
		\OCP\Server::get(DeadlineService::class)->recompute($p);

		$pid = (int)$p->getId();
		$planVerIds = $this->nwIds('nw_finplan_ver', $pid);
		$positionIds = [];
		foreach ($planVerIds as $verId) {
			$positionIds = array_merge($positionIds, $this->nwIdsBy('nw_position', 'plan_ver_id', $verId));
		}
		$apIds = $this->nwIds('nw_workpackage', $pid);
		$receiptIds = $this->nwIds('nw_receipt', $pid);
		$grantIds = $this->nwIds('nw_auditor_grant', $pid);
		$partnerIds = $this->nwIds('nw_partner', $pid);

		$before = $this->treeCounts($pid, $planVerIds, $positionIds, $apIds, $receiptIds, $grantIds, $partnerIds);
		foreach (['nw_project_member', 'nw_finplan_ver', 'nw_workpackage', 'nw_deadline', 'position', 'ap_position_by_ap'] as $key) {
			self::assertGreaterThan(0, $before[$key], 'fixture must seed ' . $key);
		}
		self::assertGreaterThan(0, $before['nw_audit_event'], 'fixture must seed the explicit audit log');

		$projectService->deleteDraft($p, $uid);

		self::assertNull(\OCP\Server::get(ProjectMapper::class)->findById($pid));
		$after = $this->treeCounts($pid, $planVerIds, $positionIds, $apIds, $receiptIds, $grantIds, $partnerIds);
		foreach ($after as $key => $count) {
			if ($key === 'nw_audit_event') {
				continue;
			}
			self::assertSame(0, $count, 'draft delete left dependent rows in ' . $key);
		}
		self::assertGreaterThan(0, $after['nw_audit_event'], 'audit events are intentional durable history, not operational dependent rows');
		self::assertSame(1, $this->countWhere('nw_audit_event', 'project_id = ' . $pid . " AND entity = 'project' AND entity_id = " . $pid . " AND action = 'delete'"));
	}

	public function testDeleteDraftRejectsNonDraftWithoutTouchingTree(): void
	{
		$uid = '__nw_it_deldraft_nd__';
		$projectService = \OCP\Server::get(ProjectService::class);
		$p = $this->nwProject($uid);
		$this->nwActivatePlan($p, [
			['code' => 'PK', 'title' => 'Personal', 'kind' => 'personal', 'budget_minor' => 50000],
		], $uid);
		$p = $this->nwActivateProject($p, $uid);
		$pid = (int)$p->getId();
		$beforeMembers = $this->countBy('nw_project_member', 'project_id', $pid);
		$beforePlans = $this->countBy('nw_finplan_ver', 'project_id', $pid);

		try {
			$projectService->deleteDraft($p, $uid);
			self::fail('non-draft project deletion must be rejected');
		} catch (ConflictException $e) {
			self::assertSame('NOT_DELETABLE', $e->getErrorCode());
		}

		self::assertNotNull(\OCP\Server::get(ProjectMapper::class)->findById($pid));
		self::assertSame($beforeMembers, $this->countBy('nw_project_member', 'project_id', $pid));
		self::assertSame($beforePlans, $this->countBy('nw_finplan_ver', 'project_id', $pid));
	}

	/** @param list<int> $planVerIds @param list<int> $positionIds @param list<int> $apIds @param list<int> $receiptIds @param list<int> $grantIds @param list<int> $partnerIds */
	private function treeCounts(int $pid, array $planVerIds, array $positionIds, array $apIds, array $receiptIds, array $grantIds, array $partnerIds): array
	{
		$counts = ['nw_project' => $this->countBy('nw_project', 'id', $pid)];
		foreach (self::DIRECT_PROJECT_TABLES as $table) {
			$counts[$table] = $this->countBy($table, 'project_id', $pid);
		}
		$counts['nw_audit_event'] = $this->countBy('nw_audit_event', 'project_id', $pid);
		$counts['position'] = $this->countIn('nw_position', 'plan_ver_id', $planVerIds);
		$counts['ap_position_by_ap'] = $this->countIn('nw_ap_position', 'ap_id', $apIds);
		$counts['ap_position_by_position'] = $this->countIn('nw_ap_position', 'position_id', $positionIds);
		$counts['apstep'] = $this->countIn('nw_apstep', 'ap_id', $apIds);
		$counts['workreport'] = $this->countIn('nw_workreport', 'ap_id', $apIds);
		$counts['receipt_split_by_receipt'] = $this->countIn('nw_receipt_split', 'receipt_id', $receiptIds);
		$counts['receipt_split_by_position'] = $this->countIn('nw_receipt_split', 'position_id', $positionIds);
		$counts['receipt_split_by_ap'] = $this->countIn('nw_receipt_split', 'ap_id', $apIds);
		$counts['auditor_read'] = $this->countIn('nw_auditor_read', 'grant_id', $grantIds);
		$counts['portal_session'] = $this->countIn('nw_psess', 'partner_id', $partnerIds);
		return $counts;
	}

	private function countBy(string $table, string $col, int $val): int
	{
		return $this->countWhere($table, $col . ' = ' . $val);
	}

	/** @param list<int> $ids */
	private function countIn(string $table, string $col, array $ids): int
	{
		$count = 0;
		foreach ($ids as $id) {
			$count += $this->countBy($table, $col, $id);
		}
		return $count;
	}

	private function countWhere(string $table, string $where): int
	{
		if (!$this->nwDb->tableExists($table)) {
			return 0;
		}
		$qb = $this->nwDb->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'n'))->from($table)->where($where);
		return (int)$qb->executeQuery()->fetchOne();
	}
}
