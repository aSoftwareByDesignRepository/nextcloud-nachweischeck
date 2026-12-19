<?php

declare(strict_types=1);

/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Partner-portal submissions (FM-09): the scoped overview (whitelist
 * serializer — never positions, rates or finances, NN-08), report
 * submissions landing as WorkReport{author=partner:<id>, state=
 * submitted} for the existing lead accept-flow, and document uploads
 * stored as real Files nodes in the project creator's
 * NachweisCheck/Eingang/<project> folder, linked as
 * pdoc{kind=partner_in, source=partner, needs_review=1} (NN-01). A
 * partner may delete an own submission only before review.
 */

namespace OCA\NachweisCheck\Service;

use OCA\NachweisCheck\Db\ApStepMapper;
use OCA\NachweisCheck\Db\DeadlineMapper;
use OCA\NachweisCheck\Db\Partner;
use OCA\NachweisCheck\Db\ProjectDocument;
use OCA\NachweisCheck\Db\ProjectDocumentMapper;
use OCA\NachweisCheck\Db\ProjectMapper;
use OCA\NachweisCheck\Db\WorkPackageMapper;
use OCA\NachweisCheck\Db\WorkReport;
use OCA\NachweisCheck\Db\WorkReportMapper;
use OCA\NachweisCheck\Exception\ConflictException;
use OCA\NachweisCheck\Exception\NotFoundException;
use OCA\NachweisCheck\Exception\NwException;
use OCA\NachweisCheck\Exception\ValidationException;
use OCA\NachweisCheck\Support\DbErrors;
use OCA\NachweisCheck\Support\PeriodUtil;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException as FileNotFound;

class PortalSubmissionService
{
	public const MAX_BYTES = 20 * 1024 * 1024;
	public const DAILY_UPLOAD_CAP = 10;
	/** finfo-sniffed MIME → stored extension. Content decides, never the name. */
	private const MIME_EXT = [
		'application/pdf' => 'pdf',
		'image/jpeg' => 'jpg',
		'image/png' => 'png',
		'application/zip' => 'zip',
		'application/x-zip-compressed' => 'zip',
	];

	public function __construct(
		private readonly ProjectMapper $projects,
		private readonly WorkPackageMapper $aps,
		private readonly ApStepMapper $steps,
		private readonly DeadlineMapper $deadlines,
		private readonly WorkReportMapper $reports,
		private readonly ProjectDocumentMapper $documents,
		private readonly AuditService $audit,
		private readonly IRootFolder $rootFolder,
	) {
	}

	public static function authorUid(Partner $partner): string
	{
		return 'partner:' . (int)$partner->getId();
	}

