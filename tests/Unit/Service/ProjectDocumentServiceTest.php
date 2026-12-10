<?php

declare(strict_types=1);

namespace OCA\NachweisCheck\Tests\Unit\Service;

use OCA\NachweisCheck\Exception\NwException;
use OCA\NachweisCheck\Exception\ValidationException;
use OCA\NachweisCheck\Service\ProjectDocumentService;
use Test\TestCase;

final class ProjectDocumentServiceTest extends TestCase
{
	public function testKindEnumAndSources(): void
	{
		$this->assertSame(
			['richtlinie', 'antrag', 'bescheid', 'nebenbestimmungen', 'partner_in', 'sonstiges'],
			ProjectDocumentService::KINDS
		);
		$this->assertSame('internal', ProjectDocumentService::SOURCE_INTERNAL);
		$this->assertSame('partner', ProjectDocumentService::SOURCE_PARTNER);
	}

	public function testUnknownKindRefused(): void
	{
		$svc = new ProjectDocumentService();
		try {
			$svc->createInternal(1, 'vertrag', 42, null, 'admin');
			$this->fail('unknown kind must be refused');
		} catch (ValidationException $e) {
			$this->assertArrayHasKey('kind', $e->getFields());
		}
	}

	public function testMissingFileRefused(): void
	{
		$svc = new ProjectDocumentService();
		try {
			$svc->createInternal(1, 'antrag', 0, null, 'admin');
			$this->fail('missing file must be refused');
		} catch (NwException $e) {
			$this->assertSame('file_required', $e->getErrorCode());
			$this->assertSame(422, $e->getHttpStatus());
			$this->assertArrayHasKey('file_id', $e->getFields());
		}
	}

	public function testLabelTooLongRefused(): void
	{
		$svc = new ProjectDocumentService();
		try {
			$svc->createInternal(1, 'antrag', 42, str_repeat('x', 201), 'admin');
			$this->fail('over-long label must be refused');
		} catch (ValidationException $e) {
			$this->assertArrayHasKey('label', $e->getFields());
		}
	}
}
