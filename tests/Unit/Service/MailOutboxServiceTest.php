<?php

declare(strict_types=1);

namespace OCA\NachweisCheck\Tests\Unit\Service;

use OCA\NachweisCheck\Db\MailOutbox;
use OCA\NachweisCheck\Db\MailOutboxMapper;
use OCA\NachweisCheck\Service\MailOutboxService;
use OCP\DB\Exception as DbException;
use OCP\IDBConnection;
use OCP\Mail\IMailer;
use OCP\Mail\IMessage;
use OCP\Security\ICrypto;
use Psr\Log\LoggerInterface;
use Test\TestCase;

/**
 * FM-08 outbox contract: idempotent enqueue, per-project daily cap,
 * pending cap, CAS-claimed drain, backoff → failed, discard rows.
 */
class MailOutboxServiceTest extends TestCase
{
	private function qb(): \OCP\DB\QueryBuilder\IQueryBuilder
	{
		$expr = $this->createMock(\OCP\DB\QueryBuilder\IExpressionBuilder::class);
		$expr->method('eq')->willReturn('eq');
		$qb = $this->createMock(\OCP\DB\QueryBuilder\IQueryBuilder::class);
		$qb->method('update')->willReturn($qb);
		$qb->method('set')->willReturn($qb);
		$qb->method('where')->willReturn($qb);
		$qb->method('andWhere')->willReturn($qb);
		$qb->method('expr')->willReturn($expr);
		$qb->method('createNamedParameter')->willReturn('p');
		$qb->method('executeStatement')->willReturn(1);
		return $qb;
	}

	private function svc(array $over = []): array
	{
		$m = [
			'outbox' => $this->createMock(MailOutboxMapper::class),
			'mailer' => $this->createMock(IMailer::class),
			'crypto' => $this->createMock(ICrypto::class),
			'db' => $this->createMock(IDBConnection::class),
			'logger' => $this->createMock(LoggerInterface::class),
		];
		foreach ($over as $k => $v) {
			$m[$k] = $v;
		}
		$m['crypto']->method('encrypt')->willReturnCallback(static fn(string $s): string => 'enc:' . $s);
		$m['crypto']->method('decrypt')->willReturnCallback(
			static fn(string $s): string => str_starts_with($s, 'enc:') ? substr($s, 4) : $s
		);
		$m['db']->method('getQueryBuilder')->willReturn($this->qb());
		$svc = new MailOutboxService($m['outbox'], $m['mailer'], $m['crypto'], $m['db'], $m['logger']);
		return ['svc' => $svc] + $m;
	}

	private function row(int $id, string $toEnc = '', int $tries = 0, bool $discard = false): MailOutbox
	{
		$o = new MailOutbox();
		$o->setId($id);
		$o->setToEnc($toEnc);
		$o->setKind('deadline_reminder');
		$o->setLocale('de');
		$o->setParamsJson('{"project":"P"}');
		$o->setTries($tries);
		$o->setDiscard($discard);
		return $o;
	}

	public function testEnqueueHappyPath(): void
	{
		$m = $this->svc();
		$m['outbox']->method('findByIdemKey')->willReturn(null);
		$m['outbox']->method('countProjectCreatedSince')->willReturn(0);
		$m['outbox']->method('pendingCount')->willReturn(0);
		$captured = null;
		$m['outbox']->expects($this->once())->method('insert')
			->willReturnCallback(function (MailOutbox $o) use (&$captured): MailOutbox {
				$captured = $o;
				$o->setId(9);
				return $o;
			});
		$id = $m['svc']->enqueue('  User@Example.ORG ', 'deadline_reminder', 'k1', ['project' => 'P'], 'de', 5);
		$this->assertSame(9, $id);
		$this->assertSame(hash('sha256', 'user@example.org'), $captured->getToHash());
		$this->assertSame('enc:user@example.org', $captured->getToEnc());
		$this->assertSame('pending', $captured->getState());
		$this->assertSame(5, $captured->getProjectId());
	}

	public function testEnqueueIdemReplayReturnsExisting(): void
	{
		$m = $this->svc();
		$existing = $this->row(44);
		$m['outbox']->expects($this->once())->method('findByIdemKey')->willReturn($existing);
		$m['outbox']->expects($this->never())->method('insert');
		$this->assertSame(44, $m['svc']->enqueue('a@b.org', 'deadline_reminder', 'dup', [], 'de', 5));
	}

