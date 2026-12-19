// @ts-check
/**
 * Pixel-leg proof for the two DEVIATED matrix rows (IMPLEMENTATION-MATRIX
 * planung-lifecycle-2026-12-09, independent review 2026-12-10):
 *
 *   FM-09 shell  — the /portal guest surface must actually RENDER in a
 *                  browser (curl proved HTTP 200 + asset tags only).
 *   FM-10        — the "Hinweise" details.nw-details callout must render
 *                  danger at blockers and stay absent when empty; the
 *                  planning gate note + disabled page actions must render
 *                  on draft|submitted projects; nav order per slide 3.
 *
 * Screenshots land next to the matrix artifacts as craft evidence.
 * Seeding goes through the real session-bound API (nwApi) — honest data.
 *
 * Run (from the app dir): npx playwright test e2e/atlas-planung-pixel.spec.js
 */
const { test, expect, devices } = require('@playwright/test');
const fs = require('fs');
const path = require('path');
const { BASE, APP, loginAs, nwApi } = require('./helpers/auth-guard');

const MANIFEST = JSON.parse(fs.readFileSync(path.join(__dirname, 'screenshot-matrix.json'), 'utf8'));
const OUT = path.resolve(__dirname, '../../../../.cursor/atlas-farm-v3/artifacts/nachweischeck', MANIFEST.outDir);


function parseChannel(token, numberScale) {
	const m = String(token).trim().match(/^([+-]?(?:\d+(?:\.\d*)?|\.\d+)(?:e[+-]?\d+)?)(%)?$/i);
	if (!m) return Number.NaN;
	const n = Number.parseFloat(m[1]);
	return m[2] ? (n * 255) / 100 : n * numberScale;
}

function rgbChannels(value) {
	const input = String(value).trim();
	const colorMatch = input.match(/^color\(\s*srgb\s+([^)]*)\)$/i);
	if (colorMatch) {
		const parts = colorMatch[1].split('/')[0].trim().split(/\s+/).slice(0, 3)
			.map((x) => parseChannel(x, 255));
		return parts.length === 3 && parts.every((x) => Number.isFinite(x)) ? parts : null;
	}
	const rgbMatch = input.match(/^rgba?\(\s*([^)]*)\)$/i);
	if (!rgbMatch) return null;
	const body = rgbMatch[1].trim();
	const commaSyntax = body.includes(',');
	const channelSource = commaSyntax ? body : body.split('/')[0];
	const parts = (commaSyntax ? channelSource.split(',') : channelSource.trim().split(/\s+/))
		.slice(0, 3)
		.map((x) => parseChannel(x, 1));
	return parts.length === 3 && parts.every((x) => Number.isFinite(x)) ? parts : null;
}

function relativeLuminance(rgb) {
	const linear = rgb.map((v) => {
		const c = v / 255;
		return c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4;
	});
	return 0.2126 * linear[0] + 0.7152 * linear[1] + 0.0722 * linear[2];
}

function contrastRatio(fgValue, bgValue) {
	const fg = rgbChannels(fgValue);
	const bg = rgbChannels(bgValue);
	if (!fg || !bg) return 0;
	const a = relativeLuminance(fg);
	const b = relativeLuminance(bg);
	return (Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05);
}

async function shot(page, name) {
	fs.mkdirSync(OUT, { recursive: true });
	const file = path.join(OUT, name);
	await page.screenshot({ path: file, fullPage: false });
	expect(fs.statSync(file).size, `${name} implausibly small — blank/error frame`).toBeGreaterThan(4096);
}

/** Seed a project through the real API; returns the new project id. */
async function seedProject(page, name) {
	const res = await nwApi(page, 'POST', '/projects', {
		name,
		funder_name: 'BMBF',
		funder_ref: 'PIXEL-1',
		bew_start: '2026-01-01',
		bew_end: '2027-06-30',
		template_key: 'anbest-p',
		financing_mode: 'ausgaben',
	});
	const pid = res.json && res.json.data && res.json.data.id;
	expect(pid, `seed project '${name}' failed: ${JSON.stringify(res.json)}`).toBeTruthy();
	return pid;
}

async function activatePlan(page, pid) {
	const vers = await nwApi(page, 'GET', `/projects/${pid}/finplan/versions`);
	const vid = vers.json && vers.json.data && vers.json.data[0] && vers.json.data[0].id;
	expect(vid, 'seed: no finplan version').toBeTruthy();
	const act = await nwApi(page, 'POST', `/projects/${pid}/finplan/versions/${vid}/activate`, { base_version: 0 });
	expect(act.status, `plan activate: ${JSON.stringify(act.json)}`).toBe(200);
}

