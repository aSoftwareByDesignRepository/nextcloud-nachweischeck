<?php

declare(strict_types=1);

/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * External partner directory (FM-06). A partner row is mirrored by a
 * project-member row with role `partner` and uid `partner:<id>` so the
 * team roster can show the portal status (invited|active|revoked) next to
 * the internal members. Portal authentication itself is FM-09 (Slice 3);
 * this service owns only the directory rows + state + reminder opt-out.
 *
 * Reminder mail goes ONLY to state=active partners (FM-08) — `invited`
 * rows have never proven mailbox ownership.
 */

namespace OCA\NachweisCheck\Service;

use OCA\NachweisCheck\Db\MailOutboxMapper;
use OCA\NachweisCheck\Db\Partner;
use OCA\NachweisCheck\Db\PartnerMapper;
use OCA\NachweisCheck\Db\ProjectMapper;
use OCA\NachweisCheck\Db\ProjectMember;
use OCA\NachweisCheck\Db\ProjectMemberMapper;
use OCA\NachweisCheck\Exception\NotFoundException;
use OCA\NachweisCheck\Exception\ValidationException;
use OCP\DB\Exception as DbException;
use OCP\IDBConnection;
use OCP\IURLGenerator;

class PartnerService
{
	public const EMAIL_MAX = 254;
	public const NAME_MAX = 190;
	/** Directory size cap per project (FM-09 §7 abuse limits). */
	public const MAX_PARTNERS_PER_PROJECT = 50;
	/** Invite mails per partner (TH-02): at most 3, at least 24h apart. */
	public const MAX_INVITES = 3;

	public function __construct(
		private readonly PartnerMapper $partners,
		private readonly ProjectMemberMapper $members,
		private readonly AuditService $audit,
		private readonly IDBConnection $db,
		private readonly MailOutboxService $outbox,
		private readonly MailOutboxMapper $outboxMapper,
		private readonly ProjectMapper $projects,
		private readonly IURLGenerator $urls,
		private readonly PortalSessionService $portalSessions,
	) {
	}

	public static function memberUid(int $partnerId): string
	{
		return 'partner:' . $partnerId;
	}

	/** @return list<Partner> */
	public function list(int $projectId): array
	{
		return $this->partners->findByProject($projectId);
	}

	public function getOrFail(int $projectId, int $partnerId): Partner
	{
		$partner = $this->partners->findById($partnerId);
		if ($partner === null || $partner->getProjectId() !== $projectId) {
			throw new NotFoundException();
		}
		return $partner;
	}

	public function create(
		int $projectId,
		string $email,
		?string $displayName,
		?string $orgName,
		?string $locale,
		string $actor,
	): Partner {
		$email = strtolower(trim($email));
		$fields = [];
		if ($email === '' || mb_strlen($email) > self::EMAIL_MAX || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
			$fields['email'] = 'A valid e-mail address is required.';
		}
		$displayName = $displayName !== null && trim($displayName) !== '' ? trim($displayName) : null;
		if ($displayName !== null && mb_strlen($displayName) > self::NAME_MAX) {
			$fields['display_name'] = 'Name is too long (max 190 characters).';
		}
		$orgName = $orgName !== null && trim($orgName) !== '' ? trim($orgName) : null;
		if ($orgName !== null && mb_strlen($orgName) > self::NAME_MAX) {
			$fields['org_name'] = 'Organisation is too long (max 190 characters).';
		}
		$locale = $locale !== null && trim($locale) !== '' ? trim($locale) : 'de';
		if (mb_strlen($locale) > 8 || !preg_match('/^[a-z]{2,3}(_[A-Z]{2})?$/', $locale)) {
			$fields['locale'] = 'Invalid locale.';
		}
		if ($fields !== []) {
			throw new ValidationException($fields);
		}
		if ($this->partners->findByProjectAndEmail($projectId, $email) !== null) {
			throw new ValidationException(['email' => 'This partner already exists in the project.']);
		}
		if ($this->partners->countByProject($projectId) >= self::MAX_PARTNERS_PER_PROJECT) {
			throw new ValidationException(['partner_limit' => 'This project already has the maximum number of partners.']);
		}

		$partner = new Partner();
		$partner->setProjectId($projectId);
		$partner->setEmail($email);
		$partner->setDisplayName($displayName);
		$partner->setOrgName($orgName);
		$partner->setState(Partner::STATE_INVITED);
		$partner->setLocale($locale);
		$partner->setMailRemind(true);
		$now = new \DateTime();
		$partner->setCreatedAt($now);

		$this->db->beginTransaction();
		try {
			$partner = $this->partners->insert($partner);
			$member = new ProjectMember();
			$member->setProjectId($projectId);
			$member->setUid(self::memberUid((int)$partner->getId()));
			$member->setRole(PermissionService::ROLE_PARTNER);
			$member->setDisplayName($displayName ?? $orgName ?? $email);
			$member->setMailRemind(true);
			$member->setCreatedAt($now);
			$this->members->insert($member);
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			if ($e instanceof DbException && $e->getReason() === DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw new ValidationException(['email' => 'This partner already exists in the project.']);
			}
			throw $e;
		}

		$this->audit->record($projectId, 'partner', (int)$partner->getId(), 'create', $actor, null, [
			'email' => $email,
			'state' => Partner::STATE_INVITED,
		]);
		// First invite mail (best-effort — caps may already bite on a
		// re-created row; the directory row exists either way).
		$this->sendInvite($projectId, $partner, $actor);
		return $partner;
	}