	public function testEnqueueUniqueRaceReturnsWinner(): void
	{
		$m = $this->svc();
		$winner = $this->row(77);
		$m['outbox']->method('findByIdemKey')->willReturnOnConsecutiveCalls(null, $winner);
		$m['outbox']->method('countProjectCreatedSince')->willReturn(0);
		$m['outbox']->method('pendingCount')->willReturn(0);
		$ex = $this->createMock(DbException::class);
		$ex->method('getReason')->willReturn(DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION);
		$m['outbox']->method('insert')->willThrowException($ex);
		$this->assertSame(77, $m['svc']->enqueue('a@b.org', 'deadline_reminder', 'race', [], 'de', 5));
	}

	public function testProjectDailyCapDrops(): void
	{
		$m = $this->svc();
		$m['outbox']->method('findByIdemKey')->willReturn(null);
		$m['outbox']->method('countProjectCreatedSince')->willReturn(MailOutboxService::PROJECT_DAILY_CAP);
		$m['outbox']->expects($this->never())->method('insert');
		$this->assertNull($m['svc']->enqueue('a@b.org', 'deadline_reminder', 'cap', [], 'de', 5));
	}

	public function testPendingCapDrops(): void
	{
		$m = $this->svc();
		$m['outbox']->method('findByIdemKey')->willReturn(null);
		$m['outbox']->method('pendingCount')->willReturn(MailOutboxService::MAX_PENDING);
		$m['outbox']->expects($this->never())->method('insert');
		$this->assertNull($m['svc']->enqueue('a@b.org', 'deadline_reminder', 'pcap', [], 'de', null));
	}

	public function testEmptyRecipientDropped(): void
	{
		$m = $this->svc();
		$m['outbox']->method('findByIdemKey')->willReturn(null);
		$m['outbox']->expects($this->never())->method('insert');
		$this->assertNull($m['svc']->enqueue('  ', 'deadline_reminder', 'empty', [], 'de', 5));
	}

	public function testDiscardRowIsDroppedNotSent(): void
	{
		$m = $this->svc();
		$m['outbox']->method('findByIdemKey')->willReturn(null);
		$captured = null;
		$m['outbox']->method('insert')->willReturnCallback(
			function (MailOutbox $o) use (&$captured): MailOutbox {
				$captured = $o;
				$o->setId(3);
				return $o;
			}
		);
		$m['svc']->enqueue('', 'otp', 'decoy', [], 'de', null, true);
		$this->assertSame('dropped', $captured->getState());
		$this->assertTrue($captured->getDiscard());
		$this->assertNull($captured->getToEnc());
	}

	public function testDrainSendsClaimedRow(): void
	{
		$msg = $this->createMock(IMessage::class);
		$mailer = $this->createMock(IMailer::class);
		$mailer->method('createMessage')->willReturn($msg);
		$mailer->expects($this->once())->method('send')->with($msg);
		$m = $this->svc(['mailer' => $mailer]);
		$m['outbox']->method('dueBatch')->willReturn([$this->row(1, 'enc:a@b.org')]);
		$m['outbox']->method('claim')->with(1)->willReturn(true);
		$this->assertSame(1, $m['svc']->drain(50));
	}

	public function testDrainSkipsUnclaimedRow(): void
	{
		$mailer = $this->createMock(IMailer::class);
		$mailer->expects($this->never())->method('send');
		$m = $this->svc(['mailer' => $mailer]);
		$m['outbox']->method('dueBatch')->willReturn([$this->row(1, 'enc:a@b.org')]);
		$m['outbox']->method('claim')->willReturn(false);
		$this->assertSame(0, $m['svc']->drain(50));
	}

	public function testDrainDiscardRowNeverSent(): void
	{
		$mailer = $this->createMock(IMailer::class);
		$mailer->expects($this->never())->method('send');
		$m = $this->svc(['mailer' => $mailer]);
		$m['outbox']->method('dueBatch')->willReturn([$this->row(1, '', 0, true)]);
		$m['outbox']->method('claim')->willReturn(true);
		$this->assertSame(0, $m['svc']->drain(50));
	}

	public function testDrainFailureSchedulesRetryThenFailsPermanently(): void
	{
		$mailer = $this->createMock(IMailer::class);
		$mailer->method('createMessage')->willReturn($this->createMock(IMessage::class));
		$mailer->method('send')->willThrowException(new \RuntimeException('smtp down'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning');
		$logger->expects($this->once())->method('error');
		$m = $this->svc(['mailer' => $mailer, 'logger' => $logger]);
		$m['outbox']->method('dueBatch')->willReturn([
			$this->row(1, 'enc:a@b.org', 0),                     // → retry (warning)
			$this->row(2, 'enc:c@d.org', MailOutboxService::MAX_TRIES - 1), // → failed (error)
		]);
		$m['outbox']->method('claim')->willReturn(true);
		$this->assertSame(0, $m['svc']->drain(50));
	}
}
