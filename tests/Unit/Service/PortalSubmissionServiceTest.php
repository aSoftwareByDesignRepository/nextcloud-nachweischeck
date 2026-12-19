<?php

declare(strict_types=1);

namespace OCA\NachweisCheck\Tests\Unit\Service;

use OCA\NachweisCheck\Db\ApStepMapper;
use OCA\NachweisCheck\Db\DeadlineMapper;
use OCA\NachweisCheck\Db\ProjectDocumentMapper;
use OCA\NachweisCheck\Db\ProjectMapper;
use OCA\NachweisCheck\Db\WorkPackageMapper;
use OCA\NachweisCheck\Db\WorkReportMapper;
use OCA\NachweisCheck\Exception\NwException;
use OCA\NachweisCheck\Service\AuditService;
use OCA\NachweisCheck\Service\PortalSubmissionService;
use OCP\Files\IRootFolder;
use PHPUnit\Framework\TestCase;

class PortalSubmissionServiceTest extends TestCase
{
	private function svc(): PortalSubmissionService
	{
		return new PortalSubmissionService(
			$this->createMock(ProjectMapper::class),
			$this->createMock(WorkPackageMapper::class),
			$this->createMock(ApStepMapper::class),
			$this->createMock(DeadlineMapper::class),
			$this->createMock(WorkReportMapper::class),
			$this->createMock(ProjectDocumentMapper::class),
			$this->createMock(AuditService::class),
			$this->createMock(IRootFolder::class),
		);
	}

	public function testValidateUploadAcceptsPdf(): void
	{
		$tmp = tempnam(sys_get_temp_dir(), 'nw');
		file_put_contents($tmp, "%PDF-1.4\n% test\n");
		try {
			$r = $this->svc()->validateUpload($tmp);
			$this->assertSame('pdf', $r['ext']);
			$this->assertGreaterThan(0, $r['size']);
		} finally {
			@unlink($tmp);
		}
	}

	public function testValidateUploadRejectsExecutableContent(): void
	{
		$tmp = tempnam(sys_get_temp_dir(), 'nw');
		file_put_contents($tmp, "#!/bin/sh\necho pwned\n");
		try {
			$this->svc()->validateUpload($tmp);
			$this->fail('expected rejection');
		} catch (NwException $e) {
			$this->assertSame('FILE_TYPE_BLOCKED', $e->getErrorCode());
			$this->assertSame(415, $e->getHttpStatus());
		} finally {
			@unlink($tmp);
		}
	}

	public function testValidateUploadRejectsOversize(): void
	{
		$tmp = tempnam(sys_get_temp_dir(), 'nw');
		$fh = fopen($tmp, 'wb');
		// write just over 20MB
		fwrite($fh, "%PDF-1.4\n");
		fseek($fh, PortalSubmissionService::MAX_BYTES);
		fwrite($fh, 'x');
		fclose($fh);
		try {
			$this->svc()->validateUpload($tmp);
			$this->fail('expected rejection');
		} catch (NwException $e) {
			$this->assertSame('FILE_TOO_LARGE', $e->getErrorCode());
			$this->assertSame(413, $e->getHttpStatus());
		} finally {
			@unlink($tmp);
		}
	}
	public function testDeleteDocFailsClosedWhenFileDeleteFails(): void
	{
		$partner = new \OCA\NachweisCheck\Db\Partner();
		$partner->setId(7);
		$partner->setProjectId(42);
		$doc = new \OCA\NachweisCheck\Db\ProjectDocument();
		$doc->setId(8);
		$doc->setProjectId(42);
		$doc->setFileId(99);
		$doc->setUploadedBy('partner:7');
		$doc->setSource(\OCA\NachweisCheck\Service\ProjectDocumentService::SOURCE_PARTNER);
		$doc->setNeedsReview(true);

		$documents = $this->createMock(ProjectDocumentMapper::class);
		$documents->method('findById')->with(8)->willReturn($doc);
		$documents->expects($this->never())->method('delete');
		$root = $this->createMock(IRootFolder::class);
		$root->method('getById')->with(99)->willThrowException(new \RuntimeException('storage offline'));
		$svc = new PortalSubmissionService(
			$this->createMock(ProjectMapper::class),
			$this->createMock(WorkPackageMapper::class),
			$this->createMock(ApStepMapper::class),
			$this->createMock(DeadlineMapper::class),
			$this->createMock(WorkReportMapper::class),
			$documents,
			$this->createMock(AuditService::class),
			$root,
		);

		try {
			$svc->deleteDoc($partner, 8);
			$this->fail('expected delete failure');
		} catch (NwException $e) {
			$this->assertSame('UPLOAD_DELETE_FAILED', $e->getErrorCode());
			$this->assertSame(500, $e->getHttpStatus());
		}
	}

}
