<?php

declare(strict_types=1);

/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Outbound mail bodies for the outbox (FM-08, copy-adapted from
 * kanzleicheck). Plain-text only; every interpolated header/body value is
 * CRLF-stripped so project names and similar free text can never inject
 * headers or fake body lines. No salary data, no person data — only the
 * project name, the deadline kind label and the due date.
 */

namespace OCA\NachweisCheck\Service;

class MailRenderer
{
	/** @return array{subject:string,text:string} */
	public static function render(string $kind, array $params, string $locale): array
	{
		$de = str_starts_with(strtolower($locale), 'de');
		if ($kind === 'portal_otp') {
			$project = self::clean($params['project'] ?? '') ?: ($de ? 'Ihr Projekt' : 'your project');
			$code = self::clean($params['code'] ?? '');
			$magic = self::clean($params['magic_url'] ?? '');
			$lines = $de ? [
				"Sie haben einen Anmeldecode für das NachweisCheck-Portal ({$project}) angefordert.",
				'',
				"Code: {$code}",
			] : [
				"You requested a sign-in code for the NachweisCheck portal ({$project}).",
				'',
				"Code: {$code}",
			];
			if ($magic !== '') {
				$lines[] = '';
				$lines[] = $de ? "Oder melden Sie sich direkt an: {$magic}" : "Or sign in directly: {$magic}";
			}
			$lines[] = '';
			$lines[] = $de ? 'Der Code ist 10 Minuten gültig. Wenn Sie das nicht angefordert haben, ignorieren Sie diese E-Mail.' : 'The code is valid for 10 minutes. If you did not request this, ignore this email.';
			return [
				'subject' => $de ? "NachweisCheck: Ihr Anmeldecode ({$project})" : "NachweisCheck: your sign-in code ({$project})",
				'text' => implode("\n", $lines) . "\n",
			];
		}
		if ($kind === 'deadline_reminder') {
			$project = self::clean($params['project'] ?? '') ?: ($de ? 'Ihr Projekt' : 'your project');
			$due = self::clean($params['due'] ?? '');
			$label = self::deadlineLabel(self::clean($params['deadline_kind'] ?? ''), $de);
			$duePart = $due !== '' ? ($de ? " am {$due}" : " due on {$due}") : '';
			return [
				'subject' => $de
					? "NachweisCheck: {$project} – {$label} fällig{$duePart}"
					: "NachweisCheck: {$project} – {$label} due{$duePart}",
				'text' => implode("\n", $de ? [
					"Für das Projekt {$project} wird ein {$label}{$duePart} fällig.",
					'',
					'Bitte öffnen Sie NachweisCheck für Details.',
					'',
					'Diese Erinnerung erhalten Sie, weil Sie am Projekt beteiligt sind.',
				] : [
					"A {$label}{$duePart} is due for the project {$project}.",
					'',
					'Please open NachweisCheck for details.',
					'',
					'You receive this reminder because you are involved in the project.',
				]) . "\n",
			];
		}

		if ($kind === 'otp') {
			$code = self::clean($params['code'] ?? '');
			$magicUrl = self::clean($params['magic_url'] ?? '');
			$lines = $de ? [
				'Ihr Anmeldecode für das NachweisCheck-Partnerportal lautet:',
				'',
				'    ' . $code,
				'',
				'Der Code ist 10 Minuten gültig. Geben Sie ihn im Portal ein — oder öffnen Sie den folgenden Link (ebenfalls 10 Minuten gültig):',
			] : [
				'Your sign-in code for the NachweisCheck partner portal is:',
				'',
				'    ' . $code,
				'',
				'The code is valid for 10 minutes. Enter it in the portal — or open this link (also valid for 10 minutes):',
			];
			if ($magicUrl !== '') {
				$lines[] = '';
				$lines[] = $magicUrl;
			}
			$lines[] = '';
			$lines[] = $de
				? 'Wenn Sie diese Anmeldung nicht angefordert haben, ignorieren Sie diese E-Mail einfach.'
				: 'If you did not request this sign-in, simply ignore this e-mail.';
			return [
				'subject' => $de ? 'NachweisCheck: Ihr Anmeldecode' : 'NachweisCheck: your sign-in code',
				'text' => implode("\n", $lines) . "\n",
			];
		}

		if ($kind === 'invite') {
			$project = self::clean($params['project'] ?? '') ?: ($de ? 'ein Projekt' : 'a project');
			$portalUrl = self::clean($params['portal_url'] ?? '');
			$lines = $de ? [
				"Sie wurden zum Projekt {$project} in NachweisCheck eingeladen.",
				'',
				'Melden Sie sich im Partnerportal mit Ihrer E-Mail-Adresse an — Sie erhalten einen Code per E-Mail.',
			] : [
				"You have been invited to the project {$project} in NachweisCheck.",
				'',
				'Sign in to the partner portal with your e-mail address — you will receive a code by e-mail.',
			];
			if ($portalUrl !== '') {
				$lines[] = '';
				$lines[] = $portalUrl;
			}
			$lines[] = '';
			$lines[] = $de
				? 'Wenn Sie diese Einladung nicht erwarten, ignorieren Sie diese E-Mail einfach.'
				: 'If you were not expecting this invitation, simply ignore this e-mail.';
			return [
				'subject' => $de
					? "NachweisCheck: Einladung zum Projekt {$project}"
					: "NachweisCheck: invitation to the project {$project}",
				'text' => implode("\n", $lines) . "\n",
			];
		}

		return [
			'subject' => $de ? 'NachweisCheck: Aktualisierung' : 'NachweisCheck: update',
			'text' => implode("\n", $de ? [
				'Es gibt eine Aktualisierung in NachweisCheck.',
				'',
				'Bitte öffnen Sie NachweisCheck für Details.',
			] : [
				'There is an update in NachweisCheck.',
				'',
				'Please open NachweisCheck for details.',
			]) . "\n",
		];
	}

	private static function deadlineLabel(string $kind, bool $de): string
	{
		return match ($kind) {
			'report' => $de ? 'Bericht' : 'report',
			'nachweis_frist' => $de ? 'Verwendungsnachweis' : 'final usage report',
			'zwischennachweis' => $de ? 'Zwischennachweis' : 'interim report',
			'bew_end_warning' => $de ? 'das Förderende' : 'the funding period end',
			'ap_end' => $de ? 'das Arbeitspaketende' : 'work package end',
			default => $de ? 'eine Frist' : 'deadline',
		};
	}

	/**
	 * CRLF-strip + whitespace-collapse one interpolated value. Applied to
	 * every param before it reaches a header or the plain-text body, so a
	 * project named "X\r\nBcc: ..." renders as one harmless line.
	 */
	private static function clean(mixed $v): string
	{
		if (!is_scalar($v)) {
			return '';
		}
		$s = preg_replace('/[\r\n]+/', ' ', (string)$v) ?? (string)$v;
		$s = preg_replace('/\s+/', ' ', $s) ?? $s;
		return trim($s);
	}
}
