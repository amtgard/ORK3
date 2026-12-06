/**
 * API v2 documentation explorer and the v1 reference / migration pages (H-11).
 *
 * The explorer is RapiDoc inside a shadow root (Playwright's CSS engine pierces it). The local docker
 * nginx has no /api/v2 location, so Try-it's call to <origin>/api/v2/ping is re-pointed, in the browser,
 * at the worktree's own front controller (dev-only `_path` parameter); the spec and the page are untouched.
 *
 *   ORK3_E2E_BASE_URL=http://127.0.0.1:19082/orkui/ playwright test tests/e2e/api-docs.spec.ts --workers=1
 */
import { test, expect, type Page } from '@playwright/test';
import { cleanupAccounts, createAccount, dismissWhatsNew, leftovers, login, setTheme, trackThirdParty, type TestAccount } from './lib/api-fixtures';

test.describe.configure({ mode: 'serial' });

let player: TestAccount;
let page: Page;
const DOCS = './index.php?Route=ApiDocs';

test.beforeAll(async ({ browser, baseURL }) => {
  player = createAccount('docs'); // a plain player: the docs need a login, not admin rights
  page = await (await browser.newContext()).newPage();
  await login(page, player);
  void baseURL;
});

test.afterAll(async () => {
  await page?.context().close();
  cleanupAccounts();
  expect(leftovers([player.id])).toBe(0);
});

async function openExplorer(p: Page): Promise<void> {
  await p.goto(DOCS);
  await dismissWhatsNew(p);
  await expect(p.locator('rapi-doc .nav-bar-tag').first()).toBeVisible({ timeout: 60_000 });
}

test('logged out: the explorer page, its spec and the Resources link', async ({ browser }) => {
  const ctx = await browser.newContext();
  const p = await ctx.newPage();
  await p.goto(DOCS);
  await expect(p.locator('#lg-form')).toBeVisible();
  const spec = await p.request.get('./index.php?Route=ApiDocs/spec', { maxRedirects: 0 });
  expect(spec.status()).toBe(302);
  expect(spec.headers()['location'] ?? '').toContain('Login');
  for (const route of ['ApiDocs/legacy', 'ApiDocs/migration']) {
    const r = await p.request.get('./index.php?Route=' + route, { maxRedirects: 0 });
    expect(r.status()).toBe(302);
  }
  // A public page: the Resources dropdown has the usual links but not the API documentation.
  await p.goto('./index.php');
  await p.locator('#nav-resources-wrap > button').click();
  await expect(p.locator('#nav-resources-wrap .nav-dropdown-menu a', { hasText: 'Amtgard Wiki' })).toBeVisible();
  await expect(p.locator('#nav-resources-wrap a[href*="ApiDocs"]')).toHaveCount(0);
  await ctx.close();
});

test('logged in: the Resources dropdown links to the API documentation', async () => {
  await page.goto('./index.php');
  await dismissWhatsNew(page);
  await page.locator('#nav-resources-wrap > button').click();
  const link = page.locator('#nav-resources-wrap a[href*="ApiDocs"]');
  await expect(link).toBeVisible();
  await expect(link).toContainText('API documentation');
  await link.click();
  await expect(page).toHaveURL(/Route=ApiDocs/);
  await expect(page.locator('rapi-doc')).toBeAttached();
});

