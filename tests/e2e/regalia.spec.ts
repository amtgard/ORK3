/**
 * Regalia Preferences: the player's Regalia page, end to end (local docker only).
 *
 * Accounts (password "password"), created by additive SQL in the local `ork`
 * database; never the user's own accounts:
 *   regalia_e2e_owner     the player (park 7, kingdom 1)
 *   regalia_e2e_officer   park edit authority over park 7
 *   regalia_e2e_stranger  a player of another kingdom
 *   regalia_e2e_maker     a player of another kingdom, the maker to assign
 *   regalia_e2e_kofficer  kingdom 1 'create' authority (the Kingdom Admin modal)
 *   regalia_e2e_coord     a player of kingdom 1 (another park), appointed coordinator
 *   regalia_e2e_keditor   kingdom 1 'edit' authority only (no Admin modal)
 * and a park court "Regalia E2E Court" (kingdom 1, park 7) with one planned
 * Knight of the Flame line for the owner. The court is found by name on park
 * 7's court list, so it survives a data reload once the account script has
 * been run again; ORK3_REGALIA_COURT pins an id instead.
 * Override the usernames with ORK3_REGALIA_OWNER etc. if needed.
 *
 * Run: ORK3_E2E_BASE_URL=http://127.0.0.1:19081/orkui/ npx --no-install playwright test tests/e2e/regalia.spec.ts --project=chromium
 * Layout sweep with screenshots: add ORK3_REGALIA_SHOTS=<dir>.
 */
import { test, expect, Browser, Page } from '@playwright/test';
import * as fs from 'fs';
import * as path from 'path';

test.describe.configure({ mode: 'serial' });
test.setTimeout(180_000);

const PASS = process.env.ORK3_REGALIA_PASSWORD || 'password';
const U = {
  owner: process.env.ORK3_REGALIA_OWNER || 'regalia_e2e_owner',
  officer: process.env.ORK3_REGALIA_OFFICER || 'regalia_e2e_officer',
  stranger: process.env.ORK3_REGALIA_STRANGER || 'regalia_e2e_stranger',
  maker: process.env.ORK3_REGALIA_MAKER || 'regalia_e2e_maker',
  kofficer: process.env.ORK3_REGALIA_KOFFICER || 'regalia_e2e_kofficer',
  coord: process.env.ORK3_REGALIA_COORD || 'regalia_e2e_coord',
  keditor: process.env.ORK3_REGALIA_KEDITOR || 'regalia_e2e_keditor',
};
const MAKER_PERSONA = 'Regalia E2E Maker';
const OWNER_PERSONA = 'Regalia E2E Owner & <Co>';
const COORD_PERSONA = 'Regalia E2E Coord <i>';
const KINGDOM = process.env.ORK3_REGALIA_KINGDOM || '1';
const COURT_PARK = process.env.ORK3_REGALIA_COURT_PARK || '7';
const COURT_NAME = 'Regalia E2E Court';
const SHOTS = process.env.ORK3_REGALIA_SHOTS || '';

const NOTICE = 'Amtgard acknowledges that regalia may fit differently on different body types, including limb differences, users of mobility devices, etc. Please enter the best approximation of measurements as necessary and specify any special handling in the notes. Please do not enter private health information into the ORK.';
const WHO_CAN_SEE = "Your park and kingdom officers, your kingdom's regalia coordinators, and makers assigned to make something for you can see this.";

let ownerId = 0;
/** What a signed-out request is served in place of JSON. */
const LOGIN_HTML = '<!DOCTYPE html><html><body><form action="index.php?Route=Login/login" method="post"><input name="username"><input type="password" name="password"></form></body></html>';

async function login(browser: Browser, user: string, opts: { width?: number; height?: number; dark?: boolean } = {}) {
  const ctx = await browser.newContext({ viewport: { width: opts.width ?? 1280, height: opts.height ?? 900 } });
  await ctx.addInitScript((dark) => {
    try { localStorage.setItem('ork_theme', dark ? 'dark' : 'light'); } catch (e) { /* storage blocked */ }
    // The test accounts have no email: "Skip for now" on the recovery-email prompt.
    try { sessionStorage.setItem('emp_skipped', '1'); } catch (e) { /* storage blocked */ }
  }, !!opts.dark);
  const page = await ctx.newPage();
  await page.goto('./index.php?Route=Login');
  await page.fill('input[name="username"]', user);
  await page.fill('input[name="password"]', PASS);
  await page.click('button[type="submit"], input[type="submit"]');
  await page.waitForURL(/Route=Player\/profile\/\d+/, { timeout: 20_000 });
  const id = parseInt(page.url().match(/Player\/profile\/(\d+)/)![1], 10);
  await dismissWhatsNew(page);
  return { ctx, page, id };
}

async function dismissWhatsNew(page: Page) {
  const overlay = page.locator('#wn-overlay.wn-open');
  if (await overlay.count()) {
    await page.evaluate(() => { const w = window as any; if (typeof w.wnDismiss === 'function') { w.wnDismiss(); } });
    await expect(overlay).toHaveCount(0);
  }
}

async function openRegalia(page: Page, id: number) {
  await page.goto(`./index.php?Route=Regalia/profile/${id}`);
  await dismissWhatsNew(page);
}

/** The test court's id: ORK3_REGALIA_COURT, or looked up by name on its park's court list. */
async function courtId(page: Page): Promise<string> {
  if (process.env.ORK3_REGALIA_COURT) return process.env.ORK3_REGALIA_COURT;
  await page.goto(`./index.php?Route=Court/list/park/${COURT_PARK}`);
  await dismissWhatsNew(page);
  const id = await page.evaluate((name) => {
    for (const a of Array.from(document.querySelectorAll('a[href*="Court/detail/"]'))) {
      // The nearest box holding this link alone, and the court's name.
      for (let el = a.parentElement; el; el = el.parentElement) {
        if (el.querySelectorAll('a[href*="Court/detail/"]').length > 1) break;
        if ((el.textContent || '').includes(name)) {
          const m = (a as HTMLAnchorElement).href.match(/Court\/detail\/(\d+)/);
          if (m) return m[1];
        }
      }
    }
    return '';
  }, COURT_NAME);
  expect(id, `"${COURT_NAME}" on park ${COURT_PARK}'s court list (run e2e-accounts-t9.php after a data reload)`).not.toBe('');
  return id;
}

/** The owner's id, from test 1 or by signing in as them. */
async function ensureOwnerId(browser: Browser) {
  if (!ownerId) {
    const o = await login(browser, U.owner);
    ownerId = o.id;
    await o.ctx.close();
  }
  return ownerId;
}

/** As an officer on the owner's Regalia page: end every open assignment of the test maker. */
async function removeMakerAssignments(page: Page) {
  const rows = page.locator('#rg-assignments tr[data-assignment-id]', { hasText: MAKER_PERSONA });
  while (await rows.count()) {
    const row = rows.first();
    await row.locator('.rg-asg-remove').click();
    await Promise.all([page.waitForEvent('load'), row.locator('.rg-confirm-yes').click()]);
  }
}

