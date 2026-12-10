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
}
