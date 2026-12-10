<?php

declare(strict_types=1);

/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Partner portal shell (FM-09, §5a guest surface): a minimal
 * chrome-free page. `/portal/{token}` carries the session (or magic)
 * token; the bare `/portal` is the login entry the invite mail links
 * to. Rendering never consumes a magic token (AF-01) — consumption
 * happens only via the shell's explicit POST.
 */

namespace OCA\NachweisCheck\Controller;

use OCA\NachweisCheck\AppInfo\Application;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\Template\PublicTemplateResponse;
use OCP\IRequest;

class PortalPageController extends Controller
{
	public function __construct(string $appName, IRequest $request)
	{
		parent::__construct($appName, $request);
	}

	#[PublicPage]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function shell(): PublicTemplateResponse
	{
		return $this->render('');
	}

	#[PublicPage]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function shellToken(string $token): PublicTemplateResponse
	{
		return $this->render($token);
	}

	private function render(string $token): PublicTemplateResponse
	{
		// Assets are registered by templates/portal.php at render time —
		// keeping this method container-free makes the regression test for
		// the arg#4 'guest' TypeError constructible host-side.
		// PublicTemplateResponse arg#4 is $status (int); renderAs is fixed
		// to 'public' internally — passing 'guest' there fatals (live-caught).
		return new PublicTemplateResponse(Application::APP_ID, 'portal', ['token' => $token]);
	}
}
