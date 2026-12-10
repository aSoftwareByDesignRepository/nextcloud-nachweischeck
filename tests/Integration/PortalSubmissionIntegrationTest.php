<?php

declare(strict_types=1);

/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * FM-09 Slice-3 proof (DB-backed, real Files): partner submissions
 * against the live tables — report lands `submitted` with
 * `partner:<id>` author, foreign-scope uniform 404, pre-review delete
 * allowed / post-review 409, upload stored as
 * partner_in+needs_review in the Eingang folder, lead review via
 * ProjectDocumentService::markReviewed unlocking the 409 guard,
 * 10/day upload cap; plus partner lifecycle: invite caps (max 3,
 * ≥24h apart, TH-02) and DSGVO anonymize (scrub + revoke, submissions
 * kept). Oracle/HTTP legs are proven by the live exercise; this file
 * proves the service/DB mechanics underneath.
 */

namespace OCA\NachweisCheck\Tests\Integration;

use OCA\NachweisCheck\Db\Partner;
use OCA\NachweisCheck\Db\ProjectDocument;
use OCA\NachweisCheck\Db\ProjectDocumentMapper;
use OCA\NachweisCheck\Db\WorkReportMapper;
use OCA\NachweisCheck\Exception\ConflictException;
use OCA\NachweisCheck\Exception\NotFoundException;
use OCA\NachweisCheck\Exception\NwException;
use OCA\NachweisCheck\Service\PartnerService;
use OCA\NachweisCheck\Service\PortalSessionService;
use OCA\NachweisCheck\Service\PortalSubmissionService;
use OCA\NachweisCheck\Service\ProjectDocumentService;
use OCP\Files\IRootFolder;
use OCP\IUserManager;
use Test\TestCase;

class PortalSubmissionIntegrationTest extends TestCase
{
	use NwFixture;

	private const USER = 'nwportalit';

	private PortalSubmissionService $submissions;
	private PartnerService $partners;
	private ProjectDocumentMapper $documents;
	private WorkReportMapper $reports;
	private IRootFolder $rootFolder;

	protected function setUp(): void
	{
		parent::setUp();
		$this->nwInit();
		$um = \OCP\Server::get(IUserManager::class);
		if ($um->get(self::USER) === null) {
			$um->createUser(self::USER, 'NwPortalIt-' . bin2hex(random_bytes(4)) . '!');
		}
		$this->submissions = \OCP\Server::get(PortalSubmissionService::class);
		$this->partners = \OCP\Server::get(PartnerService::class);
		$this->documents = \OCP\Server::get(ProjectDocumentMapper::class);
		$this->reports = \OCP\Server::get(WorkReportMapper::class);
		$this->rootFolder = \OCP\Server::get(IRootFolder::class);
	}

	protected function tearDown(): void
	{
		$this->nwPurge();
		// Uploaded Eingang nodes live in the fixture user's Files — remove
		// the whole NachweisCheck tree so runs leave no files behind.
		try {
			$home = $this->rootFolder->getUserFolder(self::USER);
			if ($home->nodeExists('NachweisCheck')) {
				$home->get('NachweisCheck')->delete();
			}
		} catch (\Throwable) {
			// user may not exist in this run — nothing to clean
		}
		parent::tearDown();
	}

	/** @return array{0:int,1:int,2:Partner} [projectId, apId, partner] */
	private function world(): array
	{
		$p = $this->nwProject(self::USER);
		$ver = $this->nwActivatePlan($p, [
			['code' => 'PK', 'title' => 'Personal', 'kind' => 'personal', 'budget_minor' => 100000],
		], self::USER);
		$positions = \OCP\Server::get(\OCA\NachweisCheck\Service\FinplanService::class)->positions($ver);
		$posId = (int)($positions[0]->getId() ?? 0);
		self::assertGreaterThan(0, $posId, 'fixture plan must seed a position');
		$ap = $this->nwAp($p, 'AP1', [$posId], self::USER);
		$partner = $this->partners->create(
			$p->getId(),
			'nwt-sub-' . bin2hex(random_bytes(4)) . '@example.org',
			'Portal Partner',
			'Partner Org',
			null,
			self::USER,
		);
		return [$p->getId(), (int)$ap->getId(), $partner];
	}

	private function pdfTmp(): string
	{
		$tmp = tempnam(sys_get_temp_dir(), 'nwpdf');
		self::assertIsString($tmp);
		file_put_contents($tmp, "%PDF-1.4\n% portal integration fixture\n");
		return $tmp;
	}