/** As an officer on the owner's Regalia page: assign the test maker to one piece. */
async function assignMaker(page: Page, garment: string) {
  const card = page.locator('#rg-assignments');
  await card.locator('#rg-assign-search').click();
  await card.locator('#rg-assign-search').pressSequentially('Regalia E2E Mak', { delay: 30 });
  await card.locator('.kn-ac-item', { hasText: MAKER_PERSONA }).first().click();
  await card.locator('#rg-assign-garment').selectOption(garment);
  await Promise.all([page.waitForEvent('load'), card.locator('#rg-assign-btn').click()]);
}

/** The kingdom page's Admin modal with the Regalia Coordinators panel open. */
async function openCoordinatorPanel(page: Page) {
  await page.goto(`./index.php?Route=Kingdom/profile/${KINGDOM}`);
  await dismissWhatsNew(page);
  await page.locator('button[onclick="knOpenAdminModal()"]').click();
  await expect(page.locator('#kn-admin-overlay.kn-open')).toBeVisible();
  const panel = page.locator('#kn-rgc');
  await panel.locator('#kn-rgc-hdr').click();
  await expect(panel.locator('#kn-rgc-body')).toBeVisible();
  return panel;
}

/** The test maker's rows for the owner on their work page. */
function workRows(page: Page) {
  return page.locator('#rg-work-table tr[data-assignment-id]', { hasText: OWNER_PERSONA });
}

/** The visible input for a field (shared measurements appear on more than one tab). */
function field(page: Page, key: string) {
  return page.locator(`.rg-input[data-key="${key}"]:visible`).first();
}

async function ensureUnit(page: Page, unit: 'in' | 'cm') {
  const radio = page.locator(`input[name="rg-unit"][value="${unit}"]`);
  if (!(await radio.isChecked())) {
    await Promise.all([page.waitForEvent('load'), page.locator(`label[for="rg-unit-${unit}"]`).click()]);
    await expect(page.locator(`input[name="rg-unit"][value="${unit}"]`)).toBeChecked();
  }
}

/** Choose a silhouette as the owner and wait for its save. */
async function pickShape(page: Page, shape: string) {
  const input = page.locator(`input[name="rg-silhouette"][value="${shape}"]`);
  if (await input.isChecked()) return;
  const saved = page.waitForResponse((r) => r.url().includes('RegaliaAjax/save'));
  await page.locator(`label[for="rg-shape-${shape}"]`).click();
  expect((await (await saved).json()).status).toBe(0);
  await expect(page.locator(`.rg-figure[data-silhouette="${shape}"]`)).toBeVisible();
}

test('the player edits their own profile on the figure', async ({ browser }) => {
  const { ctx, page, id } = await login(browser, U.owner);
  ownerId = id;
  // The page's own reloads (save, unit switch) must never ask about leaving.
  const dialogs: string[] = [];
  page.on('dialog', (d) => { dialogs.push(d.type()); d.dismiss().catch(() => {}); });

  // The entry on the player profile.
  const entry = page.locator('#pn-regalia-btn');
  await expect(entry).toBeVisible();
  await Promise.all([page.waitForURL(/Route=Regalia\/profile\/\d+/), entry.click()]);
  await dismissWhatsNew(page);

  await expect(page.locator('.rg-notice')).toHaveText(NOTICE);
  await expect(page.locator('.rg-who')).toContainText(WHO_CAN_SEE);

  // Four standing silhouettes only.
  const shapes = page.locator('input[name="rg-silhouette"]');
  await expect(shapes).toHaveCount(4);
  expect(await shapes.evaluateAll((els) => els.map((e) => (e as HTMLInputElement).value))).toEqual(['tapered', 'straight', 'curved', 'full']);
  await expect(page.locator('#rg-page')).not.toContainText(/seated|wheelchair/i);

  await ensureUnit(page, 'in');

  // Start from an empty sash loop: clearing a field deletes it.
  await page.locator('.rg-tab[data-garment="sash"]').click();
  if (await field(page, 'sash_loop').inputValue() !== '') {
    await field(page, 'sash_loop').fill('');
    await Promise.all([page.waitForEvent('load'), page.locator('#rg-save').click()]);
    await page.locator('.rg-tab[data-garment="sash"]').click();
    await expect(field(page, 'sash_loop')).toHaveValue('');
  }

  // Pick Curved: it saves on its own and redraws the figure.
  if (await page.locator('input[name="rg-silhouette"][value="curved"]').isChecked()) {
    await pickShape(page, 'straight');
  }
  const shapeSave = page.waitForRequest((r) => r.url().includes('RegaliaAjax/save') && r.method() === 'POST');
  await page.locator('label[for="rg-shape-curved"]').click();
  const shapeBody = (await shapeSave).postData() || '';
  expect(new URLSearchParams(shapeBody).get('Silhouette')).toBe('curved');
  await expect(page.locator('.rg-figure[data-silhouette="curved"]')).toBeVisible();

  // Sash tab, then type on the figure. Only the edited field is sent.
  await page.locator('.rg-tab[data-garment="sash"]').click();
  await expect(page.locator('.rg-line[data-key="sash_loop"]:visible').first()).toBeVisible();
  await field(page, 'sash_loop').fill('62.5');
  await expect(page.locator('#rg-savebar')).toBeVisible();
  const saveReq = page.waitForRequest((r) => r.url().includes('RegaliaAjax/save') && r.method() === 'POST');
  await Promise.all([page.waitForEvent('load'), page.locator('#rg-save').click()]);
  const params = new URLSearchParams((await saveReq).postData() || '');
  expect([...params.keys()]).toEqual(['Fields[sash_loop]']);
  expect(params.get('Fields[sash_loop]')).toBe('62.5');

  // After the reload: the value, its month, the silhouette.
  await page.reload();
  await page.locator('.rg-tab[data-garment="sash"]').click();
  await expect(field(page, 'sash_loop')).toHaveValue('62.5');
  await expect(page.locator('.rg-updated[data-key="sash_loop"]:visible').first()).toContainText(/Updated [A-Z][a-z]{2} \d{4}/);
  await expect(page.locator('input[name="rg-silhouette"][value="curved"]')).toBeChecked();

  // Centimetres: the unit saves first, then the page redraws from the server.
  await ensureUnit(page, 'cm');
  await page.locator('.rg-tab[data-garment="sash"]').click();
  await expect(field(page, 'sash_loop')).toHaveValue('158.75');
  await ensureUnit(page, 'in');
  await page.locator('.rg-tab[data-garment="sash"]').click();
  await expect(field(page, 'sash_loop')).toHaveValue('62.5');

  // A bad value is caught before it is sent.
  await field(page, 'sash_loop').fill('62.5555');
  await page.locator('#rg-save').click();
  await expect(page.locator('#rg-status')).toContainText(/three decimals|decimal/i);
  await page.locator('#rg-discard').click();
  await expect(field(page, 'sash_loop')).toHaveValue('62.5');
  expect(dialogs).toEqual([]);
  await ctx.close();
});

