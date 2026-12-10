<?php

declare(strict_types=1);

namespace OCA\NachweisCheck\Tests\Unit\Service;

use OCA\NachweisCheck\Service\MailRenderer;
use PHPUnit\Framework\TestCase;

/**
 * TH-04 (spec §13): every interpolated value is CRLF-stripped before it
 * reaches a subject/body line, so free text (project names) can never
 * inject headers or fake body lines. Added by independent review
 * 2026-12-10 — the FM-08 aggregate was VERIFIED without a dedicated test.
 */
class MailRendererTest extends TestCase
{
	public function testCrlfInProjectNameCannotInjectHeaderOrBodyLines(): void
	{
		$out = MailRenderer::render('portal_otp', [
			'project' => "Proj\r\nBcc: evil@example.org\nX-Injected: yes",
			'code' => "123\r\n456",
			'magic_url' => "https://example.org/portal\r\nBcc: evil@example.org",
		], 'en');

		$this->assertStringNotContainsString("\r", $out['subject']);
		$this->assertStringNotContainsString("\nBcc:", $out['subject'] . "\n" . $out['text']);
		// Collapsed to single-line harmless text (whitespace collapsed too).
		$this->assertStringContainsString('Proj Bcc: evil@example.org X-Injected: yes', $out['subject']);
		$this->assertStringContainsString('Code: 123 456', $out['text']);
	}

	public function testCrlfInDeadlineReminderProjectIsStripped(): void
	{
		$out = MailRenderer::render('deadline_reminder', [
			'project' => "A\r\n\r\nForged line",
			'due' => "2027-01-01\r\nBcc: evil@example.org",
			'deadline_kind' => 'report',
		], 'de');

		$this->assertStringNotContainsString("\r", $out['subject']);
		$this->assertStringNotContainsString("\nForged line", $out['text']);
		$this->assertStringContainsString('A Forged line', $out['subject']);
	}

	public function testNonScalarParamRendersEmptyNotCrash(): void
	{
		$out = MailRenderer::render('portal_otp', [
			'project' => ['nested' => 'array'],
			'code' => '123456',
		], 'en');

		$this->assertStringContainsString('your project', $out['text']);
		$this->assertStringContainsString('Code: 123456', $out['text']);
	}
}