	/**
	 * Whitelist overview (NN-08): project identity, own APs + steps,
	 * upcoming deadlines, own reports and own documents — nothing else.
	 * @return array<string,mixed>
	 */
	public function overview(Partner $partner): array
	{
		$projectId = $partner->getProjectId();
		$project = $this->projects->findById($projectId);
		$aps = [];
		$apCodes = [];
		foreach ($this->aps->findByProject($projectId) as $ap) {
			$apCodes[(int)$ap->getId()] = $ap->getCode();
			$steps = [];
			foreach ($this->steps->findByAp((int)$ap->getId()) as $s) {
				$steps[] = [
					'id' => (int)$s->getId(),
					'title' => $s->getTitle(),
					'done' => (bool)$s->getDone(),
				];
			}
			$aps[] = [
				'id' => (int)$ap->getId(),
				'code' => $ap->getCode(),
				'title' => $ap->getTitle(),
				'steps' => $steps,
			];
		}
		$today = new \DateTime('today');
		$due = array_values(array_filter(
			$this->deadlines->findByProject($projectId),
			static fn($d): bool => $d->getDueDate() !== null && $d->getDueDate() >= $today,
		));
		usort($due, static fn($a, $b): int => $a->getDueDate() <=> $b->getDueDate());
		$deadlines = [];
		foreach (array_slice($due, 0, 10) as $d) {
			$deadlines[] = [
				'id' => (int)$d->getId(),
				'kind' => $d->getKind(),
				'due_date' => $d->getDueDate()?->format('Y-m-d'),
			];
		}
		$reports = [];
		foreach ($this->reports->findByAuthor(self::authorUid($partner)) as $r) {
			$reports[] = [
				'id' => (int)$r->getId(),
				'ap_id' => $r->getApId(),
				'ap_code' => $apCodes[$r->getApId()] ?? null,
				'period' => $r->getPeriod(),
				'state' => $r->getState(),
				'summary' => $r->getSummary(),
				'outcome' => $r->getOutcome(),
				'created_at' => $r->getCreatedAt()?->format(\DateTime::ATOM),
			];
		}
		$docs = [];
		foreach ($this->documents->findByUploader($projectId, self::authorUid($partner)) as $doc) {
			$docs[] = $this->serializeOwnDoc($doc);
		}
		return [
			'project' => [
				'id' => $projectId,
				'name' => $project?->getName(),
				'state' => $project?->getState(),
			],
			'partner' => [
				'id' => (int)$partner->getId(),
				'display_name' => $partner->getDisplayName(),
				'org_name' => $partner->getOrgName(),
				'state' => $partner->getState(),
			],
			'workpackages' => $aps,
			'deadlines' => $deadlines,
			'reports' => $reports,
			'documents' => $docs,
		];
	}

	/** @return array{id:int,ap_id:int,period:string,state:string} */
	public function createReport(Partner $partner, int $apId, string $period, string $summary, string $outcome): array
	{
		$ap = $this->aps->findById($apId);
		if ($ap === null || $ap->getProjectId() !== $partner->getProjectId()) {
			throw new NotFoundException();
		}
		if (!PeriodUtil::validPeriod($period)) {
			throw new ValidationException(['period' => 'Invalid period (YYYY-MM).']);
		}
		if (trim($summary) === '') {
			throw new ValidationException(['summary' => 'A short report text is required.']);
		}
		$wr = new WorkReport();
		$wr->setApId($ap->getId());
		$wr->setPeriod($period);
		$wr->setSummary(trim($summary));
		$wr->setOutcome(trim($outcome));
		$wr->setState('submitted'); // portal submissions skip draft (FM-09)
		$wr->setAuthorUid(self::authorUid($partner));
		$now = new \DateTime();
		$wr->setCreatedAt($now);
		$wr->setUpdatedAt($now);
		try {
			$wr = $this->reports->insert($wr);
		} catch (\Throwable $e) {
			if (DbErrors::isUniqueViolation($e)) {
				throw new ConflictException('DUPLICATE_PERIOD', 'A report for this work package and period already exists.');
			}
			throw $e;
		}
		$this->audit->record($partner->getProjectId(), 'workreport', (int)$wr->getId(), 'create', self::authorUid($partner), null, [
			'ap_id' => $apId,
			'period' => $period,
			'source' => 'partner_portal',
		]);
		return [
			'id' => (int)$wr->getId(),
			'ap_id' => $wr->getApId(),
			'period' => $wr->getPeriod(),
			'state' => $wr->getState(),
		];
	}

	/** Own report, pre-review only (submitted); accepted → 409. */
	public function deleteReport(Partner $partner, int $id): void
	{
		$wr = $this->ownReportOrFail($partner, $id);
		if ($wr->getState() !== 'submitted') {
			throw new ConflictException('INVALID_STATE', 'Only a submitted, not yet reviewed report can be deleted.');
		}
		$this->reports->delete($wr);
		$this->audit->record($partner->getProjectId(), 'workreport', $id, 'delete', self::authorUid($partner), [
			'ap_id' => $wr->getApId(),
			'period' => $wr->getPeriod(),
			'state' => $wr->getState(),
		], null);
	}

