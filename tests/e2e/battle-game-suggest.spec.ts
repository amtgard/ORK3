/**
 * Battle game suggestions on the park attendance page (phase 8). Local docker mirror only.
 *
 * Needs a park to look at: ORK3_E2E_PARK (default 1). The page is public, so no login is needed for the panel
 * itself; "We played this" appears only for people who can sign players in, so it is checked only when
 * ORK3_E2E_USERNAME / ORK3_E2E_PASSWORD name such a person.
 *
 * Run:  npm run test:e2e:battlesuggest
 * The tests write nothing: they only open the panel, and the logging test undoes what it logs.
 */
import { test, expect, Page } from '@playwright/test';

const PARK = process.env.ORK3_E2E_PARK || '1';

async function appReachable(baseURL: string): Promise<boolean> {
  try {
    const res = await fetch(baseURL, { method: 'HEAD' });
    return res.ok || res.status === 302 || res.status === 405;
  } catch {
    return false;
  }
}

test.beforeEach(async ({ baseURL }, testInfo) => {
  if (!baseURL || !(await appReachable(baseURL))) {
    testInfo.skip(true, 'ORK3 app not reachable: start the docker compose php8 stack');
  }
});

function suggestCalls(page: Page): string[] {
  const calls: string[] = [];
  page.on('request', (r) => {
    if (r.url().includes('BattleGameAjax/suggest')) calls.push(r.url());
  });
  return calls;
}

test('the panel is closed and quiet until it is opened', async ({ page }) => {
  const calls = suggestCalls(page);
  await page.goto(`./index.php?Route=Attendance/park/${PARK}`);
  const panel = page.locator('details#bgl-suggest');
  await expect(panel).toHaveCount(1);
  await expect(panel).not.toHaveAttribute('open', '');
  await page.waitForLoadState('networkidle');
  expect(calls).toHaveLength(0);
  await expect(page.locator('script[src*="battlegame-suggest.js"]')).toHaveCount(0);
});

test('opening the panel asks once and shows an answer', async ({ page }) => {
  const calls = suggestCalls(page);
  await page.goto(`./index.php?Route=Attendance/park/${PARK}`);
  await page.locator('details#bgl-suggest > summary').click();
  await expect(page.locator('#bgl-suggest-n')).toBeVisible({ timeout: 15_000 });
  await expect(page.locator('.bgl-suggest-status')).not.toHaveText('Looking for games...', { timeout: 15_000 });
  expect(calls.length).toBeGreaterThanOrEqual(1);
  expect(calls.length).toBeLessThanOrEqual(2);
});

test('typing a headcount overrides the sign-in count and is remembered', async ({ page }) => {
  await page.goto(`./index.php?Route=Attendance/park/${PARK}`);
  await page.locator('details#bgl-suggest > summary').click();
  const n = page.locator('#bgl-suggest-n');
  await expect(n).toBeVisible({ timeout: 15_000 });
  const wait = page.waitForRequest((r) => r.url().includes('BattleGameAjax/suggest') && (r.postData() || '').includes('name="n"'), { timeout: 15_000 });
  await n.fill('14');
  await wait;
  await expect(page.locator('.bgl-suggest-signed')).toContainText('you set 14');
  await page.reload();
  await page.locator('details#bgl-suggest > summary').click();
  await expect(page.locator('#bgl-suggest-n')).toHaveValue('14', { timeout: 15_000 });
  await page.locator('.bgl-suggest-count .bgl-btn', { hasText: 'Use the sign-in count' }).click();
  await expect(page.locator('.bgl-suggest-signed')).not.toContainText('you set');
});

test('the answer names no player', async ({ page }) => {
  const bodies: string[] = [];
  page.on('response', async (r) => {
    if (r.url().includes('BattleGameAjax/suggest')) bodies.push(await r.text());
  });
  await page.goto(`./index.php?Route=Attendance/park/${PARK}`);
  await page.locator('details#bgl-suggest > summary').click();
  await expect(page.locator('.bgl-suggest-status')).not.toHaveText('Looking for games...', { timeout: 15_000 });
  expect(bodies.length).toBeGreaterThan(0);
  for (const b of bodies) {
    expect(b).not.toMatch(/mundane_id|attendance_id/);
  }
});

test.describe('people who can sign players in', () => {
  test.beforeEach(async ({ page }, testInfo) => {
    const user = process.env.ORK3_E2E_USERNAME;
    const pass = process.env.ORK3_E2E_PASSWORD;
    if (!user || !pass) {
      testInfo.skip(true, 'Set ORK3_E2E_USERNAME and ORK3_E2E_PASSWORD (a park officer) for the logging flow');
    }
    await page.goto('./index.php?Route=Login');
    await page.fill('input[name="username"]', user!);
    await page.fill('input[name="password"]', pass!);
    await page.click('button[type="submit"], input[type="submit"]');
    await page.waitForURL(/Player\/profile/, { timeout: 30_000 });
  });

  test('"We played this" logs and can be undone', async ({ page }, testInfo) => {
    await page.goto(`./index.php?Route=Attendance/park/${PARK}`);
    await page.locator('details#bgl-suggest > summary').click();
    await expect(page.locator('.bgl-suggest-status')).not.toHaveText('Looking for games...', { timeout: 15_000 });
    const n = page.locator('#bgl-suggest-n');
    await n.fill('10');
    await expect(page.locator('.bgl-suggest-signed')).toContainText('you set 10', { timeout: 15_000 });
    const first = page.getByRole('button', { name: 'We played this' }).first();
    if ((await first.count()) === 0) {
      testInfo.skip(true, 'No games to log (or this account cannot sign players in at the park)');
    }
    await first.click();
    await expect(page.locator('.bgl-suggest-done').first()).toHaveText('Logged for today.', { timeout: 15_000 });
    await page.getByRole('button', { name: 'Undo' }).first().click();
    await expect(page.locator('.bgl-suggest-done')).toHaveCount(0, { timeout: 15_000 });
  });
});