	public function testReportLandsSubmittedWithPartnerAuthor(): void
	{
		[$projectId, $apId, $partner] = $this->world();
		$created = $this->submissions->createReport($partner, $apId, '2026-10', 'Fortschritt', 'Zwischenergebnis');
		self::assertSame('submitted', $created['state']);
		$row = $this->reports->findById($created['id']);
		self::assertNotNull($row);
		self::assertSame('partner:' . (int)$partner->getId(), $row->getAuthorUid());
		self::assertSame('submitted', $row->getState(), 'portal reports skip draft → lead review queue');

		// Pre-review delete allowed; post-review refused with 409.
		$this->submissions->deleteReport($partner, $created['id']);
		self::assertNull($this->reports->findById($created['id']));

		$again = $this->submissions->createReport($partner, $apId, '2026-11', 'Zweiter', '');
		$row2 = $this->reports->findById($again['id']);
		$row2->setState('accepted');
		$this->reports->update($row2);
		try {
			$this->submissions->deleteReport($partner, $again['id']);
			self::fail('accepted report must refuse partner deletion');
		} catch (ConflictException $e) {
			self::assertSame(409, $e->getHttpStatus());
		}
	}

	public function testForeignScopeIsUniform404(): void
	{
		[$projectId, $apId, $partner] = $this->world();
		[$otherProjectId, $otherApId] = $this->world();

		try {
			$this->submissions->createReport($partner, $otherApId, '2026-10', 'Fremd', '');
			self::fail('foreign AP must 404');
		} catch (NotFoundException) {
			self::assertTrue(true);
		}

		$created = $this->submissions->createReport($partner, $apId, '2026-10', 'Eigen', '');
		$alien = $this->partners->create(
			$otherProjectId,
			'nwt-sub-' . bin2hex(random_bytes(4)) . '@example.org',
			'Alien Partner',
			null,
			null,
			self::USER,
		);
		try {
			$this->submissions->deleteReport($alien, $created['id']);
			self::fail('foreign partner delete must 404');
		} catch (NotFoundException) {
			self::assertTrue(true);
		}
	}

	public function testUploadReviewGateLifecycle(): void
	{
		[$projectId, $apId, $partner] = $this->world();
		$tmp = $this->pdfTmp();
		try {
			$created = $this->submissions->uploadDoc($partner, $tmp, 'bericht.pdf', 'Quartalsbericht');
		} finally {
			@unlink($tmp);
		}
		self::assertSame('partner_in', $created['kind']);
		self::assertTrue($created['needs_review']);

		$doc = $this->documents->findById($created['id']);
		self::assertNotNull($doc);
		self::assertSame(ProjectDocumentService::SOURCE_PARTNER, $doc->getSource());
		self::assertTrue((bool)$doc->getNeedsReview(), 'NN-01: partner input always lands needs_review=1');

		// Real Files node in the Eingang folder of the project creator:
		// stored name derives from the client name (label is separate).
		$folder = $this->rootFolder->getUserFolder(self::USER)
			->get('NachweisCheck/Eingang/' . $projectId);
		self::assertSame($doc->getFileId(), (int)$folder->get('bericht.pdf')->getId(), 'stored under Eingang/<project>');

		// Pre-review partner delete OK.
		$this->submissions->deleteDoc($partner, $created['id']);
		self::assertNull($this->documents->findById($created['id']));

		// Second upload → lead review clears the flag → partner delete 409.
		$tmp2 = $this->pdfTmp();
		try {
			$created2 = $this->submissions->uploadDoc($partner, $tmp2, 'zweiter.pdf', null);
		} finally {
			@unlink($tmp2);
		}
		$reviewed = \OCP\Server::get(ProjectDocumentService::class)
			->markReviewed($projectId, $created2['id'], self::USER);
		self::assertFalse($reviewed['needs_review'], 'lead review clears the gate flag (AC-5)');
		try {
			$this->submissions->deleteDoc($partner, $created2['id']);
			self::fail('reviewed document must refuse partner deletion');
		} catch (ConflictException $e) {
			self::assertSame(409, $e->getHttpStatus());
		}
	}

