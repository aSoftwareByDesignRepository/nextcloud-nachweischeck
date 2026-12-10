<?php

declare(strict_types=1);

/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Typed project documents (FM-04, Slice 1 — internal surface): a row LINKS
 * a Files node by id, never copies it (NN-04). The file must be visible to
 * the acting user — an invisible or foreign id collapses into the uniform
 * 404. This service only ever writes source=internal; kind=partner_in rows
 * created here are forced needs_review=1 (NN-01), and source=partner stays
 * exclusive to the Slice-3 portal. No constructor by design (Server::get).
 */

namespace OCA\NachweisCheck\Service;

use OCA\NachweisCheck\Db\ProjectDocument;
use OCA\NachweisCheck\Db\ProjectDocumentMapper;
use OCA\NachweisCheck\Exception\NotFoundException;
use OCA\NachweisCheck\Exception\NwException;
use OCA\NachweisCheck\Exception\ValidationException;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Server;

class ProjectDocumentService
{
	/** @var list<string> */
	public const KINDS = ['richtlinie', 'antrag', 'bescheid', 'nebenbestimmungen', 'partner_in', 'sonstiges'];

	public const SOURCE_INTERNAL = 'internal';
	public const SOURCE_PARTNER = 'partner';

	public const LABEL_MAX = 200;

	/** @return list<array{id:int,project_id:int,kind:string,file_id:?int,label:?string,source:string,needs_review:bool,uploaded_by:string,created_at:?string,missing:bool,file_name:?string}> */
	public function list(int $projectId, string $uid): array
	{
		$out = [];
		foreach ($this->mapper()->findByProject($projectId) as $doc) {
			$out[] = $this->serializeDoc($doc, $uid);
		}
		return $out;
	}

	/** @return array{id:int,project_id:int,kind:string,file_id:?int,label:?string,source:string,needs_review:bool,uploaded_by:string,created_at:?string,missing:bool,file_name:?string} */
	public function createInternal(int $projectId, string $kind, int $fileId, ?string $label, string $actor): array
	{
		if (!in_array($kind, self::KINDS, true)) {
			throw new ValidationException(['kind' => 'Unknown document kind.']);
		}
		if ($fileId <= 0) {
			throw new NwException('file_required', 'A file is required.', 422, ['file_id' => 'A file is required.']);
		}
		$label = $label !== null && trim($label) !== '' ? trim($label) : null;
		if ($label !== null && mb_strlen($label) > self::LABEL_MAX) {
			throw new ValidationException(['label' => 'Label is too long (max 200 characters).']);
		}
		if ($this->visibleFile($actor, $fileId) === null) {
			throw new NotFoundException();
		}

		$doc = new ProjectDocument();
		$doc->setProjectId($projectId);
		$doc->setKind($kind);
		$doc->setFileId($fileId);
		$doc->setLabel($label);
		$doc->setSource(self::SOURCE_INTERNAL);
		$doc->setNeedsReview($kind === 'partner_in');
		$doc->setUploadedBy($actor);
		$doc->setCreatedAt(new \DateTime());
		$doc = $this->mapper()->insert($doc);
		$this->audit()->record($projectId, 'project_document', (int)$doc->getId(), 'create', $actor, null, [
			'kind' => $kind, 'file_id' => $fileId, 'source' => self::SOURCE_INTERNAL,
			'needs_review' => $doc->getNeedsReview(),
		]);
		return $this->serializeDoc($doc, $actor);
	}

	public function delete(int $projectId, int $id, string $actor): void
	{
		$doc = $this->getOrFail($projectId, $id);
		$this->mapper()->delete($doc);
		$this->audit()->record($projectId, 'project_document', $id, 'delete', $actor, [
			'kind' => $doc->getKind(), 'file_id' => $doc->getFileId(),
		], null);
	}

	/**
	 * Lead-side review gate release (FM-09 AC-5): clears needs_review on a
	 * partner-submitted document so it no longer blocks partner deletion
	 * and counts as reviewed input. Project-scoped (uniform 404); audited.
	 * @return array{id:int,project_id:int,kind:string,file_id:?int,label:?string,source:string,needs_review:bool,uploaded_by:string,created_at:?string,missing:bool,file_name:?string}
	 */
	public function markReviewed(int $projectId, int $id, string $actor): array
	{
		$doc = $this->getOrFail($projectId, $id);
		$before = ['needs_review' => (bool)$doc->getNeedsReview()];
		$doc->setNeedsReview(false);
		$doc = $this->mapper()->update($doc);
		$this->audit()->record($projectId, 'project_document', (int)$doc->getId(), 'review', $actor, $before, [
			'needs_review' => false,
			'kind' => $doc->getKind(),
			'source' => $doc->getSource(),
			'uploaded_by' => $doc->getUploadedBy(),
		]);
		return $this->serializeDoc($doc, $actor);
	}

	public function getOrFail(int $projectId, int $id): ProjectDocument
	{
		$doc = $this->mapper()->findById($id);
		if ($doc === null || $doc->getProjectId() !== $projectId) {
			throw new NotFoundException();
		}
		return $doc;
	}

	private function mapper(): ProjectDocumentMapper
	{
		return Server::get(ProjectDocumentMapper::class);
	}

	private function audit(): AuditService
	{
		return Server::get(AuditService::class);
	}

	private function rootFolder(): IRootFolder
	{
		return Server::get(IRootFolder::class);
	}

	/** @return array{id:int,project_id:int,kind:string,file_id:?int,label:?string,source:string,needs_review:bool,uploaded_by:string,created_at:?string,missing:bool,file_name:?string} */
	private function serializeDoc(ProjectDocument $doc, string $uid): array
	{
		$fileId = $doc->getFileId();
		$file = $fileId !== null && $fileId > 0 ? $this->visibleFile($uid, $fileId) : null;
		return [
			'id' => (int)$doc->getId(),
			'project_id' => $doc->getProjectId(),
			'kind' => $doc->getKind(),
			'file_id' => $fileId,
			'label' => $doc->getLabel(),
			'source' => $doc->getSource(),
			'needs_review' => (bool)$doc->getNeedsReview(),
			'uploaded_by' => $doc->getUploadedBy(),
			'created_at' => $doc->getCreatedAt()?->format(\DateTime::ATOM),
			'missing' => $file === null,
			'file_name' => $file?->getName(),
		];
	}

	/** The file node iff the user can see it in their Files; else null. */
	private function visibleFile(string $uid, int $fileId): ?File
	{
		try {
			$node = $this->rootFolder()->getUserFolder($uid)->getById($fileId)[0] ?? null;
		} catch (\Throwable) {
			return null;
		}
		return $node instanceof File ? $node : null;
	}
}