for (const theme of ['light', 'dark'] as const) {
  test(`explorer loads and lists every tag (${theme})`, async () => {
    await openExplorer(page);
    await setTheme(page, theme);
    const spec = await (await page.request.get('./index.php?Route=ApiDocs/spec')).json();
    expect(Object.keys(spec.paths).length).toBeGreaterThan(300);
    const tags = (await page.locator('rapi-doc .nav-bar-tag').allTextContents()).map((t) => t.trim());
    const used = new Set<string>();
    for (const item of Object.values<any>(spec.paths)) for (const op of Object.values<any>(item)) for (const t of op?.tags ?? []) used.add(t);
    const expected = (spec.tags as { name: string }[]).map((t) => t.name).filter((n) => used.has(n));
    expect(tags.length).toBe(expected.length);
    for (const name of expected) expect(tags, `tag ${name}`).toContain(name);
    // The theme reached the explorer: it follows the page's data-theme.
    await expect(page.locator('rapi-doc')).toHaveAttribute('color-scheme', theme);
    const bg = await page.evaluate(() => (document.querySelector('rapi-doc') as HTMLElement).style.getPropertyValue('--background').trim());
    expect(bg).not.toBe('');
    const rendered = await page.evaluate(() => getComputedStyle(document.querySelector('rapi-doc') as HTMLElement).getPropertyValue('--background').trim());
    expect(rendered).toBe(bg);
    // Dark mode paints a dark surface behind the explorer.
    const lum = await page.evaluate(() => {
      const el = document.querySelector('.ad-frame') as HTMLElement;
      const m = getComputedStyle(el).backgroundColor.match(/\d+/g)!.map(Number);
      return (m[0] + m[1] + m[2]) / 3;
    });
    if (theme === 'dark') expect(lum).toBeLessThan(90);
    else expect(lum).toBeGreaterThan(200);
    await expect(page.locator('.ad-banner')).toContainText('Try it runs against live data');
  });
}

test('Try it on a public route succeeds', async () => {
  await page.route('**/api/v2/ping', (r) =>
    r.continue({ url: new URL('../orkservice/Api/index.php?_path=/v2/ping', page.url()).toString() }),
  );
  await openExplorer(page);
  await setTheme(page, 'light');
  await page.locator('rapi-doc #link-api-and-sessions--ping').click();
  const op = page.locator('rapi-doc #api-and-sessions--ping');
  await expect(op).toBeVisible();
  // In this RapiDoc build the TRY button sends the request (allow-try, no separate execute step).
  const asked: string[] = [];
  page.on('request', (r) => { if (r.url().includes('/api/v2/ping')) asked.push(r.url()); });
  const call = page.waitForResponse((r) => r.url().includes('/v2/ping'));
  await op.locator('button:has-text("TRY")').first().click();
  const res = await call;
  expect(res.status()).toBe(200);
  // Try-it goes to the origin serving the page, never the production server listed in the spec.
  expect(asked).toEqual([new URL('/api/v2/ping', page.url()).toString()]);
  await expect(op.locator('button:has-text("CLEAR RESPONSE")')).toBeVisible();
  await expect(op).toContainText('"status"');
  await expect(op).toContainText('"ok"');
  await page.unroute('**/api/v2/ping');
});

test('the v1 reference page renders', async () => {
  await page.goto('./index.php?Route=ApiDocs/legacy');
  await dismissWhatsNew(page);
  await expect(page.locator('h1.cp-hero-title')).toContainText('v1');
  await expect(page.locator('.ad-dep').first()).toContainText('deprecated');
  await expect(page.locator('#ad-toc-list li').first()).toBeVisible();
  await expect(page.locator('h2#v1-methods')).toBeVisible();
  await expect(page.locator('#ad-methods tbody tr').first()).toBeVisible();
  expect(await page.locator('#ad-methods tbody tr').count()).toBeGreaterThan(5);
  await expect(page.locator('body')).not.toContainText('Fatal error');
  await expect(page.locator('.ad-doc-root h2:has-text("Methods")')).toHaveCount(1); // no duplicate headings (H-12)
});

test('the migration guide renders with the full mapping', async () => {
  await page.goto('./index.php?Route=ApiDocs/migration');
  await expect(page.locator('h1.cp-hero-title')).toContainText('Migrating from v1 to v2');
  await expect(page.locator('h2#full-mapping')).toBeVisible();
  await expect(page.locator('.ad-doc-root table tbody tr').first()).toBeVisible();
  expect(await page.locator('.ad-doc-root table tbody tr').count()).toBeGreaterThan(20);
  await expect(page.locator('body')).not.toContainText('Fatal error');
});

test('no third-party script or data request on the explorer or the guides', async () => {
  const tab = await page.context().newPage();
  const third = trackThirdParty(tab);
  for (const route of ['ApiDocs', 'ApiDocs/legacy', 'ApiDocs/migration']) {
    await tab.goto('./index.php?Route=' + route);
    await tab.waitForLoadState('networkidle');
  }
  await tab.close();
  expect(third.external, third.external.join('\n')).toEqual([]);
});
