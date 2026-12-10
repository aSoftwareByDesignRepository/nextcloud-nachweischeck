<?php

declare(strict_types=1);

namespace OCA\NachweisCheck\Tests\Unit\Service;

use OCA\NachweisCheck\Service\TokenService;
use PHPUnit\Framework\TestCase;

class TokenServiceTest extends TestCase
{
	public function testMintReturnsTokenAndHash(): void
	{
		$svc = new TokenService();
		[$token, $hash] = $svc->mint();
		$this->assertNotSame('', $token);
		$this->assertSame(hash('sha256', $token), $hash);
		$this->assertTrue($svc->verify($token, $hash));
		$this->assertFalse($svc->verify('wrong', $hash));
	}

	public function testMintOtpIsSixDigits(): void
	{
		$svc = new TokenService();
		for ($i = 0; $i < 20; $i++) {
			$code = $svc->mintOtp();
			$this->assertMatchesRegularExpression('/^\d{6}$/', $code);
		}
	}
}