test('unsaved edits are not lost to a reload or by leaving', async ({ browser }) => {
  const { ctx, page, id } = await login(browser, U.owner);
  await openRegalia(page, id);
  await page.locator('.rg-tab[data-garment="belt"]').click();
  const before = await field(page, 'belt_tail').inputValue();
  const typed = before === '8.5' ? '8.75' : '8.5';
  await field(page, 'belt_tail').fill(typed);

  // Adding a maker reloads the page, so it waits for the edit to be saved or discarded.
  const sent: string[] = [];
  page.on('request', (r) => { if (r.url().includes('RegaliaAjax/')) sent.push(r.url()); });
  await page.locator('#rg-maker-search').click();
  await page.locator('#rg-maker-search').pressSequentially('Regalia E2E Mak', { delay: 30 });
  await page.locator('#rg-maker-results .kn-ac-item', { hasText: MAKER_PERSONA }).first().click();
  await page.locator('#rg-maker-add').click();
  await expect(page.locator('#rg-maker-msg')).toContainText('Save or discard');
  expect(sent).toEqual([]);
  await expect(field(page, 'belt_tail')).toHaveValue(typed);

  // Leaving the page asks first.
  const asked = new Promise<string>((resolve) => page.once('dialog', (d) => { resolve(d.type()); d.dismiss().catch(() => {}); }));
  await page.close({ runBeforeUnload: true });
  expect(await asked).toBe('beforeunload');
  await ctx.close();
});

test('edits saved before a failed unit switch are not sent again', async ({ browser }) => {
  const { ctx, page, id } = await login(browser, U.owner);
  await openRegalia(page, id);
  await page.locator('.rg-tab[data-garment="belt"]').click();
  const before = await field(page, 'belt_tail').inputValue();
  const typed = before === '7.5' ? '7.25' : '7.5';
  await field(page, 'belt_tail').fill(typed);

  // The edits save; the unit save then fails.
  const bodies: string[] = [];
  await page.route(/RegaliaAjax\/save\//, (route) => {
    const body = route.request().postData() || '';
    bodies.push(body);
    if (new URLSearchParams(body).has('Unit')) {
      return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ status: 1, error: 'Please choose inches or centimetres.', field: 'Unit' }) });
    }
    return route.continue();
  });
  await page.locator('label[for="rg-unit-cm"]').click();
  await expect(page.locator('#rg-toast')).toContainText('inches or centimetres');
  await expect(page.locator('input[name="rg-unit"][value="in"]')).toBeChecked();
  expect(bodies.map((b) => [...new URLSearchParams(b).keys()])).toEqual([['Fields[belt_tail]'], ['Unit']]);
  await expect(page.locator('#rg-savebar')).toBeHidden();
  await expect(field(page, 'belt_tail')).toHaveValue(typed);
  expect(await field(page, 'belt_tail').getAttribute('data-orig')).toBe(typed);
  await ctx.close();
});

