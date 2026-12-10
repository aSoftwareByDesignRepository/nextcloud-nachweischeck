<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
/** @var array $_ */
/** @var \OCP\IL10N $l */
$token = (string)($_['token'] ?? '');
// Partner portal guest shell (FM-09, §5a): no Nextcloud chrome, one
// teacher line, one primary action per screen. All views render via
// js/portal.js into #nw-portal-view; the token arrives via the path.
?>
<div class="nw-portal" data-token="<?php p($token) ?>">
	<main class="nw-portal__card" id="nw-portal-main">
		<h1 class="nw-portal__title"><?php p($l->t('Partner portal')) ?></h1>
		<p class="nw-portal__teacher"><?php p($l->t('Your project at a glance — submit reports and documents for the lead team.')) ?></p>
		<div id="nw-portal-view" aria-live="polite"></div>
		<noscript>
			<p class="nw-portal__error"><?php p($l->t('This portal needs JavaScript. Please enable it to sign in.')) ?></p>
		</noscript>
	</main>
</div>