	/**
	 * Validate an uploaded temp file by CONTENT: size cap first, then
	 * finfo MIME against the allowlist (the client name is never trusted
	 * for the type decision). @return array{ext:string,size:int}
	 */
	public function validateUpload(string $tmpPath): array
	{
		$size = @filesize($tmpPath);
		if ($size === false || $size === 0) {
			throw new NwException('VALIDATION_FAILED', 'The file is empty.', 400, ['file' => 'The file is empty.']);
		}
		if ($size > self::MAX_BYTES) {
			throw new NwException('FILE_TOO_LARGE', 'File exceeds the 20 MB limit.', 413);
		}
		$mime = (new \finfo(FILEINFO_MIME_TYPE))->file($tmpPath) ?: '';
		$ext = self::MIME_EXT[$mime] ?? null;
		if ($ext === null) {
			throw new NwException('FILE_TYPE_BLOCKED', 'Only PDF, JPG, PNG and ZIP files are accepted.', 415);
		}
		return ['ext' => $ext, 'size' => $size];
	}

	/**
	 * Store a validated upload in the Eingang folder and link it as
	 * pdoc{kind=partner_in, source=partner, needs_review=1} (NN-01).
	 * @return array{id:int,kind:string,label:?string,needs_review:bool,created_at:?string}
	 */
	public function uploadDoc(Partner $partner, string $tmpPath, string $clientName, ?string $label): array
	{
		$check = $this->validateUpload($tmpPath);
		$label = $label !== null && trim($label) !== '' ? trim($label) : null;
		if ($label !== null && mb_strlen($label) > 200) {
			throw new ValidationException(['label' => 'Label is too long (max 200 characters).']);
		}
		$projectId = $partner->getProjectId();
		$uid = self::authorUid($partner);
		$since = new \DateTime('today');
		if ($this->documents->countByUploaderSince($projectId, $uid, $since) >= self::DAILY_UPLOAD_CAP) {
			throw new NwException('upload_daily_cap', 'Daily upload limit reached.', 429);
		}
		$project = $this->projects->findById($projectId);
		if ($project === null || $project->getUid() === '') {
			throw new NwException('INTERNAL', 'Upload storage is not configured for this project.', 500);
		}
		$folder = $this->eingangFolder($project->getUid(), $projectId);
		$name = $this->uniqueName($folder, $this->safeBaseName($clientName, $check['ext']), $check['ext']);
		$node = $folder->newFile($name);
		$in = @fopen($tmpPath, 'r');
		$out = $node->fopen('w');
		if (!is_resource($in) || !is_resource($out)) {
			throw new NwException('UPLOAD_FAILED', 'The upload could not be stored.', 500);
		}
		stream_copy_to_stream($in, $out);
		fclose($in);
		fclose($out);

		$doc = new ProjectDocument();
		$doc->setProjectId($projectId);
		$doc->setKind('partner_in');
		$doc->setFileId((int)$node->getId());
		$doc->setLabel($label ?? $name);
		$doc->setSource(ProjectDocumentService::SOURCE_PARTNER);
		$doc->setNeedsReview(true); // NN-01: the review gate is unconditional
		$doc->setUploadedBy($uid);
		$doc->setCreatedAt(new \DateTime());
		try {
			$doc = $this->documents->insert($doc);
		} catch (\Throwable $e) {
			// never leave an untracked upload behind (kanzleicheck pattern)
			try {
				$node->delete();
			} catch (\Throwable) {
				throw new NwException('UPLOAD_CLEANUP_FAILED', 'The upload could not be recorded and the orphaned file could not be removed.', 500);
			}
			throw $e;
		}
		$this->audit->record($projectId, 'project_document', (int)$doc->getId(), 'create', $uid, null, [
			'kind' => 'partner_in',
			'file_id' => (int)$node->getId(),
			'source' => ProjectDocumentService::SOURCE_PARTNER,
			'needs_review' => true,
		]);
		return $this->serializeOwnDoc($doc);
	}

