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

  test('agenda header: search field, labelled Pinned chip, day segments; jump-to-now is labelled', async ({ page }) => {
    await page.goto(`${modeRoute}#agenda`);
    test.skip((await page.locator('.evm-ag-head').count()) === 0, 'Seeded event has no agenda');
    const q = page.locator('#evm-search-q');
    await expect(q).toBeVisible();
    await expect(q).toHaveAttribute('type', 'search');
    const pinned = page.locator('.evm-pin-filter');
    await expect(pinned).toContainText('Pinned');
    await expect(pinned).toHaveAttribute('aria-pressed', 'false');
    await pinned.click();
    await expect(page.locator('.evm-pin-filter')).toHaveAttribute('aria-pressed', 'true');
    await page.locator('.evm-pin-filter').click();
    await q.fill('zzzz-no-match');
    await expect(page.locator('#evm-search-q-clear')).toBeVisible();
    await page.locator('#evm-search-q-clear').click();
    await expect(page.locator('#evm-search-q')).toHaveValue('');
    await expect(page.locator('#evm-jump-now')).toHaveAttribute('aria-label', 'Jump to now');
  });

  test('menu: two grouped lists, danger row, Escape closes and aria-expanded follows', async ({ page }) => {
    await page.goto(modeRoute);
    const btn = page.locator('.evm-appbar-menu');
    await btn.click();
    await expect(btn).toHaveAttribute('aria-expanded', 'true');
    await expect(page.locator('.evm-sheet-panel .evm-ilist')).toHaveCount(2);
    await expect(page.locator('[data-menu="clear"]')).toHaveClass(/evm-irow-danger/);
    await expect(page.locator('[data-menu="exit"]')).toHaveAttribute('href', /Event\/detail\//);
    await page.keyboard.press('Escape');
    await expect(page.locator('.evm-sheet-panel')).toHaveCount(0);
    await expect(btn).toHaveAttribute('aria-expanded', 'false');
  });

  test('item sheet: grabber drag past 25% dismisses; actions are an equal grid', async ({ page }) => {
    await page.goto(`${modeRoute}#agenda`);
    const item = page.locator('.evm-item-open:visible').first();
    test.skip((await item.count()) === 0, 'Seeded event has no visible agenda items');
    await item.click();
    const acts = page.locator('.evm-sheet-panel .evm-act');
    await expect(acts).toHaveCount(3);
    const w = await acts.evaluateAll((n) => n.map((x) => Math.round(x.getBoundingClientRect().width)));
    expect(new Set(w).size).toBe(1);
    const g = (await page.locator('.evm-sheet-grab').boundingBox())!;
    const h = (await page.locator('.evm-sheet-panel').boundingBox())!.height;
    await page.mouse.move(g.x + g.width / 2, g.y + 10);
    await page.mouse.down();
    await page.mouse.move(g.x + g.width / 2, g.y + 10 + h * 0.4, { steps: 15 });
    await page.mouse.up();
    await expect(page.locator('.evm-sheet-panel')).toHaveCount(0);
  });

  test('People segment label fits: "Signed in (N)"', async ({ page }) => {
    await page.goto(`${modeRoute}#people`);
    await expect(page.locator('.evm-body-people .evm-seg-opt').first()).toHaveText(/Signed in \(\d+\)/);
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

/**
 * Wide mode: unfolded foldable (840x760). Same flows, two-pane shell: a left navigation
 * rail instead of the bottom bar, People panes side by side, sheets as centred dialogs.
 * The trigger is EvmCore.WIDE_MQ = (min-width: 720px) and (min-height: 480px).
 */
test.describe('wide mode (unfolded foldable)', () => {
  test.use({ viewport: { width: 840, height: 760 }, isMobile: true, hasTouch: true });
  test.beforeEach(async ({ page }) => {
    await login(page);
  });

  test('the tab bar is a left rail; the indicator follows the active destination', async ({ page }) => {
    await page.goto(modeRoute);
    await expect(page.locator('body')).toHaveClass(/evm-is-wide/);
    const rail = (await page.locator('.evm-tabbar').boundingBox())!;
    expect(rail.x).toBe(0);
    expect(rail.width).toBeLessThan(100);
    expect(rail.height).toBeGreaterThan(300);
    const tabs = await page.locator('.evm-tab').evaluateAll((n) => n.map((x) => x.getBoundingClientRect().height));
    tabs.forEach((h) => expect(h).toBeGreaterThanOrEqual(56));
    await page.locator('.evm-tab[href="#info"]').click();
    await expect(page.locator('.evm-tab[aria-current="page"]')).toHaveAttribute('href', '#info');
    const ink = (await page.locator('.evm-tab-ink').boundingBox())!;
    const icon = (await page.locator('.evm-tab[href="#info"] .evm-tab-icon').boundingBox())!;
    expect(Math.abs(ink.y - icon.y)).toBeLessThan(2);
    // Content starts to the right of the rail; no horizontal overflow.
    const main = (await page.locator('#evm-sec-info').boundingBox())!;
    expect(main.x).toBeGreaterThanOrEqual(rail.width);
    expect(await page.evaluate(() => document.documentElement.scrollWidth === document.documentElement.clientWidth)).toBe(true);
  });

  test('People: roster and staff side by side, no Signed in | Staff switch; #people/staff focuses staff', async ({ page }) => {
    await page.goto(`${modeRoute}#people`);
    await expect(page.locator('#evm-sec-people .evm-seg')).toHaveCount(0);
    await expect(page.locator('.evm-people-here')).toBeVisible();
    await expect(page.locator('.evm-people-staff')).toBeVisible();
    await page.evaluate(() => { location.hash = 'people/staff'; });
    await expect(page.locator('#evm-people-staff-h')).toBeFocused();
  });

  test('menu is a centred dialog: no grabber, Escape closes, focus returns', async ({ page }) => {
    await page.goto(modeRoute);
    const btn = page.locator('.evm-appbar-menu');
    await btn.click();
    const panel = page.locator('.evm-sheet-panel');
    await expect(panel).toBeVisible();
    await expect(page.locator('.evm-sheet-grab')).toBeHidden();
    const b = (await panel.boundingBox())!;
    expect(Math.abs(b.x + b.width / 2 - 420)).toBeLessThan(2);
    expect(b.width).toBeLessThanOrEqual(480);
    await page.keyboard.press('Escape');
    await expect(panel).toHaveCount(0);
    await expect(btn).toBeFocused();
  });

  test('Agenda is master-detail: a row selects into the pane (no dialog), replaceState, Back leaves', async ({ page }) => {
    await page.goto(`${modeRoute}#today`);
    await page.locator('.evm-tab[href="#agenda"]').click();
    const rows = page.locator('#evm-ag-list .evm-item-open');
    test.skip((await rows.count()) < 3, 'Seeded event needs at least three agenda items on the shown day');
    const pane = page.locator('#evm-ag-detail');
    await expect(pane).toBeVisible();
    await expect(pane).toHaveAttribute('role', 'region');
    // Two columns side by side: the list on the left, the pane on the right, both on screen.
    const m = (await page.locator('#evm-sec-agenda .evm-ag-master').boundingBox())!;
    const d = (await pane.boundingBox())!;
    expect(d.x).toBeGreaterThan(m.x + m.width);
    expect(d.width).toBeGreaterThanOrEqual(280);
    // Something is selected on entry (the item happening now, or the next / first one).
    await expect(page.locator('#evm-ag-d-title')).toHaveCount(1);
    const row = rows.nth(2);
    const id = await row.getAttribute('data-id');
    await row.click();
    await expect(page.locator('.evm-sheet-panel')).toHaveCount(0);
    await expect(page).toHaveURL(new RegExp(`#agenda/item-${id}$`));
    await expect(row).toHaveAttribute('aria-current', 'true');
    await expect(page.locator(`#evm-ag-list .evm-item[data-id="${id}"]`)).toHaveClass(/evm-is-selected/);
    await expect(row).toBeFocused(); // selection never moves focus into the pane
    const title = (await row.locator('.evm-item-title').innerText()).replace(/\s*NOW\s*$/, '').trim();
    await expect(page.locator('#evm-ag-d-title')).toHaveText(title);
    // The row star pins without changing the selection; the pane's Pin button follows.
    await page.locator(`#evm-ag-list .evm-item[data-id="${id}"] .evm-item-pin`).click();
    await expect(page.locator('#evm-ag-detail [data-act="pin"]')).toHaveAttribute('aria-pressed', 'true');
    await expect(page.locator('#evm-ag-detail [data-act="pin"] .evm-act-label')).toHaveText('Pinned');
    await expect(page).toHaveURL(new RegExp(`#agenda/item-${id}$`));
    await page.locator(`#evm-ag-list .evm-item[data-id="${id}"] .evm-item-pin`).click(); // unpin again
    // Selections replace the history entry: Back leaves Agenda rather than stepping back through them.
    await rows.nth(1).click();
    await page.goBack();
    await expect(page.locator('.evm-tab[aria-current="page"]')).toHaveAttribute('href', '#today');
  });

  test('Agenda pane: Previous / Next step through the list, disabled at the ends, and announce', async ({ page }) => {
    await page.goto(`${modeRoute}#agenda`);
    const rows = page.locator('#evm-ag-list .evm-item-open');
    test.skip((await rows.count()) < 2, 'Seeded event needs two agenda items on the shown day');
    await rows.first().click();
    const prev = page.locator('.evm-ag-step[data-dir="-1"]');
    const next = page.locator('.evm-ag-step[data-dir="1"]');
    await expect(prev).toHaveAttribute('aria-label', 'Previous item');
    await expect(prev).toHaveAttribute('aria-disabled', 'true');
    await expect(next).toHaveAttribute('aria-disabled', 'false');
    for (const b of [prev, next]) {
      const bb = (await b.boundingBox())!;
      expect(bb.width).toBeGreaterThanOrEqual(44);
      expect(bb.height).toBeGreaterThanOrEqual(44);
    }
    const second = await rows.nth(1).getAttribute('data-id');
    await next.click();
    await expect(page).toHaveURL(new RegExp(`#agenda/item-${second}$`));
    await expect(page.locator('#evm-announce')).toContainText(/^Item 2 of \d+: /);
    await expect(prev).toHaveAttribute('aria-disabled', 'false');
    await rows.last().click();
    await expect(next).toHaveAttribute('aria-disabled', 'true');
  });

  test('Agenda keyboard: ArrowDown / ArrowUp on a row move focus and selection', async ({ page }) => {
    await page.goto(`${modeRoute}#agenda`);
    const rows = page.locator('#evm-ag-list .evm-item-open');
    test.skip((await rows.count()) < 3, 'Seeded event needs three agenda items on the shown day');
    await rows.first().focus();
    await page.keyboard.press('Enter');
    await page.keyboard.press('ArrowDown');
    await page.keyboard.press('ArrowDown');
    await expect(rows.nth(2)).toBeFocused();
    await expect(rows.nth(2)).toHaveAttribute('aria-current', 'true');
    await page.keyboard.press('ArrowUp');
    await expect(rows.nth(1)).toBeFocused();
    // Arrows in the search field are left alone.
    const sel = await rows.nth(1).getAttribute('data-id');
    await page.locator('#evm-search-q').focus();
    await page.keyboard.press('ArrowDown');
    await expect(page).toHaveURL(new RegExp(`#agenda/item-${sel}$`));
  });

  test('Agenda deep link selects in the pane; a filtered-out selection stays in the pane', async ({ page }) => {
    await page.goto(`${modeRoute}#agenda`);
    const rows = page.locator('#evm-ag-list .evm-item-open');
    test.skip((await rows.count()) < 2, 'Seeded event needs agenda items');
    const id = await rows.nth(1).getAttribute('data-id');
    await page.goto(`${modeRoute}#agenda/item-${id}`);
    await expect(page.locator('.evm-sheet-panel')).toHaveCount(0);
    await expect(page.locator(`#evm-ag-list .evm-item[data-id="${id}"]`)).toHaveClass(/evm-is-selected/);
    const title = await page.locator('#evm-ag-d-title').innerText();
    await page.locator('#evm-search-q').fill('zzzz-no-match');
    await expect(page.locator('#evm-ag-d-title')).toHaveText(title);
    await expect(page.locator('#evm-ag-list .evm-is-selected')).toHaveCount(0);
    await page.locator('#evm-search-q-clear').click();
    await expect(page.locator(`#evm-ag-list .evm-item[data-id="${id}"]`)).toHaveClass(/evm-is-selected/);
  });

  test('folding to the phone keeps the selection and opens no sheet; the phone row tap opens the sheet', async ({ page }) => {
    await page.goto(`${modeRoute}#agenda`);
    const rows = page.locator('#evm-ag-list .evm-item-open');
    test.skip((await rows.count()) < 2, 'Seeded event needs agenda items');
    const id = await rows.nth(1).getAttribute('data-id');
    await rows.nth(1).click();
    await page.setViewportSize({ width: 390, height: 844 });
    await expect(page.locator('#evm-ag-detail')).toHaveCount(0);
    await expect(page.locator('.evm-sheet-panel')).toHaveCount(0);
    await expect(page).toHaveURL(/#agenda$/);
    await page.locator('#evm-ag-list .evm-item-open').first().click();
    await expect(page.locator('.evm-sheet-panel')).toBeVisible();
    await page.keyboard.press('Escape');
    await page.setViewportSize({ width: 840, height: 760 });
    await expect(page.locator(`#evm-ag-list .evm-item[data-id="${id}"]`)).toHaveClass(/evm-is-selected/);
    await expect(page.locator('#evm-ag-detail')).toBeVisible();
  });

  test('item dialog: dragging does not dismiss; the backdrop does', async ({ page }) => {
    await page.goto(modeRoute);
    const item = page.locator('#evm-sec-today .evm-item-open').first();
    test.skip((await item.count()) === 0, 'Nothing happening now or next on the seeded event');
    await item.click();
    const panel = page.locator('.evm-sheet-panel');
    const b = (await panel.boundingBox())!;
    await page.mouse.move(b.x + b.width / 2, b.y + 8);
    await page.mouse.down();
    await page.mouse.move(b.x + b.width / 2, b.y + 300, { steps: 10 });
    await page.mouse.up();
    await expect(panel).toBeVisible();
    await page.mouse.click(8, 752);
    await expect(panel).toHaveCount(0);
  });

  test('keyboard order follows the screen: app bar, then the rail, then the content', async ({ page }) => {
    await page.goto(`${modeRoute}#today`);
    await page.locator('.evm-appbar-menu').focus();
    await page.keyboard.press('Tab');
    await expect(page.locator('.evm-tab[href="#today"]')).toBeFocused();
    for (let i = 0; i < 4; i++) await page.keyboard.press('Tab');
    await expect(page.locator('.evm-tab[href="#info"]')).toBeFocused();
    await page.keyboard.press('Tab');
    expect(await page.evaluate(() => !!document.activeElement && !!document.activeElement.closest('#evm-main'))).toBe(true);
    // Folded to the phone the bar is back after the content (DOM order = the bottom bar).
    await page.setViewportSize({ width: 390, height: 844 });
    expect(await page.evaluate(() => document.querySelector('#evm-main')!.compareDocumentPosition(document.querySelector('.evm-tabbar')!) & Node.DOCUMENT_POSITION_FOLLOWING)).toBeTruthy();
  });

  test('People: the counts line does not repeat the "Signed in (N)" heading', async ({ page }) => {
    await page.goto(`${modeRoute}#people`);
    const heading = page.locator('#evm-people-here-h');
    await expect(heading).toHaveText(/Signed in \(\d+\)/);
    const line = page.locator('.evm-people-here .evm-people-controls .evm-item-meta').first();
    await expect(line).not.toContainText('signed in');
    await expect(line).toContainText('going');
  });

  test('Agenda day switch: the selection re-defaults when it is not on the new day', async ({ page }) => {
    await page.goto(`${modeRoute}#agenda`);
    const days = page.locator('.evm-dayseg-opt');
    test.skip((await days.count()) < 2, 'Seeded event needs a multi-day schedule');
    const rows = page.locator('#evm-ag-list .evm-item-open');
    await rows.first().click();
    const before = await page.locator('#evm-ag-list .evm-is-selected').getAttribute('data-id');
    const other = page.locator('.evm-dayseg-opt[aria-pressed="false"]').first();
    await other.click();
    // A row on the new day is selected (and shown in the pane) instead of the off-day item.
    const sel = page.locator('#evm-ag-list .evm-is-selected');
    await expect(sel).toHaveCount(1);
    expect(await sel.getAttribute('data-id')).not.toBe(before);
    await expect(page.locator('#evm-ag-d-title')).toHaveCount(1);
  });

  // Book posture (vertical hinge). Chromium only: CDP Emulation.setDeviceMetricsOverride with a
  // displayFeature (setDisplayFeaturesOverride alone is ignored). Emulated, not a real Fold.
  test('book posture: left columns in segment 0, right columns and dialogs in segment 1', async ({ page, browserName }) => {
    test.skip(browserName !== 'chromium', 'viewport segments are emulated through CDP');
    await page.goto(`${modeRoute}#agenda`);
    const cdp = await page.context().newCDPSession(page);
    await cdp.send('Emulation.setDeviceMetricsOverride', { width: 840, height: 760, deviceScaleFactor: 1, mobile: true, displayFeature: { orientation: 'vertical', offset: 420, maskLength: 0 } });
    test.skip(!(await page.evaluate(() => matchMedia('(horizontal-viewport-segments: 2)').matches)), 'this Chromium ignores the display feature');
    const box = async (sel: string) => page.locator(sel).first().evaluate((n) => { const r = n.getBoundingClientRect(); return { l: r.left, r: r.right }; });
    const m = await box('.evm-ag-master'), d = await box('#evm-ag-detail');
    expect(m.r).toBeLessThanOrEqual(420);
    expect(d.l).toBeGreaterThanOrEqual(420);
    for (const tab of ['today', 'feast', 'people', 'info']) {
      await page.locator(`.evm-tab[href="#${tab}"]`).click();
      const cols = await page.locator(`#evm-sec-${tab} .evm-two-col > div, #evm-sec-${tab} .evm-two-col > section`).evaluateAll((ns) => ns.map((n) => { const r = n.getBoundingClientRect(); return [r.left, r.right]; }));
      cols.forEach(([l, r]) => expect(r <= 420 || l >= 420).toBe(true));
    }
    expect((await box('.evm-appbar-title')).r).toBeLessThanOrEqual(420);
    expect((await box('.evm-appbar-menu')).l).toBeGreaterThanOrEqual(420);
    await page.locator('.evm-appbar-menu').click();
    const p = await box('.evm-sheet-panel');
    expect(p.l).toBeGreaterThanOrEqual(420);
    await page.keyboard.press('Escape');
    await cdp.send('Emulation.clearDeviceMetricsOverride');
  });
});
