<?php

declare(strict_types=1);

/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Passwordless partner login (FM-09, kanzleicheck AF-04 shape):
 * request → constant-path 202 {accepted:true} for known AND unknown
 * mail (unknown/over-cap → discard outbox row, never delivered, no
 * oracle — TH-01/03); verify/magic → hash-only sessions (cookie
 * HttpOnly + SameSite=Lax, token also returned for the scoped path).
 * Caps: per-mail 1/10min + 5/day, global 100/day, per-IP 3/15min
 * secondary — breaching caps changes nothing observable.
 */

namespace OCA\NachweisCheck\Controller;

use OCA\NachweisCheck\Db\Partner;
use OCA\NachweisCheck\Db\PartnerMapper;
use OCA\NachweisCheck\Exception\NotFoundException;
use OCA\NachweisCheck\Service\AuditService;
use OCA\NachweisCheck\Service\MailOutboxService;
use OCA\NachweisCheck\Service\OtpService;
use OCA\NachweisCheck\Service\PartnerService;
use OCA\NachweisCheck\Service\PortalSessionService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\Server;

class PortalAuthController extends Controller
{
	public const SESSION_COOKIE = 'nw_psess';

	public function __construct(
		string $appName,
		IRequest $request,
		private readonly OtpService $otp,
		private readonly PartnerMapper $partnerMapper,
		private readonly PartnerService $partnerSvc,
		private readonly PortalSessionService $sessions,
		private readonly MailOutboxService $outbox,
		private readonly AuditService $audit,
		private readonly IURLGenerator $urls,
	) {
		parent::__construct($appName, $request);
	}

	#[PublicPage]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 30, period: 300)]
	public function request(): JSONResponse
	{
		$email = strtolower(trim($this->strParam('email', '')));
		$ip = (string)($this->request->getRemoteAddress() ?: '');
		$partners = $email !== '' ? $this->livePartners($email) : [];
		$deliver = $partners !== []
			&& $this->otp->canSendToEmail($email)
			&& $this->otp->canSendFromIp($ip);
		if ($deliver) {
			[$code, $magic] = $this->otp->issue($email, OtpService::PURPOSE_LOGIN, $ip, true);
			$magicUrl = $this->urls->linkToRouteAbsolute('nachweischeck.portalPage.shellToken', ['token' => $magic]);
			$locale = $partners[0]->getLocale() !== '' ? $partners[0]->getLocale() : 'de';
			$this->outbox->enqueue(
				$email,
				'otp',
				'otp:' . $email . ':' . hash('sha256', $code),
				['code' => $code, 'magic_url' => $magicUrl],
				$locale,
			);
			foreach ($partners as $partner) {
				$this->audit->record($partner->getProjectId(), 'partner', (int)$partner->getId(), 'portal_otp_request', $this->actor($partner));
			}
			$this->drainAsync();
		} else {
			// discard row — same code path, never delivered (AF-04)
			$this->outbox->enqueue(
				$email !== '' ? $email : 'unknown@invalid',
				'otp',
				'otp-discard:' . bin2hex(random_bytes(16)),
				[],
				'de',
				null,
				true,
			);
		}
		return new JSONResponse(['accepted' => true], 202);
	}

	#[PublicPage]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 20, period: 300)]
	public function verify(): JSONResponse
	{
		$email = strtolower(trim($this->strParam('email', '')));
		$code = trim($this->strParam('code', ''));
		if (!preg_match('/^\d{6}$/', $code)) {
			return $this->invalidCode();
		}
		$partners = $this->livePartners($email);
		$otpId = $this->otp->verify($email, OtpService::PURPOSE_LOGIN, $code);
		if ($otpId === null || $partners === []) {
			foreach ($partners as $partner) {
				$this->audit->record($partner->getProjectId(), 'partner', (int)$partner->getId(), 'portal_login_fail', $this->actor($partner));
			}
			return $this->invalidCode();
		}
		return $this->issueSessions($partners);
	}

	/** Magic-link consume (the shell's confirm button POSTs here). */
	#[PublicPage]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 20, period: 300)]
	public function magicPost(string $token): JSONResponse
	{
		$otp = $this->otp->consumeMagic($token);
		if ($otp === null || $otp->getPurpose() !== OtpService::PURPOSE_LOGIN) {
			throw new NotFoundException();
		}
		$partners = $this->livePartners((string)$otp->getEmail());
		if ($partners === []) {
			throw new NotFoundException();
		}
		return $this->issueSessions($partners);
	}

	#[PublicPage]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function logout(): JSONResponse
	{
		$token = $this->strParam('token', '') ?: (string)$this->request->getCookie(self::SESSION_COOKIE);
		if ($token !== '') {
			$this->sessions->revokeByToken($token);
		}
		$resp = new JSONResponse(null, 204);
		$resp->addCookie(self::SESSION_COOKIE, '', new \DateTime('@1'), 'Lax');
		return $resp;
	}

	/**
	 * One session per matched partner row (an e-mail may serve several
	 * projects); the first token also lands in the HttpOnly cookie.
	 * @param list<Partner> $partners
	 */
	private function issueSessions(array $partners): JSONResponse
	{
		$ua = (string)($this->request->getHeader('User-Agent') ?? '');
		$issued = [];
		foreach ($partners as $partner) {
			$this->partnerSvc->markLoggedIn($partner);
			[$token] = $this->sessions->create((int)$partner->getId(), $ua);
			$issued[] = [
				'partner_id' => (int)$partner->getId(),
				'project_id' => $partner->getProjectId(),
				'token' => $token,
			];
			$this->audit->record($partner->getProjectId(), 'partner', (int)$partner->getId(), 'portal_login', $this->actor($partner));
		}
		$resp = new JSONResponse(['success' => true, 'data' => ['sessions' => $issued]]);
		if ($issued !== []) {
			$resp->addCookie(self::SESSION_COOKIE, $issued[0]['token'], null, 'Lax');
		}
		return $resp;
	}

	/** @return list<Partner> non-revoked partner rows for an e-mail */
	private function livePartners(string $email): array
	{
		return array_values(array_filter(
			$this->partnerMapper->findByEmail($email),
			static fn(Partner $p): bool => $p->getState() !== Partner::STATE_REVOKED,
		));
	}

	private function actor(Partner $partner): string
	{
		return PartnerService::memberUid((int)$partner->getId());
	}

	private function invalidCode(): JSONResponse
	{
		return new JSONResponse(['success' => false, 'error' => 'INVALID_CODE', 'message' => 'The code is incorrect or has expired.', 'fields' => (object)[]], 400);
	}

	private function strParam(string $name, string $default): string
	{
		$v = $this->request->getParam($name, $default);
		return is_string($v) ? $v : $default;
	}

	/** Post-response immediate drain attempt for OTP mails (ZF-09). */
	private function drainAsync(): void
	{
		try {
			$this->outbox->drain(5);
		} catch (\Throwable $e) {
			Server::get(\Psr\Log\LoggerInterface::class)->warning('nachweischeck portal OTP drain failed', ['e' => $e->getMessage()]);
		}
	}
}