test('a replaced session is reported, not thrown', async ({ browser }) => {
  const { ctx, page, id } = await login(browser, U.owner);
  await openRegalia(page, id);
  await page.route(/RegaliaAjax\/save\//, (route) => route.fulfill({ status: 200, contentType: 'text/html', body: LOGIN_HTML }));
  await page.locator('.rg-tab[data-garment="belt"]').click();
  const before = await field(page, 'belt_tail').inputValue();
  await field(page, 'belt_tail').fill(before === '9.25' ? '9.5' : '9.25');
  await page.locator('#rg-save').click();
  await expect(page.locator('#rg-status')).toContainText(/sign in again/i);
  // Nothing reloaded, and the typed value is still there to save later.
  await expect(page.locator('#rg-savebar')).toBeVisible();
  await ctx.close();
});

test('another error page is a plain failure, not an ended session', async ({ browser }) => {
  const { ctx, page, id } = await login(browser, U.owner);
  await openRegalia(page, id);
  await page.route(/RegaliaAjax\/save\//, (route) => route.fulfill({ status: 404, contentType: 'text/html', body: '<!DOCTYPE html><html><body>Not found</body></html>' }));
  await page.locator('.rg-tab[data-garment="belt"]').click();
  const before = await field(page, 'belt_tail').inputValue();
  await field(page, 'belt_tail').fill(before === '9.25' ? '9.5' : '9.25');
  await page.locator('#rg-save').click();
  await expect(page.locator('#rg-status')).toHaveText('That did not work. Please try again.');
  await expect(page.locator('#rg-status a')).toHaveCount(0);
  await ctx.close();
});

test('an equal number is no change, and a field error fits its box', async ({ browser }) => {
  const { ctx, page, id } = await login(browser, U.owner);
  await openRegalia(page, id);
  await ensureUnit(page, 'in');
  await page.locator('.rg-tab[data-garment="sash"]').click();
  await expect(field(page, 'sash_loop')).toHaveValue('62.5');
  await field(page, 'sash_loop').fill('62.50');
  await expect(page.locator('#rg-savebar')).toBeHidden();
  await field(page, 'sash_loop').fill('062.5');
  await expect(page.locator('#rg-savebar')).toBeHidden();

  // A long field error stays inside its (grown) label box.
  await field(page, 'sash_loop').fill('62.5555');
  await page.locator('#rg-save').click();
  const box = page.locator('.rg-labels.is-active .rg-mlabel[data-key="sash_loop"]');
  await expect(box.locator('.rg-field-error')).toBeVisible();
  const fits = await box.evaluate((el) => {
    const err = el.querySelector('.rg-field-error')!.getBoundingClientRect();
    const r = el.getBoundingClientRect();
    return err.bottom <= r.bottom + 0.5 && el.scrollHeight <= el.clientHeight + 1;
  });
  expect(fits).toBe(true);
  await page.locator('#rg-discard').click();
  await ctx.close();
});

test('an in-row remove re-checks for unsaved edits when confirmed', async ({ browser }) => {
  const { ctx, page, id } = await login(browser, U.owner);
  await openRegalia(page, id);
  // A picked maker to try to remove.
  if (!(await page.locator('.rg-maker', { hasText: MAKER_PERSONA }).count())) {
    await page.locator('#rg-maker-search').click();
    await page.locator('#rg-maker-search').pressSequentially('Regalia E2E Mak', { delay: 30 });
    await page.locator('#rg-maker-results .kn-ac-item', { hasText: MAKER_PERSONA }).first().click();
    await Promise.all([page.waitForEvent('load'), page.locator('#rg-maker-add').click()]);
    await dismissWhatsNew(page);
  }
  const row = page.locator('.rg-maker', { hasText: MAKER_PERSONA });
  await row.locator('.rg-maker-remove').click();
  await expect(row.locator('.rg-confirm-yes')).toBeVisible();
  // An edit made while the question is open.
  await page.locator('.rg-tab[data-garment="belt"]').click();
  const before = await field(page, 'belt_tail').inputValue();
  await field(page, 'belt_tail').fill(before === '6.5' ? '6.75' : '6.5');
  const sent: string[] = [];
  page.on('request', (r) => { if (r.url().includes('RegaliaAjax/removemaker')) sent.push(r.url()); });
  await row.locator('.rg-confirm-yes').click();
  await expect(page.locator('#rg-maker-msg')).toContainText('Save or discard');
  await expect(row.locator('.rg-maker-remove')).toBeVisible();
  expect(sent).toEqual([]);
  await page.locator('#rg-discard').click();
  // Then it goes through.
  await row.locator('.rg-maker-remove').click();
  await Promise.all([page.waitForEvent('load'), row.locator('.rg-confirm-yes').click()]);
  await expect(page.locator('.rg-maker', { hasText: MAKER_PERSONA })).toHaveCount(0);
  await ctx.close();
});

test('a stranger is refused and sees no entry', async ({ browser }) => {
  const { ctx, page } = await login(browser, U.stranger);
  await page.goto(`./index.php?Route=Player/profile/${ownerId}`);
  await dismissWhatsNew(page);
  await expect(page.locator('#pn-regalia-btn')).toHaveCount(0);
  await openRegalia(page, ownerId);
  await expect(page.locator('body')).toContainText('You do not have access to this regalia profile.');
  await expect(page.locator('.rg-input')).toHaveCount(0);
  await ctx.close();
});

test('an officer reads the profile and assigns a maker', async ({ browser }) => {
  const { ctx, page } = await login(browser, U.officer);
  await page.goto(`./index.php?Route=Player/profile/${ownerId}`);
  await dismissWhatsNew(page);
  await expect(page.locator('#pn-regalia-btn')).toBeVisible();
  await openRegalia(page, ownerId);

  // Read only: the value as text, no inputs in the profile, a Print button.
  await page.locator('.rg-tab[data-garment="sash"]').click();
  await expect(page.locator('.rg-value[data-key="sash_loop"]:visible').first()).toContainText('62.5 in');
  await expect(page.locator('#rg-profile input, #rg-profile textarea, #rg-profile select')).toHaveCount(0);
  await expect(page.locator('#rg-print')).toBeVisible();
  await expect(page.locator('.rg-who')).toHaveCount(0);

  // Assign the maker to the sash through the global search (after ending any left by an earlier run).
  await removeMakerAssignments(page);
  const card = page.locator('#rg-assignments');
  await expect(card).toBeVisible();
  await card.locator('#rg-assign-search').click();
  await card.locator('#rg-assign-search').pressSequentially('Regalia E2E Mak', { delay: 30 });
  const item = card.locator('.kn-ac-item', { hasText: MAKER_PERSONA }).first();
  await expect(item).toBeVisible({ timeout: 10_000 });
  await item.click();
  await card.locator('#rg-assign-garment').selectOption('sash');
  await Promise.all([page.waitForEvent('load'), card.locator('#rg-assign-btn').click()]);
  await expect(page.locator('#rg-assignments tr[data-assignment-id]', { hasText: MAKER_PERSONA })).toHaveCount(1);
  if (SHOTS) {
    fs.mkdirSync(SHOTS, { recursive: true });
    await page.locator('.rg-tab[data-garment="sash"]').click();
    await page.screenshot({ path: path.join(SHOTS, 'officer-1280-light.png'), fullPage: true });
    const narrow = await login(browser, U.officer, { width: 360, dark: true });
    await openRegalia(narrow.page, ownerId);
    const scroll = await narrow.page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
    expect(scroll).toBeLessThanOrEqual(1);
    await narrow.page.screenshot({ path: path.join(SHOTS, 'officer-360-dark.png'), fullPage: true });
    await narrow.ctx.close();
  }
  await ctx.close();
});

test("the recipient's own page lists no assignments", async ({ browser }) => {
  const { ctx, page } = await login(browser, U.owner);
  await openRegalia(page, ownerId);
  await expect(page.locator('#rg-assignments')).toHaveCount(0);
  await expect(page.locator('#rg-page')).not.toContainText(MAKER_PERSONA);
  await ctx.close();
});

test('the officer removes the assignment after an in-page confirmation', async ({ browser }) => {
  const { ctx, page } = await login(browser, U.officer);
  await openRegalia(page, ownerId);
  const row = page.locator('#rg-assignments tr[data-assignment-id]', { hasText: MAKER_PERSONA }).first();
  await row.locator('.rg-asg-remove').click();
  await expect(row.locator('.rg-confirm')).toBeVisible();
  await Promise.all([page.waitForEvent('load'), row.locator('.rg-confirm-yes').click()]);
  await expect(page.locator('#rg-assignments tr[data-assignment-id]', { hasText: MAKER_PERSONA })).toHaveCount(0);
  await ctx.close();
});

test('a kingdom officer appoints a regalia coordinator, who can then open a kingdom player', async ({ browser }) => {
  const owner = await ensureOwnerId(browser);
  const { ctx, page } = await login(browser, U.kofficer);
  let panel = await openCoordinatorPanel(page);

  // Re-runs: take the coordinator off first, through the in-row confirmation.
  const existing = panel.locator('.kn-rgc-row', { hasText: COORD_PERSONA });
  if (await existing.count()) {
    await existing.locator('.kn-rgc-remove').click();
    await expect(existing.locator('.rg-confirm')).toBeVisible();
    const removed = page.waitForResponse((r) => r.url().includes('RegaliaAjax/removecoordinator/'));
    await existing.locator('.rg-confirm-yes').click();
    expect((await (await removed).json()).status).toBe(0);
    await expect(panel.locator('.kn-rgc-row', { hasText: COORD_PERSONA })).toHaveCount(0);
  }

  // The search is this kingdom's: the maker (another kingdom) is never offered.
  const searches: string[] = [];
  page.on('request', (r) => { if (r.url().includes('KingdomAjax/playersearch')) searches.push(r.url()); });
  const input = panel.locator('#kn-rgc-search');
  await input.click();
  await input.pressSequentially('Regalia E2E', { delay: 30 });
  const item = panel.locator('#kn-rgc-results .kn-ac-item', { hasText: COORD_PERSONA });
  await expect(item).toBeVisible({ timeout: 10_000 });
  await expect(panel.locator('#kn-rgc-results .kn-ac-item', { hasText: MAKER_PERSONA })).toHaveCount(0);
  // Escape closes the list only, not the Admin modal around it.
  await input.press('Escape');
  await expect(panel.locator('#kn-rgc-results')).toBeHidden();
  await expect(page.locator('#kn-admin-overlay.kn-open')).toBeVisible();
  await input.press('Backspace');
  await input.press('E');
  await expect(item).toBeVisible({ timeout: 10_000 });
  const last = searches[searches.length - 1];
  expect(last).toContain(`KingdomAjax/playersearch/${KINGDOM}&q=Regalia`);
  expect(last).not.toContain('scope=all');
  // The dropdown escapes the modal: fixed, and inside the window.
  expect(await panel.locator('#kn-rgc-results').evaluate((el) => getComputedStyle(el).position)).toBe('fixed');
  const box = await panel.locator('#kn-rgc-results').boundingBox();
  expect(box && box.y + box.height <= (page.viewportSize()?.height ?? 900) + 1).toBeTruthy();
  await item.click();
  const added = page.waitForResponse((r) => r.url().includes(`RegaliaAjax/addcoordinator/${KINGDOM}`));
  await panel.locator('#kn-rgc-add').click();
  expect((await (await added).json()).status).toBe(0);
  await expect(panel.locator('.kn-rgc-row', { hasText: COORD_PERSONA })).toHaveCount(1);
  await expect(panel.locator('#kn-rgc-msg')).toHaveText('Coordinator added.');

  // Stored, and shown as text (the persona carries markup).
  panel = await openCoordinatorPanel(page);
  const row = panel.locator('.kn-rgc-row', { hasText: COORD_PERSONA });
  await expect(row).toHaveCount(1);
  await expect(row.locator('.kn-rgc-name')).toHaveText(COORD_PERSONA);
  await expect(row.locator('.kn-rgc-name i')).toHaveCount(0);
  await expect(row.locator('.kn-rgc-inactive')).toHaveCount(0);
  await ctx.close();

  // The coordinator opens a player of the kingdom from the player's profile.
  const c = await login(browser, U.coord);
  await c.page.goto(`./index.php?Route=Player/profile/${owner}`);
  await dismissWhatsNew(c.page);
  await Promise.all([c.page.waitForURL(/Route=Regalia\/profile\/\d+/), c.page.locator('#pn-regalia-btn').click()]);
  await expect(c.page.locator('.rg-lede')).toContainText('regalia coordinator');
  await expect(c.page.locator('#rg-assignments')).toBeVisible();
  await expect(c.page.locator('#rg-profile input, #rg-profile textarea')).toHaveCount(0);
  await c.ctx.close();
});

test('an officer with kingdom edit authority only manages coordinators in their own modal', async ({ browser }) => {
  const { ctx, page } = await login(browser, U.keditor);
  await page.goto(`./index.php?Route=Kingdom/profile/${KINGDOM}`);
  await dismissWhatsNew(page);
  // Not the Admin modal: no Admin button, no other admin panels.
  await expect(page.locator('button[onclick="knOpenAdminModal()"]')).toHaveCount(0);
  await expect(page.locator('#kn-admin-hdr-details')).toHaveCount(0);
  const overlay = page.locator('#kn-rgc-overlay');
  await expect(overlay).toBeHidden();
  await page.locator('#kn-rgc-open').click();
  await expect(overlay).toBeVisible();
  const panel = overlay.locator('#kn-rgc');
  await expect(panel.locator('#kn-rgc-body')).toBeVisible();

  // Remove the coordinator (appointed above), then appoint them again.
  const row = panel.locator('.kn-rgc-row', { hasText: COORD_PERSONA });
  await expect(row).toHaveCount(1);
  await row.locator('.kn-rgc-remove').click();
  const removed = page.waitForResponse((r) => r.url().includes(`RegaliaAjax/removecoordinator/${KINGDOM}`));
  await row.locator('.rg-confirm-yes').click();
  expect((await (await removed).json()).status).toBe(0);
  await expect(panel.locator('.kn-rgc-row', { hasText: COORD_PERSONA })).toHaveCount(0);

  const input = panel.locator('#kn-rgc-search');
  await input.click();
  await input.pressSequentially('Regalia E2E Co', { delay: 30 });
  const item = panel.locator('#kn-rgc-results .kn-ac-item', { hasText: COORD_PERSONA });
  await expect(item).toBeVisible({ timeout: 10_000 });
  // Escape closes the list only; a second Escape closes the modal.
  await input.press('Escape');
  await expect(panel.locator('#kn-rgc-results')).toBeHidden();
  await expect(overlay).toBeVisible();
  // A search still on its way does not reopen the list after Escape: with the
  // list open, type again (a slow search starts), then Escape.
  await input.press('Backspace');
  await input.press('o');
  await expect(item).toBeVisible({ timeout: 10_000 });
  await page.route(/KingdomAjax\/playersearch/, async (route) => { await new Promise((r) => setTimeout(r, 900)); await route.continue(); });
  await input.press('Backspace');
  await input.press('o');
  await page.waitForTimeout(400);
  await input.press('Escape');
  await expect(panel.locator('#kn-rgc-results')).toBeHidden();
  await page.waitForTimeout(1500);
  await expect(panel.locator('#kn-rgc-results')).toBeHidden();
  await expect(overlay).toBeVisible();
  await page.unroute(/KingdomAjax\/playersearch/);
  // Tab stays inside the modal, both ways.
  await page.locator('#kn-rgc-close').focus();
  for (let i = 0; i < 12; i++) {
    await page.keyboard.press('Tab');
    const where = await page.evaluate(() => (document.activeElement?.closest('#kn-rgc-overlay') ? 'inside' : (document.activeElement?.outerHTML || 'none').slice(0, 160)));
    expect(where, `tab ${i + 1}`).toBe('inside');
  }
  await page.locator('#kn-rgc-close').focus();
  await page.keyboard.press('Shift+Tab');
  expect(await page.evaluate(() => !!document.activeElement?.closest('#kn-rgc-overlay'))).toBe(true);
  // Tabbing in selected the query; put it back as typed.
  await input.fill('Regalia E2E Co');
  await input.press('Backspace');
  await input.press('o');
  await expect(item).toBeVisible({ timeout: 10_000 });
  await item.click();
  const added = page.waitForResponse((r) => r.url().includes(`RegaliaAjax/addcoordinator/${KINGDOM}`));
  await panel.locator('#kn-rgc-add').click();
  expect((await (await added).json()).status).toBe(0);
  await expect(panel.locator('.kn-rgc-row', { hasText: COORD_PERSONA })).toHaveCount(1);
  await page.keyboard.press('Escape');
  await expect(overlay).toBeHidden();

  // Stored.
  await page.reload();
  await dismissWhatsNew(page);
  await page.locator('#kn-rgc-open').click();
  await expect(overlay.locator('.kn-rgc-row', { hasText: COORD_PERSONA })).toHaveCount(1);
  await ctx.close();
});

test('the Kingdom page still prints for a coordinator manager, and the Regalia page prints as a sheet', async ({ browser }) => {
  const owner = await ensureOwnerId(browser);
  const outside = () => Array.from(document.querySelectorAll('body *')).filter((el) => {
    const page = document.querySelector('.rg-page');
    return page && !page.contains(el) && !el.contains(page) && getComputedStyle(el).visibility === 'visible' && (el as HTMLElement).offsetParent !== null;
  }).length;

  const { ctx, page } = await login(browser, U.kofficer);
  await page.goto(`./index.php?Route=Kingdom/profile/${KINGDOM}`);
  await dismissWhatsNew(page);
  await expect(page.locator('#kn-rgc')).toHaveCount(1);
  await page.emulateMedia({ media: 'print' });
  const shown = await page.evaluate(() => {
    const officers = Array.from(document.querySelectorAll('a')).find((a) => /Player\/profile\/\d+/.test(a.getAttribute('href') || '') && (a as HTMLElement).offsetParent !== null);
    return {
      body: getComputedStyle(document.querySelector('#theme_container') || document.body.firstElementChild!).visibility,
      link: officers ? getComputedStyle(officers).visibility : 'none',
    };
  });
  expect(shown).toEqual({ body: 'visible', link: 'visible' });
  await ctx.close();

  const off = await login(browser, U.officer);
  await openRegalia(off.page, owner);
  await off.page.emulateMedia({ media: 'print' });
  expect(await off.page.locator('.rg-page').evaluate((el) => getComputedStyle(el).visibility)).toBe('visible');
  expect(await off.page.locator('.rg-labels').first().evaluate((el) => getComputedStyle(el).visibility)).toBe('visible');
  expect(await off.page.evaluate(outside)).toBe(0);
  await off.ctx.close();
});

test('a park officer sees no coordinator panel and no coordinator names', async ({ browser }) => {
  const { ctx, page } = await login(browser, U.officer);
  const res = await page.goto(`./index.php?Route=Kingdom/profile/${KINGDOM}`);
  const html = await res!.text();
  expect(html).not.toContain('kn-rgc');
  expect(html).not.toContain('Regalia E2E Coord');
  await expect(page.locator('#kn-rgc')).toHaveCount(0);
  await ctx.close();
});

test('a maker opens an assignment showing only that piece, marks it done and loses access', async ({ browser }) => {
  const owner = await ensureOwnerId(browser);
  const off = await login(browser, U.officer);
  await openRegalia(off.page, owner);
  await removeMakerAssignments(off.page);
  await assignMaker(off.page, 'belt');
  await off.ctx.close();

  const { ctx, page } = await login(browser, U.maker);
  await page.goto('./index.php?Route=Regalia/work');
  await dismissWhatsNew(page);
  await expect(page.locator('.rp-header-title')).toHaveText('Regalia work');
  // Nobody picked this maker, so only the assignment gives access.
  await expect(page.locator('.rg-work-picked')).toHaveCount(0);
  const row = workRows(page);
  await expect(row).toHaveCount(1);
  await expect(row.locator('td').nth(1)).toHaveText('Belt');
  await expect(row.locator('td').nth(2)).toHaveText(/^[A-Z][a-z]{2} \d{1,2}, \d{4}$/);

  // The sheet: only the belt, read only, printable, and back to the work list.
  await Promise.all([page.waitForURL(/Route=Regalia\/profile\/\d+/), row.locator('td').first().locator('a').click()]);
  await expect(page.locator('.rg-tab')).toHaveCount(1);
  await expect(page.locator('.rg-tab')).toHaveAttribute('data-garment', 'belt');
  await expect(page.locator('.rg-lede')).toContainText('pieces you are assigned');
  await expect(page.locator('#rg-print')).toBeVisible();
  await expect(page.locator('#rg-profile input, #rg-profile textarea')).toHaveCount(0);
  await expect(page.locator('a.rg-back')).toHaveAttribute('href', /Regalia\/work$/);
  await Promise.all([page.waitForURL(/Route=Regalia\/work/), page.locator('a.rg-back').click()]);

  // Mark piece done asks in the row first; Cancel changes nothing.
  await workRows(page).locator('.rg-work-done').click();
  await expect(workRows(page).locator('.rg-confirm')).toBeVisible();
  await workRows(page).locator('.rg-confirm-no').click();
  await expect(workRows(page).locator('.rg-work-done')).toBeVisible();
  await workRows(page).locator('.rg-work-done').click();
  await Promise.all([page.waitForEvent('load'), workRows(page).locator('.rg-confirm-yes').click()]);
  await expect(page.locator('#rg-toast')).toContainText('Marked done');
  await expect(workRows(page)).toHaveCount(0);
  await expect(page.locator('.rg-work-empty').first()).toHaveText('Nothing is assigned to you right now.');

  // Access has ended.
  await openRegalia(page, owner);
  await expect(page.locator('body')).toContainText('You do not have access to this regalia profile.');
  await ctx.close();
});

test('a non-JSON reply on the work page is reported, not thrown', async ({ browser }) => {
  const owner = await ensureOwnerId(browser);
  const off = await login(browser, U.officer);
  await openRegalia(off.page, owner);
  await removeMakerAssignments(off.page);
  await assignMaker(off.page, 'sash');

  const { ctx, page } = await login(browser, U.maker);
  await page.goto('./index.php?Route=Regalia/work');
  await dismissWhatsNew(page);
  await page.route(/RegaliaAjax\/done\//, (route) => route.fulfill({ status: 200, contentType: 'text/html', body: LOGIN_HTML }));
  await workRows(page).locator('.rg-work-done').click();
  await workRows(page).locator('.rg-confirm-yes').click();
  await expect(page.locator('#rg-work-msg')).toContainText(/sign in again/i);
  await expect(page.locator('#rg-work-msg a')).toHaveText('Sign in');
  await expect(workRows(page).locator('.rg-work-done')).toBeVisible();
  await expect(workRows(page)).toHaveCount(1);
  await ctx.close();

  // Leave nothing open for the next test.
  await removeMakerAssignments(off.page);
  await off.ctx.close();
});

test('the Court Planner grants a ticked piece, and a notes-only save after done grants nothing', async ({ browser }) => {
  const owner = await ensureOwnerId(browser);
  const { ctx, page } = await login(browser, U.officer);
  await page.goto(`./index.php?Route=Court/detail/${await courtId(page)}`);
  await dismissWhatsNew(page);
  const line = page.locator('.cp-award-row', { hasText: 'Regalia E2E Owner' }).first();
  await expect(line).toBeVisible();
  const caid = (await line.getAttribute('data-court-award-id'))!;
  const pieces = page.locator(`#cp-regalia-pieces-${caid}`);
  const maker = page.locator(`#cp-regalia-maker-text-${caid}`);
  // The row autosaves three seconds after its last edit; the button saves at once.
  // Whichever posts first is the save, so the wait starts before the edit. The
  // status picker posts set_award_tracking_status, so the path ends at update_award.
  const saveAfter = async (edit: () => Promise<void>) => {
    const res = page.waitForResponse((r) => /CourtAjax\/update_award(?![a-z_])/.test(r.url()));
    await edit();
    const button = page.locator(`#cp-aw-expand-${caid} .cp-row-save`);
    if (!(await button.evaluate((el) => el.classList.contains('is-saved')))) await button.click();
    const body = await (await res).json();
    expect(body.status).toBe(0);
    await expect(button).toHaveClass(/is-saved/);
    return body;
  };
  const expand = async () => {
    if (!(await page.locator(`#cp-aw-expand-${caid}`).evaluate((el) => el.classList.contains('open')))) {
      await line.locator('.cp-cell-recipient').click();
    }
    await expect(maker).toBeVisible();
  };

  // Re-runs: tracking back to Pending, no maker, no pieces.
  const track = line.locator('.cp-chip[data-type="regalia"]');
  if ((await track.getAttribute('data-status')) !== '0') {
    const res = page.waitForResponse((r) => r.url().includes('CourtAjax/set_award_tracking_status'));
    await track.click();
    await page.locator('#cp-track-menu [data-status="0"]').click();
    await res;
  }
  await expect(track).toHaveAttribute('data-status', '0');
  await expand();
  if ((await page.locator(`#cp-regalia-maker-id-${caid}`).inputValue()) !== '0' || (await pieces.locator('input:checked').count())) {
    await saveAfter(async () => {
      await maker.fill('');
      for (const key of await pieces.locator('input:checked').evaluateAll((els) => els.map((el) => (el as HTMLInputElement).value))) {
        await pieces.locator(`input[value="${key}"]`).uncheck();
      }
    });
  }

  // Pick the maker: the Knight line pre-ticks the belt. Saving grants it, and the
  // maker rule moves the chip from Pending to Assigned.
  await maker.click();
  await maker.pressSequentially('Regalia E2E Mak', { delay: 30 });
  const granted = await saveAfter(async () => {
    await page.locator(`#cp-regalia-drop-${caid} .cp-ac-item`, { hasText: MAKER_PERSONA }).first().click();
    await expect(pieces.locator('input[value="belt"]')).toBeChecked();
    await expect(pieces.locator('input:checked')).toHaveCount(1);
  });
  await expect(track).toHaveAttribute('data-status', '1');
  expect(granted.regalia_access).toBe('granted');
  expect(granted.regalia_pieces_access).toEqual({ belt: 'open' });
  await expect(page.locator(`#cp-regalia-msg-${caid}`)).toHaveText(/Measurement access given/);
  await expect(page.locator(`#cp-regalia-access-${caid}`)).toHaveText('Measurement access: Belt: open');
  if (SHOTS) {
    fs.mkdirSync(SHOTS, { recursive: true });
    await page.locator(`#cp-aw-expand-${caid}`).screenshot({ path: path.join(SHOTS, 'court-regalia-1280-light.png') });
    await page.evaluate(() => document.documentElement.setAttribute('data-theme', 'dark'));
    await page.locator(`#cp-aw-expand-${caid}`).screenshot({ path: path.join(SHOTS, 'court-regalia-1280-dark.png') });
    await page.setViewportSize({ width: 360, height: 800 });
    await page.locator(`#cp-regalia-pieces-${caid}`).scrollIntoViewIfNeeded();
    await page.locator(`#cp-regalia-pieces-${caid}`).screenshot({ path: path.join(SHOTS, 'court-regalia-360-dark.png') });
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1)).toBe(true);
    await page.evaluate(() => document.documentElement.setAttribute('data-theme', 'light'));
    await page.setViewportSize({ width: 1280, height: 900 });
  }

  // Stored: after a reload the maker and the belt are still there.
  await page.reload();
  await dismissWhatsNew(page);
  await expand();
  await expect(maker).toHaveValue(MAKER_PERSONA);
  await expect(pieces.locator('input[value="belt"]')).toBeChecked();
  await expect(pieces.locator('input:checked')).toHaveCount(1);
  await expect(page.locator(`#cp-regalia-access-${caid} .cp-regalia-state[data-state="open"]`)).toHaveText('Belt: open');

  // The maker's work page lists it; the maker marks it done.
  const mk = await login(browser, U.maker);
  await mk.page.goto('./index.php?Route=Regalia/work');
  await dismissWhatsNew(mk.page);
  await expect(workRows(mk.page)).toHaveCount(1);
  await expect(workRows(mk.page).locator('td').nth(1)).toHaveText('Belt');
  await workRows(mk.page).locator('.rg-work-done').click();
  await Promise.all([mk.page.waitForEvent('load'), workRows(mk.page).locator('.rg-confirm-yes').click()]);
  await expect(workRows(mk.page)).toHaveCount(0);

  // The planner shows regalia as done. Changing only the notes grants nothing again.
  await page.reload();
  await dismissWhatsNew(page);
  await expect(track).toHaveAttribute('data-status', '2');
  await expand();
  await expect(maker).toHaveValue(MAKER_PERSONA);
  const notesOnly = await saveAfter(() => page.locator(`#cp-notes-${caid}`).fill('Regalia E2E note ' + Date.now()));
  expect(notesOnly.regalia_access).not.toBe('granted');
  await expect(pieces.locator('input[value="belt"]')).toBeChecked();
  // The ended grant stays visible on the line.
  await expect(page.locator(`#cp-regalia-access-${caid}`)).toHaveText('Measurement access: Belt: ended');

  await mk.page.reload();
  await expect(workRows(mk.page)).toHaveCount(0);
  await openRegalia(mk.page, owner);
  await expect(mk.page.locator('body')).toContainText('You do not have access to this regalia profile.');
  await mk.ctx.close();
  await ctx.close();
});

/**
 * Task 9 surfaces at desktop and phone width, light and dark: the maker's work
 * list and the coordinator panel. No sideways scroll; screenshots go to
 * ORK3_REGALIA_SHOTS when it is set.
 */
for (const width of [1280, 360]) {
  for (const dark of [false, true]) {
    test(`work list and coordinator panel at ${width}px, ${dark ? 'dark' : 'light'}`, async ({ browser }) => {
      const owner = await ensureOwnerId(browser);
      const tag = `${width}-${dark ? 'dark' : 'light'}`;
      // One open assignment so the table shows.
      const off = await login(browser, U.officer);
      await openRegalia(off.page, owner);
      await removeMakerAssignments(off.page);
      await assignMaker(off.page, 'hood');

      const mk = await login(browser, U.maker, { width, height: 800, dark });
      await mk.page.goto('./index.php?Route=Regalia/work');
      await dismissWhatsNew(mk.page);
      await expect(workRows(mk.page)).toHaveCount(1);
      const scroll = await mk.page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
      expect(scroll).toBeLessThanOrEqual(1);
      const look = await mk.page.locator('.rg-work-card').first().evaluate((el) => {
        const cs = getComputedStyle(el);
        const ink = getComputedStyle(el.querySelector('td') as Element);
        return { bg: cs.backgroundColor, ink: ink.color };
      });
      expect(look.bg).not.toBe(look.ink);
      if (dark) expect(look.bg).not.toBe('rgb(255, 255, 255)');
      if (SHOTS) {
        fs.mkdirSync(SHOTS, { recursive: true });
        await mk.page.screenshot({ path: path.join(SHOTS, `work-${tag}.png`), fullPage: true });
      }
      await mk.ctx.close();
      await removeMakerAssignments(off.page);
      await off.ctx.close();

      const ko = await login(browser, U.kofficer, { width, height: 800, dark });
      const panel = await openCoordinatorPanel(ko.page);
      await expect(panel.locator('.kn-rgc-row').first()).toBeVisible();
      const panelBox = await panel.boundingBox();
      expect(panelBox!.x + panelBox!.width).toBeLessThanOrEqual(width + 1);
      if (dark) {
        const bg = await panel.locator('#kn-rgc-body').evaluate((el) => getComputedStyle(el.closest('.kn-modal-box') as Element).backgroundColor);
        expect(bg).not.toBe('rgb(255, 255, 255)');
      }
      // The search dropdown, open.
      await panel.locator('#kn-rgc-search').click();
      await panel.locator('#kn-rgc-search').pressSequentially('Regalia E2E', { delay: 20 });
      await expect(panel.locator('#kn-rgc-results .kn-ac-item').first()).toBeVisible({ timeout: 10_000 });
      if (SHOTS) {
        await ko.page.screenshot({ path: path.join(SHOTS, `coordinators-${tag}.png`) });
      }
      await ko.ctx.close();

      // The edit-only officer's entry point and its own modal.
      const ke = await login(browser, U.keditor, { width, height: 800, dark });
      await ke.page.goto(`./index.php?Route=Kingdom/profile/${KINGDOM}`);
      await dismissWhatsNew(ke.page);
      const open = ke.page.locator('#kn-rgc-open');
      await expect(open).toBeVisible();
      if (SHOTS) await open.locator('xpath=..').screenshot({ path: path.join(SHOTS, `coordinators-entry-${tag}.png`) });
      await open.click();
      const dialog = ke.page.locator('#kn-rgc-overlay .kn-rgc-dialog');
      await expect(dialog).toBeVisible();
      const dbox = await dialog.boundingBox();
      expect(dbox!.x).toBeGreaterThanOrEqual(0);
      expect(dbox!.x + dbox!.width).toBeLessThanOrEqual(width + 1);
      const dlook = await dialog.evaluate((el) => {
        const name = el.querySelector('.kn-rgc-name') as Element;
        return { bg: getComputedStyle(el).backgroundColor, name: getComputedStyle(name).color, ink: getComputedStyle(el.querySelector('.kn-rgc-intro') as Element).color };
      });
      expect(dlook.name).not.toBe(dlook.ink);
      if (dark) expect(dlook.bg).not.toBe('rgb(255, 255, 255)');
      await dialog.locator('#kn-rgc-search').pressSequentially('Regalia E2E', { delay: 20 });
      await expect(dialog.locator('#kn-rgc-results .kn-ac-item').first()).toBeVisible({ timeout: 10_000 });
      if (SHOTS) await ke.page.screenshot({ path: path.join(SHOTS, `coordinators-modal-${tag}.png`) });
      await ke.ctx.close();
    });
  }
}

/**
 * Every silhouette and garment at desktop and phone width, light and dark:
 * no sideways scroll, no two line labels overlapping, every label inside the
 * page. Screenshots go to ORK3_REGALIA_SHOTS when it is set.
 */
for (const width of [1280, 360]) {
  for (const dark of [false, true]) {
    test(`layout at ${width}px, ${dark ? 'dark' : 'light'}`, async ({ browser }) => {
      const { ctx, page, id } = await login(browser, U.owner, { width, height: 900, dark });
      // The Regalia entry on the player's own profile reads as a button in both themes.
      const entry = page.locator('#pn-regalia-btn');
      await expect(entry).toBeVisible();
      const look = await entry.evaluate((el) => { const cs = getComputedStyle(el); return { color: cs.color, bg: cs.backgroundColor }; });
      expect(look.color).not.toBe(look.bg);
      expect(look.color).not.toBe('rgb(99, 179, 237)'); // the global dark link color
      if (SHOTS && width === 1280) {
        fs.mkdirSync(SHOTS, { recursive: true });
        await page.locator('.pn-hero').screenshot({ path: path.join(SHOTS, `profile-hero-${dark ? 'dark' : 'light'}.png`) });
      }
      await openRegalia(page, id);
      if (SHOTS) fs.mkdirSync(SHOTS, { recursive: true });
      for (const shape of ['tapered', 'straight', 'curved', 'full']) {
        await pickShape(page, shape);
        for (const garment of ['head', 'hood', 'sash', 'belt', 'surcoat']) {
          await page.locator(`.rg-tab[data-garment="${garment}"]`).click();
          const problems = await page.evaluate(() => {
            const out: string[] = [];
            const doc = document.documentElement;
            if (doc.scrollWidth > window.innerWidth + 1) out.push(`scrollWidth ${doc.scrollWidth} > ${window.innerWidth}`);
            const labels = Array.from(document.querySelectorAll('.rg-labels.is-active .rg-mlabel')) as HTMLElement[];
            if (!labels.length) out.push('no labels found');
            const rects = labels.filter((l) => l.offsetParent !== null).map((l) => ({ k: l.dataset.key, r: l.getBoundingClientRect() }));
            for (let i = 0; i < rects.length; i++) {
              const a = rects[i].r;
              const box = document.getElementById('rg-area')!.getBoundingClientRect();
              if (a.left < box.left || a.right > box.right || a.right > window.innerWidth) out.push(`${rects[i].k} outside its card`);
              for (let j = i + 1; j < rects.length; j++) {
                const b = rects[j].r;
                if (a.left < b.right - 1 && b.left < a.right - 1 && a.top < b.bottom - 1 && b.top < a.bottom - 1) out.push(`${rects[i].k} overlaps ${rects[j].k}`);
              }
            }
            return out;
          });
          expect(problems, `${shape}/${garment}`).toEqual([]);
          if (SHOTS) {
            await page.locator('.rg-garment-area').screenshot({ path: path.join(SHOTS, `${width}-${dark ? 'dark' : 'light'}-${shape}-${garment}.png`) });
          }
        }
      }
      if (SHOTS) await page.screenshot({ path: path.join(SHOTS, `${width}-${dark ? 'dark' : 'light'}-page.png`), fullPage: true });
      // Leave the profile as the first test set it.
      await pickShape(page, 'curved');
      await ctx.close();
    });
  }
}
