<?php

declare(strict_types=1);

/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * FM-09 Slice-3 proof (DB-backed): OtpService against the real `nw_otp`
 * table — issue/verify roundtrip, single-use, attempts≤5 with
 * increment-before-compare lockout, TTL expiry, invalidate-on-new, and
 * the per-mail / global / per-IP send caps (spec TH-01/03/09, AC-1/AC-2).
 * The endpoint-level no-oracle property (byte-identical 202) is proven
 * by the live HTTP exercise; this file proves the service/DB mechanics
 * the oracle relies on.
 */

namespace OCA\NachweisCheck\Tests\Integration;

use OCA\NachweisCheck\Service\OtpService;
use Test\TestCase;

class PortalOtpIntegrationTest extends TestCase
{
	use NwFixture;

	private OtpService $otp;

	/** @var list<string> fixture e-mails created by this test */
	private array $emails = [];

	protected function setUp(): void
	{
		parent::setUp();
		$this->nwInit();
		$this->otp = \OCP\Server::get(OtpService::class);
	}

	protected function tearDown(): void
	{
		foreach ($this->emails as $email) {
			$qb = $this->nwDb->getQueryBuilder();
			$qb->delete('nw_otp')
				->where($qb->expr()->eq('email', $qb->createNamedParameter($email)))
				->executeStatement();
		}
		$this->emails = [];
		$this->nwPurge();
		parent::tearDown();
	}

	private function email(): string
	{
		$email = 'nwt-portal-' . bin2hex(random_bytes(5)) . '@example.org';
		$this->emails[] = $email;
		return $email;
	}

	/** Move every OTP row for $email to $when (cap-window shaping). */
	private function backdate(string $email, string $when): void
	{
		$qb = $this->nwDb->getQueryBuilder();
		$qb->update('nw_otp')
			->set('created_at', $qb->createNamedParameter(new \DateTime($when), 'datetime'))
			->where($qb->expr()->eq('email', $qb->createNamedParameter($email)))
			->executeStatement();
	}

	public function testIssueVerifyRoundtripSingleUse(): void
	{
		$email = $this->email();
		[$code] = $this->otp->issue($email, OtpService::PURPOSE_LOGIN, '127.0.0.1');
		self::assertMatchesRegularExpression('/^\d{6}$/', $code);
		$id = $this->otp->verify($email, OtpService::PURPOSE_LOGIN, $code);
		self::assertNotNull($id, 'correct code must verify');
		self::assertNull($this->otp->verify($email, OtpService::PURPOSE_LOGIN, $code), 'consumed code must not verify twice');
	}

	public function testWrongAttemptsLockOutAtFiveEvenForCorrectCode(): void
	{
		$email = $this->email();
		[$code] = $this->otp->issue($email, OtpService::PURPOSE_LOGIN, '127.0.0.1');
		$wrong = $code === '000000' ? '111111' : '000000';
		for ($i = 1; $i <= OtpService::MAX_ATTEMPTS; $i++) {
			self::assertNull($this->otp->verify($email, OtpService::PURPOSE_LOGIN, $wrong), "wrong attempt {$i} refused");
		}
		// attempts counter reached the cap in the DB (increment-before-compare)
		$qb = $this->nwDb->getQueryBuilder();
		$qb->select('attempts')->from('nw_otp')
			->where($qb->expr()->eq('email', $qb->createNamedParameter($email)));
		self::assertSame(OtpService::MAX_ATTEMPTS, (int)$qb->executeQuery()->fetchOne());
		self::assertNull(
			$this->otp->verify($email, OtpService::PURPOSE_LOGIN, $code),
			'correct code must stay refused after lockout (TH-09)',
		);
	}