test.describe('Planung pixel legs (FM-09 shell / FM-10)', () => {
	test.describe.configure({ mode: 'serial' });
	test.setTimeout(120_000);

	test('FM-09: portal guest shell renders', async ({ browser }) => {
		// No login at all — the portal is the unauthenticated partner surface.
		const ctx = await browser.newContext({ ...devices['Desktop Chrome'] });
		const page = await ctx.newPage();
		try {
			const resp = await page.goto(`${BASE}${APP}/portal`, { waitUntil: 'domcontentloaded' });
			expect(resp && resp.status(), 'portal shell must answer 200').toBe(200);
			await expect(page.locator('.nw-portal')).toBeVisible();
			// portal.js must actually run: it mounts the OTP request form into
			// #nw-portal-view — a static-template regression (the arg#4 500)
			// or an asset-loading failure leaves this empty.
			await expect(page.locator('#nw-portal-view .nw-portal__form')).toBeVisible({ timeout: 30_000 });
			await shot(page, 'nw-pixel-portal-shell-desktop.png');

			// Negative path render proof: the error notice must use strong semantic
			// ink on a background-mixed tint, not the pale --color-error fill token.
			await page.locator('#nw-portal-email').fill(`atlas-portal-${Date.now()}-${Math.random().toString(16).slice(2)}@example.invalid`);
			await page.locator('#nw-portal-view button[type="submit"]').click();
			await expect(page.locator('#nw-portal-code')).toBeVisible({ timeout: 30_000 });
			await page.locator('#nw-portal-code').fill('000000');
			await page.locator('#nw-portal-view button[type="submit"]').click();
			const error = page.locator('.nw-portal__error').first();
			await expect(error).toBeVisible({ timeout: 30_000 });
			const painted = await error.evaluate((node) => {
				const cs = window.getComputedStyle(node);
				return { color: cs.color, background: cs.backgroundColor };
			});
			const ratio = contrastRatio(painted.color, painted.background);
			fs.mkdirSync(OUT, { recursive: true });
			fs.writeFileSync(path.join(OUT, 'nw-pixel-portal-error-contrast.json'), `${JSON.stringify({
				surface: 'portal-error',
				foreground: painted.color,
				background: painted.background,
				ratio,
				threshold: 4.5,
				pass: ratio >= 4.5,
			}, null, 2)}\n`);
			expect(
				ratio,
				`portal error contrast too low: ${JSON.stringify(painted)}`,
			).toBeGreaterThanOrEqual(4.5);
		} finally {
			await ctx.close().catch(() => {});
		}
	});

	test('FM-10: Hinweise callout — danger at blockers', async ({ browser }) => {
		const ctx = await browser.newContext({ ...devices['Desktop Chrome'] });
		const page = await ctx.newPage();
		try {
			await loginAs(page, 'admin');
			// Draft project whose plan is NOT activated → no_active_plan blocker.
			const pid = await seedProject(page, 'Pixel Danger');
			const ready = page.waitForResponse('**/api/v1/projects/*/readiness');
			await page.goto(`${BASE}${APP}/?project=${pid}&view=dashboard`, { waitUntil: 'domcontentloaded' });
			await ready;
			const callout = page.locator('details.nw-details.nw-callout');
			await expect(callout).toBeVisible({ timeout: 30_000 });
			await expect(callout).toHaveClass(/nw-callout--danger/);
			await expect(callout.locator('.nw-details__summary')).toHaveText(/Hinweise|Hints|Notes/);
			await shot(page, 'nw-pixel-hinweise-danger-desktop.png');
		} finally {
			await ctx.close().catch(() => {});
		}
	});

	test('FM-10: Hinweise callout — hidden when nothing is open', async ({ browser }) => {
		const ctx = await browser.newContext({ ...devices['Desktop Chrome'] });
		const page = await ctx.newPage();
		try {
			await loginAs(page, 'admin');
			// Draft project, plan activated, no APs/receipts/timesheets → the
			// checklist is empty and the details element must not render.
			const pid = await seedProject(page, 'Pixel Clean');
			await activatePlan(page, pid);
			const ready = page.waitForResponse('**/api/v1/projects/*/readiness');
			await page.goto(`${BASE}${APP}/?project=${pid}&view=dashboard`, { waitUntil: 'domcontentloaded' });
			const resp = await ready;
			const body = await resp.json();
			expect(body.checks || [], `expected empty checklist, got ${JSON.stringify(body.checks)}`).toEqual([]);
			await page.waitForSelector('#nw-main .nw-card, .nw-stat-strip', { timeout: 45_000 });
			await expect(page.locator('details.nw-details.nw-callout')).toHaveCount(0);
			await shot(page, 'nw-pixel-hinweise-empty-desktop.png');
		} finally {
			await ctx.close().catch(() => {});
		}
	});

	test('FM-10: planning gate — actions disabled, not hidden; note explains', async ({ browser }) => {
		const ctx = await browser.newContext({ ...devices['Desktop Chrome'] });
		const page = await ctx.newPage();
		try {
			await loginAs(page, 'admin');
			const pid = await seedProject(page, 'Pixel Gated');
			await page.goto(`${BASE}${APP}/?project=${pid}&view=time`, { waitUntil: 'domcontentloaded' });
			// Gate note explains why booking is unavailable before Umsetzung.
			const note = page.locator('#nw-main .nw-callout--info');
			await expect(note).toBeVisible({ timeout: 45_000 });
			// Page actions render disabled — never hidden.
			const disabled = page.locator('#nw-page-actions [disabled][aria-disabled="true"]');
			await expect(disabled.first()).toBeVisible();
			await shot(page, 'nw-pixel-planning-gate-desktop.png');
		} finally {
			await ctx.close().catch(() => {});
		}
	});

	test('FM-10: nav order per slide 3', async ({ browser }) => {
		const ctx = await browser.newContext({ ...devices['Desktop Chrome'] });
		const page = await ctx.newPage();
		try {
			await loginAs(page, 'admin');
			const pid = await seedProject(page, 'Pixel Nav');
			await page.goto(`${BASE}${APP}/?project=${pid}&view=dashboard`, { waitUntil: 'domcontentloaded' });
			await page.waitForSelector('#app-navigation .nw-nav__link', { timeout: 45_000 });
			const hrefs = await page.locator('#app-navigation .nw-nav__link').evaluateAll(
				(els) => els.map((a) => new URL(a.getAttribute('href'), location.href).searchParams.get('view')),
			);
			expect(hrefs.slice(0, 10)).toEqual([
				'dashboard', 'description', 'finplan', 'workpackages', 'reports',
				'time', 'receipts', 'deadlines', 'nachweis', 'deviations',
			]);
		} finally {
			await ctx.close().catch(() => {});
		}
	});
});