	/**
	 * Queue the portal invite mail for one partner (TH-02 caps: max 3 per
	 * partner, ≥24h apart; idempotency `invite:<partner_id>:<n>` so a
	 * re-send is a NEW mail while retries of the same send replay).
	 * Returns true when a mail was queued.
	 */
	public function sendInvite(int $projectId, Partner $partner, string $actor): bool
	{
		$id = (int)$partner->getId();
		$prefix = 'invite:' . $id . ':';
		$sent = $this->outboxMapper->countByIdemPrefix($prefix);
		if ($sent >= self::MAX_INVITES) {
			return false;
		}
		$latest = $this->outboxMapper->latestCreatedByIdemPrefix($prefix);
		if ($latest !== null && $latest > (new \DateTime())->modify('-24 hours')) {
			return false;
		}
		$project = $this->projects->findById($projectId);
		$id = $this->outbox->enqueue(
			$partner->getEmail(),
			'invite',
			$prefix . ($sent + 1),
			[
				'project' => $project?->getName() ?? '',
				'portal_url' => $this->urls->linkToRouteAbsolute('nachweischeck.portalPage.shell'),
			],
			$partner->getLocale() !== '' ? $partner->getLocale() : 'de',
			$projectId,
		);
		if ($id === null) {
			return false;
		}
		$this->audit->record($projectId, 'partner', (int)$partner->getId(), 'invite', $actor, null, [
			'attempt' => $sent + 1,
		]);
		return true;
	}

	/** Lead-triggered re-invite (same TH-02 caps as the create-time mail). */
	public function resendInvite(int $projectId, int $partnerId, string $actor): bool
	{
		$partner = $this->getOrFail($projectId, $partnerId);
		if ($partner->getState() === Partner::STATE_REVOKED) {
			return false;
		}
		return $this->sendInvite($projectId, $partner, $actor);
	}

	/**
	 * First successful portal login proves mailbox ownership: invited →
	 * active (only active partners receive turnus mail, FM-08).
	 */
	public function markLoggedIn(Partner $partner): void
	{
		if ($partner->getState() === Partner::STATE_INVITED) {
			$partner->setState(Partner::STATE_ACTIVE);
		}
		$partner->setLastLoginAt(new \DateTime());
		$this->partners->update($partner);
	}

	/**
	 * DSGVO deletion (FM-09): scrub identity fields, revoke the portal
	 * state + every session, keep submissions and audit history intact
	 * (the mirror member row reads `partner:deleted` from now on).
	 */
	public function anonymize(int $projectId, int $partnerId, string $actor): Partner
	{
		$partner = $this->getOrFail($projectId, $partnerId);
		$before = ['state' => $partner->getState()];
		$partner->setEmail('deleted-partner-' . $partnerId . '@invalid');
		$partner->setDisplayName(null);
		$partner->setOrgName(null);
		$partner->setState(Partner::STATE_REVOKED);
		$partner = $this->partners->update($partner);
		$member = $this->members->findByProjectAndUid($projectId, self::memberUid($partnerId));
		if ($member !== null) {
			$member->setDisplayName('partner:deleted');
			$this->members->update($member);
		}
		$this->portalSessions->revokeAllForPartner($partnerId);
		$this->audit->record($projectId, 'partner', $partnerId, 'anonymize', $actor, $before, [
			'state' => Partner::STATE_REVOKED,
			'email' => $partner->getEmail(),
		]);
		return $partner;
	}

	public function revoke(int $projectId, int $partnerId, string $actor): Partner
	{
		$partner = $this->getOrFail($projectId, $partnerId);
		if ($partner->getState() === Partner::STATE_REVOKED) {
			return $partner;
		}
		$before = ['state' => $partner->getState()];
		$partner->setState(Partner::STATE_REVOKED);
		$partner = $this->partners->update($partner);
		// Live portal sessions die with the revocation (FM-Z5 adjacent).
		$this->portalSessions->revokeAllForPartner($partnerId);
		$this->audit->record($projectId, 'partner', $partnerId, 'revoke', $actor, $before, [
			'state' => Partner::STATE_REVOKED,
		]);
		return $partner;
	}

	public function setMailRemind(int $projectId, int $partnerId, bool $remind, string $actor): Partner
	{
		$partner = $this->getOrFail($projectId, $partnerId);
		$before = ['mail_remind' => (bool)$partner->getMailRemind()];
		$partner->setMailRemind($remind);
		$partner = $this->partners->update($partner);
		$member = $this->members->findByProjectAndUid($projectId, self::memberUid($partnerId));
		if ($member !== null && (bool)$member->getMailRemind() !== $remind) {
			$member->setMailRemind($remind);
			$this->members->update($member);
		}
		$this->audit->record($projectId, 'partner', $partnerId, 'mail_remind', $actor, $before, [
			'mail_remind' => $remind,
		]);
		return $partner;
	}
}