	public function testNewIssueInvalidatesPriorCodeAndExpiredCodeFails(): void
	{
		$email = $this->email();
		[$code1] = $this->otp->issue($email, OtpService::PURPOSE_LOGIN, '127.0.0.1');
		[$code2] = $this->otp->issue($email, OtpService::PURPOSE_LOGIN, '127.0.0.1');
		self::assertNull($this->otp->verify($email, OtpService::PURPOSE_LOGIN, $code1), 'superseded code invalid');
		self::assertNotNull($this->otp->verify($email, OtpService::PURPOSE_LOGIN, $code2));

		$email2 = $this->email();
		[$code3] = $this->otp->issue($email2, OtpService::PURPOSE_LOGIN, '127.0.0.1');
		$qb = $this->nwDb->getQueryBuilder();
		$qb->update('nw_otp')
			->set('expires_at', $qb->createNamedParameter((new \DateTime())->modify('-1 minute'), 'datetime'))
			->where($qb->expr()->eq('email', $qb->createNamedParameter($email2)))
			->executeStatement();
		self::assertNull($this->otp->verify($email2, OtpService::PURPOSE_LOGIN, $code3), 'expired code refused (TTL 10min)');
	}

	public function testMagicConsumeSingleUse(): void
	{
		$email = $this->email();
		[, $magic] = $this->otp->issue($email, OtpService::PURPOSE_LOGIN, '127.0.0.1');
		self::assertNotSame('', $magic);
		$row = $this->otp->consumeMagic($magic);
		self::assertNotNull($row);
		self::assertSame($email, $row->getEmail());
		self::assertNull($this->otp->consumeMagic($magic), 'magic token single-use');
		self::assertNull($this->otp->consumeMagic('no-such-token'));
	}

	public function testPerMailCapsTenMinuteAndDayWindows(): void
	{
		$email = $this->email();
		self::assertTrue($this->otp->canSendToEmail($email), 'fresh mailbox may receive');

		$this->otp->issue($email, OtpService::PURPOSE_LOGIN, '127.0.0.1');
		self::assertFalse($this->otp->canSendToEmail($email), '1/10min window reached (AC-2)');

		// Each subsequent issue is backdated out of the 10-minute window so
		// only the day window can refuse: rows today 1..4 allowed, 5 refused.
		for ($today = 1; $today < OtpService::MAIL_DAY_CAP; $today++) {
			$this->backdate($email, '-11 minutes');
			self::assertTrue($this->otp->canSendToEmail($email), "{$today} row(s) today, outside 10min window → allowed");
			$this->otp->issue($email, OtpService::PURPOSE_LOGIN, '127.0.0.1');
		}
		$this->backdate($email, '-11 minutes');
		self::assertFalse($this->otp->canSendToEmail($email), '5/day cap reached, isolated from the 10min window (AC-2)');
	}

	public function testGlobalDayCapRefusesFreshMailboxAtCap(): void
	{
		// Fill today's global creation window to the cap with fixture
		// rows (baseline may include rows from other runs — count-based,
		// so the test is robust either way).
		$qb = $this->nwDb->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'cnt'))->from('nw_otp')
			->where($qb->expr()->gte('created_at', $qb->createNamedParameter(new \DateTime('-1 day'), 'datetime')));
		$existing = (int)$qb->executeQuery()->fetchOne();
		$probe = $this->email();
		for ($i = $existing; $i < OtpService::GLOBAL_DAY_CAP; $i++) {
			$this->otp->issue($this->email(), OtpService::PURPOSE_LOGIN, '127.0.0.1');
		}
		self::assertFalse(
			$this->otp->canSendToEmail($probe),
			'global 100/day cap refuses even a fresh mailbox (AC-2)',
		);
	}

	public function testIpCapIsSecondaryPerIp(): void
	{
		$ip = '10.' . random_int(1, 250) . '.' . random_int(1, 250) . '.' . random_int(1, 250);
		self::assertTrue($this->otp->canSendFromIp($ip));
		for ($i = 0; $i < OtpService::IP_WINDOW_CAP; $i++) {
			$this->otp->issue($this->email(), OtpService::PURPOSE_LOGIN, $ip);
		}
		self::assertFalse($this->otp->canSendFromIp($ip), '3 codes / 15min from one IP refused');
		self::assertTrue($this->otp->canSendFromIp('192.168.0.1'), 'other IP unaffected');
	}
}
