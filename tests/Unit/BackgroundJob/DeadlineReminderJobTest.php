<?php

declare(strict_types=1);

namespace OCA\NachweisCheck\Tests\Unit\BackgroundJob;

use OCA\NachweisCheck\BackgroundJob\DeadlineReminderJob;
use OCA\NachweisCheck\Db\Deadline;
use OCA\NachweisCheck\Db\Partner;
use OCA\NachweisCheck\Db\PartnerMapper;
use OCA\NachweisCheck\Db\Project;
use OCA\NachweisCheck\Db\ProjectMapper;
use OCA\NachweisCheck\Db\ProjectMember;
use OCA\NachweisCheck\Db\ProjectMemberMapper;
use OCA\NachweisCheck\Service\DeadlineService;
use OCA\NachweisCheck\Service\MailOutboxService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IConfig;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Notification\IManager;
use OCP\Notification\INotification;
use Test\TestCase;

/**
 * FM-08 dual delivery: NC notification per internal member (user opt-out
 * honoured) + outbox mail only to mail_remind members and state=active
 * partners — never to invited partners, never to partner mirror rows.
 */
class DeadlineReminderJobTest extends TestCase
{
	private function member(string $uid, string $role, bool $mail): ProjectMember
	{
		$m = new ProjectMember();
		$m->setUid($uid);
		$m->setRole($role);
		$m->setMailRemind($mail);
		return $m;
	}

	private function partner(string $email, string $state, bool $mail): Partner
	{
		$p = new Partner();
		$p->setEmail($email);
		$p->setState($state);
		$p->setMailRemind($mail);
		$p->setLocale('de');
		return $p;
	}

	private function harness(array $members, array $activePartners, string $projectState = 'active'): array
	{
		$deadline = new Deadline();
		$deadline->setId(77);
		$deadline->setProjectId(5);
		$deadline->setKind('report');
		$deadline->setDueDate(new \DateTime('2026-12-15'));

		$project = new Project();
		$project->setId(5);
		$project->setName('FM Demo');
		$project->setState($projectState);

		$deadlines = $this->createMock(DeadlineService::class);
		$deadlines->method('dueUnnotified')->willReturn([$deadline]);
		$marked = 0;
		$deadlines->method('markNotified')->willReturnCallback(
			function () use (&$marked): void {
				$marked++;
			}
		);

		$projectMapper = $this->createMock(ProjectMapper::class);
		$projectMapper->method('findById')->with(5)->willReturn($project);

		$memberMapper = $this->createMock(ProjectMemberMapper::class);
		$memberMapper->method('findByProject')->with(5)->willReturn($members);

		$partnerMapper = $this->createMock(PartnerMapper::class);
		// FM-08 AC-2: only state=active is ever queried — invited never mailed.
		$partnerMapper->expects($this->any())->method('findByProject')
			->with(5, Partner::STATE_ACTIVE)->willReturn($activePartners);

		$enqueued = [];
		$outbox = $this->createMock(MailOutboxService::class);
		$outbox->method('enqueue')->willReturnCallback(
			function (string $to, string $kind, string $idem, array $params, string $locale, ?int $pid) use (&$enqueued) {
				$enqueued[] = ['to' => $to, 'kind' => $kind, 'idem' => $idem, 'params' => $params, 'pid' => $pid];
				return 1;
			}
		);

		$emails = ['admin1' => 'admin@example.org', 'fin1' => 'fin@example.org', 'quiet1' => 'quiet@example.org'];
		$userManager = $this->createMock(IUserManager::class);
		$userManager->method('get')->willReturnCallback(function (string $uid) use ($emails) {
			if (!isset($emails[$uid])) {
				return null;
			}
			$u = $this->createMock(IUser::class);
			$u->method('getEMailAddress')->willReturn($emails[$uid]);
			return $u;
		});

		$notified = [];
		$notif = $this->createMock(INotification::class);
		$notif->method('setApp')->willReturn($notif);
		$notif->method('setUser')->willReturnCallback(function (string $uid) use (&$notified, $notif) {
			$notified[] = $uid;
			return $notif;
		});
		$notif->method('setDateTime')->willReturn($notif);
		$notif->method('setObject')->willReturn($notif);
		$notif->method('setSubject')->willReturn($notif);
		$manager = $this->createMock(IManager::class);
		$manager->method('createNotification')->willReturn($notif);
		$manager->method('notify');

		$config = $this->createMock(IConfig::class);
		$config->method('getUserValue')->willReturnCallback(
			static fn(string $uid, string $app, string $key, $default = null) =>
				($app === 'nachweischeck' && $key === 'notify_deadlines')
					? ($uid === 'quiet1' ? '0' : '1')
					: ($key === 'lang' ? 'de' : $default)
		);

		$job = new DeadlineReminderJob(
			$this->createMock(ITimeFactory::class),
			$deadlines,
			$projectMapper,
			$memberMapper,
			$partnerMapper,
			$outbox,
			$userManager,
			$manager,
			$config,
		);
		return [
			'job' => $job, 'enqueued' => &$enqueued, 'notified' => &$notified, 'marked' => &$marked,
		];
	}

	private function runJob(DeadlineReminderJob $job): void
	{
		(new \ReflectionMethod($job, 'run'))->invoke($job, null);
	}

	public function testDualDeliveryRespectsOptOutsAndActiveOnly(): void
	{
		$h = $this->harness(
			[
				$this->member('admin1', 'admin', true),
				$this->member('fin1', 'finance', false),          // mail opt-out
				$this->member('partner:9', 'partner', true),      // mirror — skipped in member loop
			],
			[
				$this->partner('active@example.org', Partner::STATE_ACTIVE, true),
				$this->partner('active-quiet@example.org', Partner::STATE_ACTIVE, false), // mail opt-out
			]
		);
		$this->runJob($h['job']);

		$to = array_column($h['enqueued'], 'to');
		sort($to);
		$this->assertSame(['active@example.org', 'admin@example.org'], $to);
		// NC notifications: both internal members (fin1 has no NC opt-out)
		$this->assertSame(['admin1', 'fin1'], $h['notified']);
		// idempotency: (deadline_id, recipient hash)
		foreach ($h['enqueued'] as $e) {
			$this->assertSame('deadline_reminder', $e['kind']);
			$this->assertSame('deadline_reminder:77:' . hash('sha256', $e['to']), $e['idem']);
			$this->assertSame(5, $e['pid']);
			$this->assertSame('FM Demo', $e['params']['project']);
		}
		$this->assertSame(1, $h['marked']);
	}

	public function testNcOptOutDoesNotBlockMail(): void
	{
		$h = $this->harness(
			[$this->member('quiet1', 'member', true)],
			[]
		);
		$this->runJob($h['job']);
		$this->assertSame([], $h['notified']);                       // user silenced pings
		$this->assertSame(['quiet@example.org'], array_column($h['enqueued'], 'to')); // mail still on
	}

	public function testClosedProjectSkipsDelivery(): void
	{
		$h = $this->harness(
			[$this->member('admin1', 'admin', true)],
			[$this->partner('active@example.org', Partner::STATE_ACTIVE, true)],
			'closed'
		);
		$this->runJob($h['job']);
		$this->assertSame([], $h['enqueued']);
		$this->assertSame([], $h['notified']);
		$this->assertSame(1, $h['marked']);
	}
}
