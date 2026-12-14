/**
 * Battle game library, phase 1 (write and keep), end to end. Local docker mirror only.
 *
 * Accounts (local password "password"): Dex_FF owns the games; Emily_BH is a second player who must not
 * see them. Never sign in as admin here.
 *
 * Run:  npm run test:e2e:battlegames
 * Every test deletes the games it makes (through the UI where it can, else the JSON endpoint).
 */
import { test, expect, Browser, BrowserContext, Page } from '@playwright/test';
import * as fs from 'fs';
import * as path from 'path';

test.describe.configure({ mode: 'serial' });
test.setTimeout(120_000);

const SHOTS = process.env.ORK3_E2E_SHOTS || path.join(__dirname, '..', '..', 'tmp-shots');
fs.mkdirSync(SHOTS, { recursive: true });

const STAMP = new Date().toISOString().slice(5, 19).replace(/[-T:]/g, '');
const PASS = 'password';
const DEX = { u: 'Dex_FF' };
const EMILY = { u: 'Emily_BH' };

let browserRef: Browser;
let dex: { ctx: BrowserContext; page: Page };
let emily: { ctx: BrowserContext; page: Page };
const made: number[] = [];

async function loginAs(browser: Browser, who: { u: string }, viewport = { width: 1280, height: 900 }) {
  const ctx = await browser.newContext({ viewport });
  const page = await ctx.newPage();
  await page.goto('./index.php?Route=Login');
  await page.fill('input[name="username"]', who.u);
  await page.fill('input[name="password"]', PASS);
  await page.click('button[type="submit"], input[type="submit"]');
  await page.waitForURL(/Route=Player\/profile\/\d+/, { timeout: 20_000 });
  await dismissWhatsNew(page);
  return { ctx, page };
}

/** The What's New modal sits over every page until the account dismisses it. */
async function dismissWhatsNew(page: Page) {
  const overlay = page.locator('#wn-overlay.wn-open');
  if (await overlay.count()) {
    const done = page.waitForResponse((r) => r.url().includes('WnAjax/dismiss'), { timeout: 10_000 }).catch(() => null);
    await page.evaluate(() => { const w = window as any; if (typeof w.wnDismiss === 'function') { w.wnDismiss(); } });
    await done;
    await expect(overlay).toHaveCount(0);
  }
}

/** Save and wait for the "Saved" status; returns the game id from the address bar once created. */
async function save(page: Page): Promise<number> {
  await page.click('#bgl-save');
  await expect(page.locator('#bgl-status')).toHaveText('Saved', { timeout: 15_000 });
  const m = page.url().match(/BattleGame\/edit\/(\d+)/);
  expect(m).not.toBeNull();
  return parseInt(m![1], 10);
}

async function newGame(page: Page, title: string) {
  await page.goto('./index.php?Route=BattleGame/create');
  await expect(page.locator('#bgl-form')).toBeVisible();
  await page.fill('#bgl-f-title', title);
}

