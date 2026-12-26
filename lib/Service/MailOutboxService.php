<?php

declare(strict_types=1);

/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Mail outbox (FM-08, copy-adapted from kanzleicheck MailOutboxService):
 * every outbound mail is a queued row — never an inline IMailer::send in
 * a request or job path (NN-02).
 *
 * - idem_key UNIQUE — enqueue replays return the existing row, retries
 *   never double-send; callers pass `deadline_<id>:<recipient-hash>` so
 *   (deadline_id, recipient) is the effective idempotency pair
 * - per-project cap 200 mails/day (FM-08) + global pending cap 10,000
 * - drain 50/run, backoff 1→5→15→60→60 min, max 6 tries → failed
 * - recipient ICrypto-encrypted at rest + sha256 to_hash for lookups
 * - discard rows: queued, marked dropped, never delivered (constant-path
 *   decoys for the Slice-3 portal; supported here so FM-09 can reuse it)
 */

namespace OCA\NachweisCheck\Service;

use OCA\NachweisCheck\Db\MailOutbox;
use OCA\NachweisCheck\Db\MailOutboxMapper;
use OCP\DB\Exception as DbException;
use OCP\IDBConnection;
use OCP\Mail\IMailer;
use OCP\Security\ICrypto;
use Psr\Log\LoggerInterface;

class MailOutboxService
{
	public const MAX_PENDING = 10000;
	public const MAX_TRIES = 6;
	public const PROJECT_DAILY_CAP = 200;
	/** Kinds exempt from the pending cap (login-critical; Slice-3 OTP). */
	public const KINDS_NO_PENDING_CAP = ['otp'];

	public function __construct(
		private readonly MailOutboxMapper $outbox,
		private readonly IMailer $mailer,
		private readonly ICrypto $crypto,
		private readonly IDBConnection $db,
		private readonly LoggerInterface $logger,
	) {
	}

	/**
	 * Enqueue one mail. $params are template params — never content or
	 * salary fields. Returns the row id, the existing row id on idem
	 * replay, or null when a cap drops the mail (logged, never queued
	 * unboundedly).
	 */
	public function enqueue(
		string $to,
		string $kind,
		string $idemKey,
		array $params = [],
		string $locale = 'de',
		?int $projectId = null,
		bool $discard = false,
	): ?int {
		$to = strtolower(trim($to));
		$existing = $this->outbox->findByIdemKey($idemKey);
		if ($existing !== null) {
			return (int)$existing->getId();
		}
		if (!$discard && $to === '') {
			$this->logger->warning('nachweischeck outbox: empty recipient dropped', ['kind' => $kind]);
			return null;
		}
		if (!$discard && $projectId !== null) {
			$since = new \DateTime('today');
			if ($this->outbox->countProjectCreatedSince($projectId, $since) >= self::PROJECT_DAILY_CAP) {
				$this->logger->warning('nachweischeck outbox: per-project daily cap reached — dropping mail', [
					'kind' => $kind, 'project_id' => $projectId,
				]);
				return null;
			}
		}
		if (!$discard && !in_array($kind, self::KINDS_NO_PENDING_CAP, true)
			&& $this->outbox->pendingCount() >= self::MAX_PENDING) {
			$this->logger->warning('nachweischeck outbox: pending cap reached — dropping mail', ['kind' => $kind]);
			return null;
		}

		$now = new \DateTime();
		$o = new MailOutbox();
		$o->setIdemKey($idemKey);
		$o->setKind($kind);
		$o->setProjectId($projectId);
		$o->setToHash(hash('sha256', $to));
		$o->setToEnc($to === '' ? null : $this->crypto->encrypt($to));
		$o->setLocale($locale !== '' ? $locale : 'de');
		$o->setParamsJson(json_encode($params, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}');
		$o->setDiscard($discard);
		$o->setState($discard ? 'dropped' : 'pending');
		$o->setTries(0);
		$o->setNextTryAt($now);
		$o->setCreatedAt($now);
		try {
			$ins = $this->outbox->insert($o);
			return (int)$ins->getId();
		} catch (DbException $e) {
			// idem race: a concurrent enqueue on the same idem_key won — return its row.
			if ($e->getReason() === DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION
				&& ($winner = $this->outbox->findByIdemKey($idemKey)) !== null) {
				return (int)$winner->getId();
			}
			throw $e;
		}
	}

	/**
	 * Drain up to $batch due rows. Each row is CAS-claimed first — two
	 * drainers can never send the same mail.
	 */
	public function drain(int $batch = 50): int
	{
		$sent = 0;
		foreach ($this->outbox->dueBatch(new \DateTime(), $batch) as $row) {
			$id = (int)$row->getId();
			if (!$this->outbox->claim($id)) {
				continue;
			}
			if ((bool)$row->getDiscard()) {
				$this->finish($id, 'dropped');
				continue;
			}
			try {
				$to = $this->crypto->decrypt((string)$row->getToEnc());
				$this->send(
					$to,
					(string)$row->getKind(),
					json_decode((string)($row->getParamsJson() ?? '{}'), true) ?: [],
					(string)($row->getLocale() ?? 'de'),
				);
				$this->finish($id, 'sent');
				$sent++;
			} catch (\Throwable $e) {
				$this->retryOrFail($id, (int)$row->getTries(), $e);
			}
		}
		return $sent;
	}

	/** One mail through the instance IMailer. Overridable seam for tests. */
	protected function send(string $to, string $kind, array $params, string $locale): void
	{
		$mail = MailRenderer::render($kind, $params, $locale);
		$message = $this->mailer->createMessage();
		$message->setTo([$to => $to]);
		$message->setSubject(str_replace(["\r", "\n"], ' ', $mail['subject']));
		$message->setPlainBody($mail['text']);
		// outbound-mail-guard:ok — durable outbox; enqueue bounded by MAX_PENDING + per-project daily cap, sends only claimed pending rows
		$this->mailer->send($message);
	}

	private function finish(int $id, string $state): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->update(MailOutboxMapper::TABLE)
			->set('state', $qb->createNamedParameter($state))
			->set('sent_at', $qb->createNamedParameter(new \DateTime(), 'datetime'))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id)));
		$qb->executeStatement();
	}

	private function retryOrFail(int $id, int $tries, \Throwable $e): void
	{
		$tries++;
		if ($tries >= self::MAX_TRIES) {
			$this->finish($id, 'failed');
			$this->logger->error('nachweischeck outbox mail failed permanently', [
				'id' => $id, 'exception' => $e->getMessage(),
			]);
			return;
		}
		$delay = [60, 300, 900, 3600, 3600][$tries - 1] ?? 3600;
		$next = (new \DateTime())->modify('+' . $delay . ' seconds');
		$qb = $this->db->getQueryBuilder();
		$qb->update(MailOutboxMapper::TABLE)
			->set('state', $qb->createNamedParameter('pending'))
			->set('tries', $qb->createNamedParameter($tries))
			->set('next_try_at', $qb->createNamedParameter($next, 'datetime'))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id)));
		$qb->executeStatement();
		$this->logger->warning('nachweischeck outbox mail retry scheduled', [
			'id' => $id, 'tries' => $tries,
		]);
	}
}
