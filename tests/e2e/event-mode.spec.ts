/**
 * Event Mode phone-viewport flows (docs/event-mode/BUILD_PLAN.md T9).
 *
 * Needs the docker stack plus a seeded, RUNNING event (starts today, ends later today
 * or after), because there is no stable event fixture in the repo:
 *   ORK3_E2E_USERNAME / ORK3_E2E_PASSWORD   a player who can RSVP
 *   ORK3_E2E_EVM_EVENT_ID / ORK3_E2E_EVM_DETAIL_ID   the running occurrence
 * Every test skips (never fails) when any of those is missing.
 * Screenshots (light + dark, Today + Agenda) land in test-results/event-mode/.
 */
import { test, expect, type Page } from '@playwright/test';

const user = process.env.ORK3_E2E_USERNAME;
const pass = process.env.ORK3_E2E_PASSWORD;
const eventId = process.env.ORK3_E2E_EVM_EVENT_ID;
const detailId = process.env.ORK3_E2E_EVM_DETAIL_ID;
const modeRoute = `./index.php?Route=EventMode/index/${eventId}/${detailId}`;

test.use({ viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true });

async function appReachable(baseURL: string): Promise<boolean> {
  try {
    const res = await fetch(baseURL, { method: 'HEAD' });
    return res.ok || res.status === 302 || res.status === 405;
  } catch {
    return false;
  }
}

async function login(page: Page) {
  await page.goto('./index.php?Route=Login');
  await page.fill('input[name="username"]', user!);
  await page.fill('input[name="password"]', pass!);
  await page.click('button[type="submit"], input[type="submit"]');
  await page.waitForLoadState('networkidle');
}

test.beforeEach(async ({ baseURL }, testInfo) => {
  if (!baseURL || !(await appReachable(baseURL))) {
    testInfo.skip(true, 'ORK3 app not reachable — start docker compose php8 stack');
  }
  if (!user || !pass || !eventId || !detailId) {
    testInfo.skip(true, 'Set ORK3_E2E_USERNAME/PASSWORD and ORK3_E2E_EVM_EVENT_ID/DETAIL_ID (running event)');
  }
});

test('logged-out visit shows the preview card, not the app', async ({ page }) => {
  await page.goto(modeRoute);
  await expect(page.locator('#evm-main')).toHaveCount(0);
  await expect(page.locator('body')).toContainText(/log ?in|sign ?in/i);
});

test.describe('signed-in Event Mode', () => {
  test.beforeEach(async ({ page }) => {
    await login(page);
  });

  test('prompt appears for a going event, opens Event Mode, dismiss sticks', async ({ page }) => {
    // RSVP Going through Event Mode itself, then look for the prompt on another page.
    await page.goto(modeRoute);
    await page.locator('.evm-rsvp-opt').first().click();
    await page.goto('./index.php?Route=Player/profile');
    const prompt = page.locator('#evm-prompt');
    await expect(prompt).toBeVisible();
    await expect(prompt).toContainText(/It.s time for/);
    await prompt.locator('.evm-prompt-link').click();
    await expect(page.locator('#evm-main')).toBeVisible();

    await page.goBack();
    await page.locator('#evm-prompt .evm-prompt-close').click();
    await expect(page.locator('#evm-prompt')).toBeHidden();
    await page.goto('./index.php?Route=Player/profile');
    await expect(page.locator('#evm-prompt')).toBeHidden();
  });

  test('every tab renders and aria-current follows', async ({ page }) => {
    await page.goto(modeRoute);
    await expect(page.locator('.evm-tab[aria-current="page"]')).toHaveAttribute('href', '#today');
    for (const tab of ['agenda', 'feast', 'people', 'info', 'today']) {
      await page.locator(`.evm-tab[href="#${tab}"]`).click();
      await expect(page.locator('.evm-tab[aria-current="page"]')).toHaveAttribute('href', `#${tab}`);
      await expect(page.locator(`.evm-body-${tab}`)).toBeVisible();
    }
  });

  test('agenda sheet opens, Esc closes, pin survives reload', async ({ page }) => {
    await page.goto(`${modeRoute}#agenda`);
    const item = page.locator('.evm-item-open:visible').first();
    test.skip((await item.count()) === 0, 'Seeded event has no visible agenda items');
    await item.click();
    await expect(page.locator('.evm-sheet-panel')).toBeVisible();
    const pin = page.locator('.evm-sheet-panel [data-act="pin"]').first();
    await pin.click();
    await page.keyboard.press('Escape');
    await expect(page.locator('.evm-sheet-panel')).toHaveCount(0);
    await page.reload();
    const stored = await page.evaluate(() =>
      Object.keys(localStorage).filter((k) => k.startsWith('evm:pins:')).map((k) => localStorage.getItem(k)));
    expect(stored.join('')).toMatch(/\d/);
  });

  test('RSVP toggle updates the Today counts', async ({ page }) => {
    await page.goto(modeRoute);
    const counts = page.locator('.evm-counts');
    const opts = page.locator('.evm-rsvp-opt');
    await opts.nth(1).click(); // Interested
    await expect(opts.nth(1)).toHaveAttribute('aria-pressed', 'true');
    const before = await counts.innerText();
    await opts.nth(0).click(); // Going
    await expect(opts.nth(0)).toHaveAttribute('aria-pressed', 'true');
    await expect(counts).not.toHaveText(before);
  });

  test('Back to the ORK leaves Event Mode for the ORK home', async ({ page }) => {
    await page.goto(modeRoute);
    await page.locator('.evm-appbar-back').click();
    await expect(page).not.toHaveURL(/EventMode/);
  });

  test('offline shows the Offline line and tabs still switch', async ({ page, context }) => {
    await page.goto(modeRoute);
    await context.setOffline(true);
    await page.evaluate(() => window.dispatchEvent(new Event('offline')));
    await expect(page.locator('#evm-status')).toContainText(/Offline/);
    await page.locator('.evm-tab[href="#info"]').click();
    await expect(page.locator('.evm-tab[aria-current="page"]')).toHaveAttribute('href', '#info');
    await context.setOffline(false);
  });

  for (const scheme of ['light', 'dark'] as const) {
    test(`${scheme} screenshots of Today and Agenda`, async ({ page }) => {
      await page.emulateMedia({ colorScheme: scheme });
      await page.goto(modeRoute);
      await page.screenshot({ path: `test-results/event-mode/today-${scheme}.png`, fullPage: false });
      await page.locator('.evm-tab[href="#agenda"]').click();
      await page.screenshot({ path: `test-results/event-mode/agenda-${scheme}.png`, fullPage: false });
    });
  }
});