	/** Own document, pre-review only (needs_review still set); else 409. */
	public function deleteDoc(Partner $partner, int $id): void
	{
		$doc = $this->ownDocOrFail($partner, $id);
		if (!(bool)$doc->getNeedsReview()) {
			throw new ConflictException('INVALID_STATE', 'Only a not yet reviewed document can be deleted.');
		}
		$fileId = $doc->getFileId();
		if ($fileId !== null && $fileId > 0) {
			try {
				$node = $this->rootFolder->getById($fileId)[0] ?? null;
				$node?->delete();
			} catch (FileNotFound) {
				$node = null;
				// The backing node is already gone; unlinking the stale row is
				// still the correct compensating action.
			} catch (\Throwable $e) {
				// Keep the document row linked when the file write failed so the
				// user can retry and no untracked/orphaned state is created.
				throw new NwException('UPLOAD_DELETE_FAILED', 'The file could not be deleted. Please try again.', 500);
			}
		}
		$this->documents->delete($doc);
		$this->audit->record($partner->getProjectId(), 'project_document', $id, 'delete', self::authorUid($partner), [
			'kind' => $doc->getKind(),
			'file_id' => $fileId,
		], null);
	}

	private function ownReportOrFail(Partner $partner, int $id): WorkReport
	{
		$wr = $this->reports->findById($id);
		if ($wr === null || $wr->getAuthorUid() !== self::authorUid($partner)) {
			throw new NotFoundException();
		}
		$ap = $this->aps->findById($wr->getApId());
		if ($ap === null || $ap->getProjectId() !== $partner->getProjectId()) {
			throw new NotFoundException();
		}
		return $wr;
	}

	private function ownDocOrFail(Partner $partner, int $id): ProjectDocument
	{
		$doc = $this->documents->findById($id);
		if ($doc === null
			|| $doc->getProjectId() !== $partner->getProjectId()
			|| $doc->getUploadedBy() !== self::authorUid($partner)
			|| $doc->getSource() !== ProjectDocumentService::SOURCE_PARTNER) {
			throw new NotFoundException();
		}
		return $doc;
	}

	/** @return array{id:int,kind:string,label:?string,needs_review:bool,created_at:?string} */
	private function serializeOwnDoc(ProjectDocument $doc): array
	{
		return [
			'id' => (int)$doc->getId(),
			'kind' => $doc->getKind(),
			'label' => $doc->getLabel(),
			'needs_review' => (bool)$doc->getNeedsReview(),
			'created_at' => $doc->getCreatedAt()?->format(\DateTime::ATOM),
		];
	}

	/** NachweisCheck/Eingang/<projectId> below the project creator. */
	private function eingangFolder(string $ownerUid, int $projectId): Folder
	{
		$node = $this->rootFolder->getUserFolder($ownerUid);
		foreach (['NachweisCheck', 'Eingang', (string)$projectId] as $segment) {
			try {
				$next = $node->get($segment);
			} catch (FileNotFound) {
				$next = $node->newFolder($segment);
			}
			if (!$next instanceof Folder) {
				throw new NwException('UPLOAD_FAILED', 'Upload folder is not available.', 500);
			}
			$node = $next;
		}
		return $node;
	}

	private function safeBaseName(string $clientName, string $ext): string
	{
		$base = pathinfo($clientName, PATHINFO_FILENAME);
		$base = preg_replace('/[^\pL\pN._-]/u', '_', $base) ?? '';
		$base = trim($base, '._');
		if ($base === '') {
			$base = 'upload';
		}
		return mb_substr($base, 0, 120);
	}

	private function uniqueName(Folder $folder, string $base, string $ext): string
	{
		$name = $base . '.' . $ext;
		for ($i = 2; $folder->nodeExists($name); $i++) {
			$name = $base . ' (' . $i . ').' . $ext;
		}
		return $name;
	}
}
