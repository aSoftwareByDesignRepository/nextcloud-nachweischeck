<?php

declare(strict_types=1);

namespace OCA\NachweisCheck\Tests\Unit\Service;

use OCA\NachweisCheck\Exception\NwException;
use OCA\NachweisCheck\Exception\ValidationException;
use OCA\NachweisCheck\Service\ProjectDescriptionService;
use Test\TestCase;

final class ProjectDescriptionServiceTest extends TestCase
{
	public function testConstants(): void
	{
		$this->assertSame(['ausgangslage', 'ziele', 'inhalt', 'mehrwert'], ProjectDescriptionService::FIELDS);
		$this->assertSame(20000, ProjectDescriptionService::MAX_CHARS);
		$this->assertSame('desc_too_long', ProjectDescriptionService::ERR_TOO_LONG);
	}

	public function testTooLongFieldThrows422DescTooLong(): void
	{
		$svc = new ProjectDescriptionService();
		try {
			$svc->update(1, ['ziele' => str_repeat('a', 20001)], 'admin');
			$this->fail('over-length field must be refused');
		} catch (NwException $e) {
			$this->assertSame('desc_too_long', $e->getErrorCode());
			$this->assertSame(422, $e->getHttpStatus());
			$this->assertArrayHasKey('ziele', $e->getFields());
		}
	}

	public function testExactLimitIsAcceptedByValidation(): void
	{
		// Validation runs before any DB access: an exactly-20000 field must
		// NOT trip desc_too_long (it then fails later on container access in
		// host unit runs, which is fine — the point is the length gate).
		$svc = new ProjectDescriptionService();
		try {
			$svc->update(1, ['ziele' => str_repeat('a', 20000)], 'admin');
		} catch (NwException $e) {
			$this->fail('exactly 20000 chars must pass the length gate: ' . $e->getErrorCode());
		} catch (\Throwable) {
			// container/DB unavailable host-side — validation already passed
		}
		$this->addToAssertionCount(1);
	}

	public function testNonTextFieldIsValidationError(): void
	{
		$svc = new ProjectDescriptionService();
		try {
			$svc->update(1, ['inhalt' => ['x']], 'admin');
			$this->fail('non-text field must be refused');
		} catch (ValidationException $e) {
			$this->assertArrayHasKey('inhalt', $e->getFields());
		}
	}
}
