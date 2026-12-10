<?php

declare(strict_types=1);

namespace OCA\NachweisCheck\Tests\Integration\Controller;

use OCA\NachweisCheck\Controller\PortalPageController;
use OCP\AppFramework\Http;
use OCP\IRequest;
use Test\TestCase;

/**
 * Regression (live-caught 2026-12-10): PublicTemplateResponse arg#4 is
 * $status (int) — the portal shell passed 'guest' there and every
 * /portal page 500'd with a TypeError. Constructing the response must
 * succeed and carry HTTP 200 for both shell routes.
 * Integration suite only: the response constructor itself calls
 * Util::addScript + Server::get — needs the real NC container.
 */
class PortalPageControllerTest extends TestCase
{
	public function testShellRendersOk(): void
	{
		$c = new PortalPageController('nachweischeck', $this->createMock(IRequest::class));
		$resp = $c->shell();
		self::assertSame(Http::STATUS_OK, $resp->getStatus());
	}

	public function testShellTokenRendersOk(): void
	{
		$c = new PortalPageController('nachweischeck', $this->createMock(IRequest::class));
		$resp = $c->shellToken('sometoken123');
		self::assertSame(Http::STATUS_OK, $resp->getStatus());
	}
}
