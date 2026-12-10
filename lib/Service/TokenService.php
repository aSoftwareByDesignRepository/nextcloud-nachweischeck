<?php

declare(strict_types=1);

/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Bearer-token mint/verify. Only SHA-256 hashes are persisted; plaintext
 * exists once (cookie/mail). Constant-time compare.
 */

namespace OCA\NachweisCheck\Service;

class TokenService
{
	/** @return array{0:string,1:string} [plaintext token, sha256 hash] */
	public function mint(int $bytes = 32): array
	{
		$token = rtrim(strtr(base64_encode(random_bytes(max(1, $bytes))), '+/', '-_'), '=');
		return [$token, $this->hash($token)];
	}

	public function hash(string $token): string
	{
		return hash('sha256', $token);
	}

	public function verify(string $presentedToken, string $storedHash): bool
	{
		return hash_equals($storedHash, $this->hash($presentedToken));
	}

	/** Human-typable OTP code; random_int only. */
	public function mintOtp(): string
	{
		return str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
	}
}