/** Delete through the endpoint with the page's own token (cleanup that must not depend on the UI under test). */
async function deleteViaApi(page: Page, id: number) {
  await page.goto('./index.php?Route=BattleGame/game/' + id);
  await page.evaluate(async (gid) => {
    const cfg = (window as any).BglConfig;
    const fd = new FormData();
    fd.append('id', String(gid));
    await fetch(cfg.uir + 'BattleGameAjax/delete', { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-CSRF-Token': cfg.csrf } });
  }, id);
}

test.beforeAll(async ({ browser }) => {
  browserRef = browser;
  dex = await loginAs(browser, DEX);
  emily = await loginAs(browser, EMILY);
});

test.afterAll(async () => {
  for (const id of made) {
    try { await deleteViaApi(dex.page, id); } catch (e) { /* already gone */ }
  }
  await dex?.ctx.close();
  await emily?.ctx.close();
});

test('the library opens from the user menu', async () => {
  const p = dex.page;
  // loginAs leaves the page on the player's profile, where the user menu lives.
  await p.click('.nav-avatar-btn');
  await p.click('.nav-dropdown-menu a:has-text("Battle Games")');
  await expect(p).toHaveURL(/Route=BattleGame\/index/);
  await expect(p.locator('h1')).toContainText('Battle Game Library');
});

test('a draft saves with a title alone and reopens', async () => {
  const p = dex.page;
  const title = `E2E Draft ${STAMP}`;
  await newGame(p, title);
  const id = await save(p);
  made.push(id);
  await p.goto('./index.php?Route=BattleGame/edit/' + id);
  await expect(p.locator('#bgl-f-title')).toHaveValue(title);
  await p.goto('./index.php?Route=BattleGame/index');
  await expect(p.locator('.bgl-card', { hasText: title })).toBeVisible();
});

test('an objective shows its own parameters, which survive a reload and show in the summary', async () => {
  const p = dex.page;
  const title = `E2E Flag ${STAMP}`;
  await newGame(p, title);
  await p.click('[data-list=objectives] .bgl-add');
  await p.selectOption('#bgl-objectives0-type', 'capture_flag');
  await expect(p.locator('label', { hasText: 'Captures to win' })).toBeVisible();
  await p.fill('#bgl-o0-captures_to_win', '3');
  await expect(p.locator('#bgl-summary-strip')).toContainText('(3 to win)');
  const id = await save(p);
  made.push(id);
  await p.reload();
  await expect(p.locator('#bgl-o0-captures_to_win')).toHaveValue('3');
  await expect(p.locator('#bgl-summary-strip')).toContainText('(3 to win)');
});

test('script in a title and in Markdown is saved and rendered inert', async () => {
  const p = dex.page;
  const title = `E2E XSS ${STAMP} <script>window.__x=1</script>`;
  await newGame(p, title);
  await p.fill('#bgl-f-rules_md', 'Hello\n\n<img src=x onerror="window.__y=1">\n\n[bad](javascript:window.__y=2)');
  const id = await save(p);
  made.push(id);
  await p.goto('./index.php?Route=BattleGame/game/' + id);
  await expect(p.locator('.bgl-title')).toContainText('<script>');
  await expect(p.locator('.bgl-md[data-md=rules]')).toContainText('Hello');
  expect(await p.evaluate(() => (window as any).__x)).toBeUndefined();
  expect(await p.evaluate(() => (window as any).__y)).toBeUndefined();
  await expect(p.locator('.bgl-md img')).toHaveCount(0);
  await expect(p.locator('.bgl-md a[href^="javascript"]')).toHaveCount(0);
});

test('another player sees "Battle game not found." for a private game', async () => {
  const p = dex.page;
  await newGame(p, `E2E Private ${STAMP}`);
  const id = await save(p);
  made.push(id);
  await emily.page.goto('./index.php?Route=BattleGame/game/' + id);
  await expect(emily.page.locator('.bgl-error')).toHaveText('Battle game not found.');
  await emily.page.goto('./index.php?Route=BattleGame/game/999999999');
  await expect(emily.page.locator('.bgl-error')).toHaveText('Battle game not found.');
  await emily.page.goto('./index.php?Route=BattleGame/edit/' + id);
  await expect(emily.page.locator('.bgl-error')).toHaveText('Battle game not found.');
});

test('delete asks through the themed dialog and removes the game from Mine', async () => {
  const p = dex.page;
  const title = `E2E Delete ${STAMP}`;
  await newGame(p, title);
  const id = await save(p);
  made.push(id);
  await p.goto('./index.php?Route=BattleGame/game/' + id);
  await p.click('#bgl-delete');
  await expect(p.locator('.ork-dialog')).toBeVisible();
  await p.click('.ork-dialog-ok');
  await expect(p).toHaveURL(/Route=BattleGame\/index/);
  await expect(p.locator('.bgl-card', { hasText: title })).toHaveCount(0);
});

test('a 390px viewport does not scroll sideways on the form or the game page', async () => {
  const { ctx, page } = await loginAs(browserRef, DEX, { width: 390, height: 844 });
  try {
    await newGame(page, `E2E Narrow ${STAMP}`);
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(390);
    const id = await save(page);
    made.push(id);
    await page.goto('./index.php?Route=BattleGame/game/' + id);
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(390);
    await page.screenshot({ path: path.join(SHOTS, 'battlegame-390.png') });
  } finally {
    await ctx.close();
  }
});

test('the dark theme renders the form', async () => {
  const p = dex.page;
  await p.goto('./index.php?Route=BattleGame/create');
  await p.evaluate(() => { document.documentElement.setAttribute('data-theme', 'dark'); });
  await expect(p.locator('#bgl-form')).toBeVisible();
  await p.screenshot({ path: path.join(SHOTS, 'battlegame-dark.png') });
  await p.evaluate(() => { document.documentElement.removeAttribute('data-theme'); });
});
