<?php

declare(strict_types=1);

/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Daily deadline notifier (MH-10, I-10, FM-08 dual delivery):
 *  - NC notification to every internal member (partner mirror rows have
 *    no NC account and are skipped), honouring the per-user
 *    `notify_deadlines` opt-out.
 *  - Outbox mail (never a synchronous send) to internal members with
 *    `mail_remind` enabled (address via IUserManager) and to partners in
 *    state `active` ONLY — an `invited` partner has never proven mailbox
 *    ownership and never receives turnus mail (FM-08 AC-2).
 * Idempotency is `(deadline_id, recipient)` via the outbox idem_key, so
 * a re-run after a crash never double-sends; `notified_at` still dedupes
 * the NC notifications.
 */

namespace OCA\NachweisCheck\BackgroundJob;

use OCA\NachweisCheck\Db\Partner;
use OCA\NachweisCheck\Db\PartnerMapper;
use OCA\NachweisCheck\Db\ProjectMapper;
use OCA\NachweisCheck\Db\ProjectMemberMapper;
use OCA\NachweisCheck\Service\DeadlineService;
use OCA\NachweisCheck\Service\MailOutboxService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use OCP\IConfig;
use OCP\IUserManager;
use OCP\Notification\IManager;

class DeadlineReminderJob extends TimedJob
{
	public function __construct(
		ITimeFactory $time,
		private readonly DeadlineService $deadlines,
		private readonly ProjectMapper $projectMapper,
		private readonly ProjectMemberMapper $memberMapper,
		private readonly PartnerMapper $partnerMapper,
		private readonly MailOutboxService $outbox,
		private readonly IUserManager $userManager,
		private readonly IManager $notifications,
		private readonly IConfig $userConfig,
	) {
		parent::__construct($time);
		$this->setInterval(24 * 3600);
	}

	protected function run($argument): void
	{
		foreach ($this->deadlines->dueUnnotified() as $d) {
			$project = $this->projectMapper->findById($d->getProjectId());
			if ($project === null || $project->getState() === 'closed') {
				$this->deadlines->markNotified($d);
				continue;
			}
			$mailParams = [
				'project' => $project->getName(),
				'due' => $d->getDueDate()?->format('Y-m-d') ?? '',
				'deadline_kind' => $d->getKind(),
			];

			foreach ($this->memberMapper->findByProject($d->getProjectId()) as $m) {
				if ($m->getRole() === 'partner') {
					continue; // mirror row — partners are handled below
				}
				// Per-user opt-out (I-10): users silence deadline pings without
				// losing member rights — stored in user config, never in logs.
				if ($this->userConfig->getUserValue($m->getUid(), 'nachweischeck', 'notify_deadlines', '1') !== '0') {
					$notif = $this->notifications->createNotification();
					$notif->setApp('nachweischeck')
						->setUser($m->getUid())
						->setDateTime(new \DateTime())
						->setObject('deadline', (string)$d->getId())
						->setSubject('nw_deadline', [
							'kind' => $d->getKind(),
							'due' => $d->getDueDate()?->format('Y-m-d'),
							'project' => $project->getName(),
						]);
					$this->notifications->notify($notif);
				}
				// FM-08 mail leg for internal members (default on, team-UI opt-out).
				if (!(bool)$m->getMailRemind()) {
					continue;
				}
				$email = strtolower(trim((string)($this->userManager->get($m->getUid())?->getEMailAddress() ?? '')));
				if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
					continue;
				}
				$locale = $this->userConfig->getUserValue($m->getUid(), 'core', 'lang', 'de') ?: 'de';
				$this->outbox->enqueue(
					$email,
					'deadline_reminder',
					$this->idemKey((int)$d->getId(), $email),
					$mailParams,
					(string)$locale,
					$d->getProjectId(),
				);
			}

			// FM-08 mail leg for partners: state=active only, never invited.
			foreach ($this->partnerMapper->findByProject($d->getProjectId(), Partner::STATE_ACTIVE) as $partner) {
				if (!(bool)$partner->getMailRemind()) {
					continue;
				}
				$email = strtolower(trim($partner->getEmail()));
				if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
					continue;
				}
				$this->outbox->enqueue(
					$email,
					'deadline_reminder',
					$this->idemKey((int)$d->getId(), $email),
					$mailParams,
					$partner->getLocale() ?: 'de',
					$d->getProjectId(),
				);
			}

			$this->deadlines->markNotified($d);
		}
	}

	private function idemKey(int $deadlineId, string $email): string
	{
		return 'deadline_reminder:' . $deadlineId . ':' . hash('sha256', $email);
	}
}