	public function testUploadDailyCapRefusesEleventh(): void
	{
		[$projectId, $apId, $partner] = $this->world();
		$uid = PortalSubmissionService::authorUid($partner);
		for ($i = 0; $i < PortalSubmissionService::DAILY_UPLOAD_CAP; $i++) {
			$doc = new ProjectDocument();
			$doc->setProjectId($projectId);
			$doc->setKind('partner_in');
			$doc->setFileId(424242);
			$doc->setLabel('seed-' . $i);
			$doc->setSource(ProjectDocumentService::SOURCE_PARTNER);
			$doc->setNeedsReview(true);
			$doc->setUploadedBy($uid);
			$doc->setCreatedAt(new \DateTime());
			$this->documents->insert($doc);
		}
		$tmp = $this->pdfTmp();
		try {
			$this->submissions->uploadDoc($partner, $tmp, 'elf.pdf', null);
			self::fail('11th daily upload must be refused (AC-6)');
		} catch (NwException $e) {
			self::assertSame(429, $e->getHttpStatus());
			self::assertSame('upload_daily_cap', $e->getErrorCode());
		} finally {
			@unlink($tmp);
		}
	}

	public function testInviteCapsSpacingAndMaximum(): void
	{
		[$projectId, , $partner] = $this->world();
		// create() already queued invite #1.
		self::assertFalse($this->partners->resendInvite($projectId, (int)$partner->getId(), self::USER), 'second invite within 24h refused (TH-02)');
		$this->backdateInvites((int)$partner->getId(), '-25 hours');
		self::assertTrue($this->partners->resendInvite($projectId, (int)$partner->getId(), self::USER), 'invite #2 after 24h');
		$this->backdateInvites((int)$partner->getId(), '-25 hours');
		self::assertTrue($this->partners->resendInvite($projectId, (int)$partner->getId(), self::USER), 'invite #3 after 24h');
		$this->backdateInvites((int)$partner->getId(), '-25 hours');
		self::assertFalse($this->partners->resendInvite($projectId, (int)$partner->getId(), self::USER), '4th invite exceeds max 3 (TH-02)');
	}

	private function backdateInvites(int $partnerId, string $when): void
	{
		$qb = $this->nwDb->getQueryBuilder();
		$qb->update('nw_outbox')
			->set('created_at', $qb->createNamedParameter(new \DateTime($when), 'datetime'))
			->where($qb->expr()->like('idem_key', $qb->createNamedParameter('invite:' . $partnerId . ':%')))
			->executeStatement();
	}

	public function testNachweisPayloadExcludesUnreviewedPartnerReport(): void
	{
		[$projectId, $apId, $partner] = $this->world();
		$created = $this->submissions->createReport($partner, $apId, '2026-10', 'Partnerfortschritt', 'Zwischenergebnis');
		$project = \OCP\Server::get(\OCA\NachweisCheck\Db\ProjectMapper::class)->findById($projectId);
		$svc = \OCP\Server::get(\OCA\NachweisCheck\Service\NachweisService::class);

		$payload = $svc->buildPayload($project, 'final', '2026-01-01', '2026-12-31');
		$section = $payload['sachbericht'][0] ?? null;
		self::assertNotNull($section);
		self::assertSame([], $section['reports'], 'unreviewed partner report must not enter the stored funder payload (NN-01)');

		$row = $this->reports->findById($created['id']);
		$row->setState('accepted');
		$this->reports->update($row);
		$payload = $svc->buildPayload($project, 'final', '2026-01-01', '2026-12-31');
		self::assertCount(1, $payload['sachbericht'][0]['reports'], 'lead-accepted partner report flows into the payload');
		self::assertSame('2026-10', $payload['sachbericht'][0]['reports'][0]['period']);
	}

	public function testAnonymizeScrubsRevokesKeepsSubmissions(): void
	{
		[$projectId, $apId, $partner] = $this->world();
		$created = $this->submissions->createReport($partner, $apId, '2026-10', 'Belegbericht', '');
		$pid = (int)$partner->getId();
		[$token] = \OCP\Server::get(PortalSessionService::class)->create($pid, 'UA-Test');
		self::assertNotNull(\OCP\Server::get(PortalSessionService::class)->resolve($token));

		$out = $this->partners->anonymize($projectId, $pid, self::USER);
		self::assertSame('deleted-partner-' . $pid . '@invalid', $out->getEmail());
		self::assertSame(Partner::STATE_REVOKED, $out->getState());
		self::assertNull($out->getDisplayName());
		self::assertNull($out->getOrgName());
		self::assertNull(\OCP\Server::get(PortalSessionService::class)->resolve($token), 'sessions revoked on anonymize');
		self::assertNotNull($this->reports->findById($created['id']), 'submission survives anonymization (audit integrity)');
	}
}
