/**
 * Regalia, end to end, on the local docker only.
 *
 * Set-up data is in regalia.setup.sql beside this file; the spec runs it before
 * its first test, so it repeats and survives a data reload. It goes to the local
 * `ork` database through `docker exec` (ORK3_REGALIA_DB_CONTAINER, default
 * ork3-php8-db). Accounts are regalia_e2e_* (password "password"), never the
 * user's own:
 *   owner     the player (park 7, kingdom 1)
 *   officer   park edit authority over park 7
 *   maker     a player of another kingdom
 *   stranger  a second player of another kingdom, the replacement maker
 *   coord     a player of kingdom 1, its regalia coordinator
 * Courts "Regalia E2E Court" (a Paragon, a Masterhood and a Noble Title line for
 * the owner, a Knighthood with a belt for the coordinator) and "Regalia E2E
 * Later Court".
 *
 * Run: ORK3_E2E_BASE_URL=http://127.0.0.1:19083/orkui/ npx --no-install playwright test tests/e2e/regalia.spec.ts --project=chromium
 * Screenshots of the layout sweep: add ORK3_REGALIA_SHOTS=<dir>.
 */
import { test, expect, Browser, Page, Locator } from '@playwright/test';
import { execFileSync } from 'child_process';
import * as fs from 'fs';
import * as path from 'path';

test.describe.configure({ mode: 'serial' });
test.setTimeout(180_000);

const DB = process.env.ORK3_REGALIA_DB_CONTAINER || 'ork3-php8-db';
const PASS = 'password';
const U = {
  owner: 'regalia_e2e_owner',
  officer: 'regalia_e2e_officer',
  maker: 'regalia_e2e_maker',
  stranger: 'regalia_e2e_stranger',
  coord: 'regalia_e2e_coord',
};
const MAKER = 'Regalia E2E Maker';
const SECOND = 'Regalia E2E Stranger';
const OWNER = 'Regalia E2E Owner & <Co>';
const COORD = 'Regalia E2E Coord <i>';
const SHOTS = process.env.ORK3_REGALIA_SHOTS || '';
const NOTICE = 'By entering measurements into this tool, you grant officers in your park and kingdom permission to see this information. '
  + 'If your measurements are needed for creation of any regalia, you also grant those officers permission to share this information with relevant crafters.';

/** Ids, filled from the set-up data. */
const ID = {} as Record<'owner' | 'maker' | 'stranger' | 'coord' | 'court' | 'later' | 'paragon' | 'master' | 'noble' | 'coordBelt', number>;
/** What the player saw before anything was sent. */
let before: { text: string; add: unknown; remove: unknown };

function db(sql: string): string {
  return execFileSync('docker', ['exec', '-i', DB, 'mariadb', '-uork', '-psecret', '-N', '-B', 'ork'], { input: sql, encoding: 'utf8' }).trim();
}
const num = (sql: string): number => parseInt(db(sql), 10);

test.beforeAll(() => {
  db(fs.readFileSync(path.join(__dirname, 'regalia.setup.sql'), 'utf8'));
  for (const who of ['owner', 'maker', 'stranger', 'coord'] as const) {
    ID[who] = num(`SELECT mundane_id FROM ork_mundane WHERE username = '${U[who]}'`);
  }
  ID.court = num("SELECT MIN(court_id) FROM ork_court WHERE name = 'Regalia E2E Court'");
  ID.later = num("SELECT MIN(court_id) FROM ork_court WHERE name = 'Regalia E2E Later Court'");
  const line = (ka: number) => num(`SELECT court_award_id FROM ork_court_award WHERE court_id = ${ID.court} AND kingdomaward_id = ${ka}`);
  ID.paragon = line(40);
  ID.master = line(1);
  ID.noble = line(52);
  ID.coordBelt = num(`SELECT item_id FROM ork_court_regalia_item WHERE court_award_id = ${line(17)}`);
});

async function dismissWhatsNew(page: Page) {
  const overlay = page.locator('#wn-overlay.wn-open');
  if (await overlay.count()) {
    await page.evaluate(() => { const w = window as any; if (typeof w.wnDismiss === 'function') { w.wnDismiss(); } });
    await expect(overlay).toHaveCount(0);
  }
}

async function go(page: Page, route: string) {
  await page.goto(`./index.php?Route=${route}`);
  await dismissWhatsNew(page);
}

async function login(browser: Browser, user: string, opts: { width?: number; dark?: boolean } = {}) {
  const ctx = await browser.newContext({ viewport: { width: opts.width ?? 1280, height: 900 } });
  await ctx.addInitScript((dark) => {
    try { localStorage.setItem('ork_theme', dark ? 'dark' : 'light'); } catch (e) { /* storage blocked */ }
    // The test accounts have no email: "Skip for now" on the recovery-email prompt.
    try { sessionStorage.setItem('emp_skipped', '1'); } catch (e) { /* storage blocked */ }
  }, !!opts.dark);
  const page = await ctx.newPage();
  const problems: string[] = [];
  // No native dialog, ever.
  page.on('dialog', (d) => { problems.push(d.type()); d.dismiss().catch(() => {}); });
  page.on('pageerror', (e) => problems.push(e.message));
  await page.goto('./index.php?Route=Login');
  await page.fill('input[name="username"]', user);
  await page.fill('input[name="password"]', PASS);
  await page.click('button[type="submit"], input[type="submit"]');
  await page.waitForURL(/Route=Player\/profile\/\d+/, { timeout: 20_000 });
  await dismissWhatsNew(page);
  const close = async () => {
    expect(problems.filter((p) => !/ResizeObserver/.test(p))).toEqual([]);
    await ctx.close();
  };
  return { ctx, page, close };
}

/** A regalia write from the signed-in page, answered as JSON. */
function post(page: Page, route: string, fields: Record<string, string> = {}) {
  return page.evaluate(async ([url, body]) => {
    const r = await fetch(url as string, { method: 'POST', credentials: 'same-origin', body: new URLSearchParams(body as Record<string, string>) });
    return r.json();
  }, [`index.php?Route=RegaliaAjax/${route}`, fields] as const);
}

/** Sizes saved or removed ('') as the owner, outside the page under test. */
async function ownerSaves(browser: Browser, fields: Record<string, string>) {
  const o = await login(browser, U.owner);
  const body: Record<string, string> = {};
  for (const [k, v] of Object.entries(fields)) body[`Fields[${k}]`] = v;
  expect((await post(o.page, `save/${ID.owner}`, body)).status).toBe(0);
  await o.close();
}

// ---- The player's editor --------------------------------------------------

const box = (page: Page) => page.locator('#rg-ed-input');
const chip = (page: Page, piece: string) => page.locator(`.rg-chip[data-piece="${piece}"]`);
const value = (page: Page, key: string) => page.locator(`.rg-item[data-measure="${key}"] .rg-value`);

async function openSize(page: Page, key: string) {
  await page.locator(`.rg-item[data-measure="${key}"] .rg-row-btn`).click();
  await expect(box(page)).toBeFocused();
}

async function saveSize(page: Page) {
  const reply = page.waitForResponse((r) => r.url().includes('RegaliaAjax/save'));
  await page.locator('#rg-ed-save').click();
  return (await reply).json();
}

async function typeSize(page: Page, key: string, text: string) {
  await openSize(page, key);
  await box(page).fill(text);
  return saveSize(page);
}

async function removeSize(page: Page, key: string) {
  await openSize(page, key);
  await page.locator('#rg-ed-remove').click();
  const question = await page.locator('#rg-ed-msg').innerText();
  const reply = page.waitForResponse((r) => r.url().includes('RegaliaAjax/save'));
  await page.locator('#rg-ed-msg button', { hasText: 'Remove' }).click();
  expect((await (await reply).json()).status).toBe(0);
  return question;
}

// ---- The planner ------------------------------------------------------------

async function openLine(page: Page, courtId: number, caid: number) {
  await go(page, `Court/detail/${courtId}`);
  await showLine(page, caid);
}

async function showLine(page: Page, caid: number) {
  await page.evaluate((id) => {
    if (!document.getElementById(`cp-aw-expand-${id}`)!.classList.contains('open')) (window as any).cpToggleAward(id);
  }, caid);
  await expect(page.locator(`#cp-rg-${caid} .cp-rg-head`)).toBeVisible();
}

const items = (page: Page, caid: number) => page.locator(`#cp-rg-${caid} .cp-rg-item`);
const item = (page: Page, caid: number, piece: string) =>
  items(page, caid).filter({ has: page.locator(`select[data-rg-field="Piece"] option[value="${piece}"]:checked`) });

/** Do something in the planner and wait for the write it makes. */
async function written(page: Page, url: RegExp, act: () => Promise<unknown>) {
  const reply = page.waitForResponse((r) => url.test(r.url()));
  await act();
  const json = await (await reply).json();
  expect(json.status, JSON.stringify(json)).toBe(0);
  return json;
}

async function addSuggested(page: Page, caid: number) {
  await written(page, /regalia_item_add/, () => page.locator(`#cp-rg-${caid} .cp-rg-suggest`).first().click());
}

async function nameMaker(page: Page, row: Locator, persona: string) {
  const search = row.locator('.cp-rg-maker');
  await search.fill('');
  await search.pressSequentially(persona.slice(0, 15), { delay: 20 });
  await written(page, /regalia_item_update/, () => row.locator('.cp-rg-drop .cp-ac-item', { hasText: persona }).first().click());
}

async function send(page: Page, row: Locator) {
  await row.locator('.cp-rg-send').click();
  await written(page, /RegaliaAjax\/send/, () => row.locator('.cp-rg-send-go').click());
  await expect(row.locator('.cp-rg-state')).toHaveAttribute('data-sent', 'open');
}

const workRows = (page: Page) => page.locator('#rg-work-table tr[data-assignment-id]', { hasText: OWNER });

// ---- The tests --------------------------------------------------------------

test('1. a new player is introduced and takes the three starter sizes', async ({ browser }) => {
  const { page, close } = await login(browser, U.owner);

  // The way in: Amtgard Preferences on My Amtgard.
  const card = page.locator('#pna-prefs-card #pna-regalia-pref');
  await expect(card).toContainText('Three sizes cover a circlet');
  await card.locator('#pna-regalia-go').click();
  await dismissWhatsNew(page);

  // The introduction, on a phone.
  await page.setViewportSize({ width: 390, height: 780 });
  await page.reload();
  await dismissWhatsNew(page);
  const intro = page.locator('#rg-intro .rg-intro');
  await expect(intro).toBeVisible();
  await expect(intro.locator('.rg-intro-notice')).toHaveText(NOTICE);
  const fits = await intro.evaluate((el) => { const r = el.getBoundingClientRect(); return r.left >= 0 && r.right <= innerWidth && r.top >= 0 && r.bottom <= innerHeight; });
  expect(fits).toBe(true);
  for (let i = 0; i < 8; i++) {
    await page.keyboard.press('Tab');
    expect(await page.evaluate(() => !!document.activeElement!.closest('#rg-intro'))).toBe(true);
  }
  await page.keyboard.press('Escape');
  await expect(intro).toBeHidden();
  await page.reload();
  await page.locator('#rg-intro-later').click();
  await expect(intro).toBeHidden();
  await page.reload();
  await expect(intro).toBeVisible();
  await page.setViewportSize({ width: 1280, height: 900 });

  await page.locator('#rg-start').click();
  await expect(page.locator('#rg-page')).toHaveAttribute('data-mode', 'guide');
  await expect(box(page)).toBeFocused();
  await box(page).pressSequentially('22 1/2');
  let reply = await saveSize(page);
  expect(reply.status).toBe(0);
  await expect(page.locator('#rg-result-text')).toContainText('Unlocked:');
  await expect(page.locator('#rg-result-text')).toContainText('circlet');
  // The second with a fraction button.
  await box(page).fill('30');
  await page.locator('#rg-ed-fracs [data-eighths="4"]').click();
  await expect(box(page)).toHaveValue('30');
  await expect(page.locator('#rg-ed-frac')).toHaveValue('1/2');
  // A typed decimal moves to the fraction box.
  await box(page).fill('30.5');
  await box(page).blur();
  await expect(box(page)).toHaveValue('30');
  await expect(page.locator('#rg-ed-frac')).toHaveValue('1/2');
  reply = await saveSize(page);
  expect(reply.unlocked).toContain('hood');
  await expect(page.locator('#rg-result-text')).toContainText('hood');
  await box(page).fill('62');
  reply = await saveSize(page);
  expect(reply.unlocked).toContain('sash');
  await expect(page.locator('#rg-finish-h')).toHaveText('That is the starter set.');
  await expect(page.locator('#rg-finish-ready')).toContainText(/circlet.*hood.*sash/);
  await expect(page.locator('#rg-finish-next')).toContainText('belt');

  await page.reload();
  await expect(page.locator('#rg-intro')).toHaveCount(0);
  await expect(value(page, 'head')).toContainText('22 1/2 in');
  await expect(page.locator('#rg-notice summary')).toHaveText('About This Tool: fit and privacy');
  await close();
});

test('2. an unusual value is kept and a unit slip is fixed with one tap', async ({ browser }) => {
  const { page, close } = await login(browser, U.owner);
  await go(page, `Regalia/profile/${ID.owner}`);

  let reply = await typeSize(page, 'shoulder_floor', '90');
  expect([reply.status, reply.question]).toEqual([2, 'range']);
  await expect(page.locator('#rg-ed-msg')).toContainText('90 in is unusual for this measurement.');
  const kept = page.waitForResponse((r) => r.url().includes('RegaliaAjax/save'));
  await page.locator('#rg-ed-msg button', { hasText: 'Keep 90 in' }).click();
  expect((await (await kept).json()).status).toBe(0);

  reply = await typeSize(page, 'chest', '100');
  expect([reply.status, reply.question, reply.suggest]).toEqual([2, 'unit', '100 cm']);
  const fixed = page.waitForResponse((r) => r.url().includes('RegaliaAjax/save'));
  await page.locator('#rg-ed-msg button', { hasText: 'Use 100 cm' }).click();
  expect((await (await fixed).json()).status).toBe(0);

  await page.reload();
  await expect(value(page, 'shoulder_floor')).toContainText('90 in');
  await expect(value(page, 'chest')).toContainText('39.37 in 100 cm');
  await close();
});

test('3. either route makes a belt ready, and removing a shared size updates each piece', async ({ browser }) => {
  const { page, close } = await login(browser, U.owner);
  await go(page, `Regalia/profile/${ID.owner}`);
  await expect(chip(page, 'belt')).toHaveAttribute('data-state', 'missing');

  expect((await typeSize(page, 'waist', '34')).status).toBe(0);
  await expect(chip(page, 'belt')).toHaveAttribute('data-state', 'ready');
  await removeSize(page, 'waist');
  await expect(chip(page, 'belt')).toHaveAttribute('data-state', 'missing');
  expect((await typeSize(page, 'belt_line', '38')).status).toBe(0);
  await expect(chip(page, 'belt')).toHaveAttribute('data-state', 'ready');

  const question = await removeSize(page, 'head');
  expect(question).toMatch(/circlet/i);
  expect(question).toMatch(/hood/i);
  await expect(chip(page, 'circlet')).toHaveAttribute('data-state', 'missing');
  await expect(chip(page, 'hood')).toHaveAttribute('data-state', 'missing');
  await expect(chip(page, 'sash')).toHaveAttribute('data-state', 'ready');
  expect((await typeSize(page, 'head', '22 1/2')).status).toBe(0);
  await expect(chip(page, 'hood')).toHaveAttribute('data-state', 'ready');
  await close();
});

test('4. the officer lists two pieces and names a maker, who sees nothing yet', async ({ browser }) => {
  const o = await login(browser, U.officer);
  await openLine(o.page, ID.court, ID.master);
  await addSuggested(o.page, ID.master);
  await expect(item(o.page, ID.master, 'hood')).toHaveCount(1);
  await o.page.locator(`#cp-rg-${ID.master} .cp-rg-add`).click();
  await o.page.locator(`#cp-rg-${ID.master} [data-rg="form-piece"]`).selectOption('sash');
  await written(o.page, /regalia_item_add/, () => o.page.locator(`#cp-rg-${ID.master} [data-rg="form-save"]`).click());
  await expect(items(o.page, ID.master)).toHaveCount(2);

  await nameMaker(o.page, item(o.page, ID.master, 'hood'), MAKER);
  await nameMaker(o.page, item(o.page, ID.master, 'sash'), MAKER);
  const note = item(o.page, ID.master, 'hood').locator('.cp-rg-note');
  await note.fill('Red wool, please');
  await written(o.page, /regalia_item_update/, () => note.blur());
  await expect(item(o.page, ID.master, 'hood').locator('.cp-rg-state')).toHaveAttribute('data-sent', 'none');
  await o.close();

  const m = await login(browser, U.maker);
  await go(m.page, 'Regalia/work');
  await expect(m.page.locator('#rg-work')).toContainText('No jobs right now.');
  await m.close();

  // What the player sees and hears now, to compare once a job exists.
  const p = await login(browser, U.owner);
  await go(p.page, `Regalia/profile/${ID.owner}`);
  const text = await p.page.locator('#rg-page').innerText();
  const add = await post(p.page, `addmaker/${ID.owner}`, { MakerId: String(ID.maker) });
  const remove = await post(p.page, `removemaker/${ID.owner}`, { MakerId: String(ID.maker) });
  before = { text, add, remove };
  await p.close();
});

test('5. sent, the maker sees one job, its sizes and the note', async ({ browser }) => {
  const o = await login(browser, U.officer);
  await openLine(o.page, ID.court, ID.master);
  await send(o.page, item(o.page, ID.master, 'hood'));
  await o.close();

  const m = await login(browser, U.maker);
  await expect(m.page.locator('#pna-regalia-work')).toContainText('Regalia work: 1 open job');
  await go(m.page, 'Regalia/work');
  await expect(workRows(m.page)).toHaveCount(1);
  await expect(workRows(m.page)).toContainText('Red wool, please');
  await expect(workRows(m.page)).toContainText('Regalia E2E Court');
  await workRows(m.page).locator('a', { hasText: 'Open sheet' }).click();
  await expect(m.page.locator('.rg-surprise')).toBeVisible();
  await expect(m.page.locator('.rg-tomake li')).toHaveCount(1);
  await expect(m.page.locator('.rg-tomake')).toContainText('Red wool, please');
  const sizes = await m.page.locator('.rg-sizes tr[data-measure]').evaluateAll((rows) => rows.map((r) => r.getAttribute('data-measure')));
  expect(sizes.sort()).toEqual(['head', 'hood_drape']);
  await m.close();
});

test('6. the player cannot tell that the job exists', async ({ browser }) => {
  const p = await login(browser, U.owner);
  await go(p.page, `Regalia/profile/${ID.owner}`);
  expect(await p.page.locator('#rg-page').innerText()).toBe(before.text);
  expect(await post(p.page, `addmaker/${ID.owner}`, { MakerId: String(ID.maker) })).toEqual(before.add);
  expect(await post(p.page, `removemaker/${ID.owner}`, { MakerId: String(ID.maker) })).toEqual(before.remove);
  await p.close();
});

test('7. started, ask, done: the planner follows and access ends', async ({ browser }) => {
  const m = await login(browser, U.maker);
  await go(m.page, 'Regalia/work');
  await Promise.all([m.page.waitForEvent('load'), workRows(m.page).locator('.rg-work-started').click()]);
  await expect(workRows(m.page)).toContainText('In progress');

  const o = await login(browser, U.officer);
  await openLine(o.page, ID.court, ID.master);
  const status = item(o.page, ID.master, 'hood').locator('select[data-rg-field="Status"]');
  await expect(status).toHaveValue('4');

  await ownerSaves(browser, { hood_drape: '' });
  await go(m.page, 'Regalia/work');
  await Promise.all([m.page.waitForEvent('load'), workRows(m.page).locator('.rg-work-ask').click()]);
  await expect(workRows(m.page)).toContainText('Asked for sizes');
  expect(num("SELECT COUNT(*) FROM ork_notification n JOIN ork_mundane u USING (mundane_id) WHERE u.username = 'regalia_e2e_officer' AND n.type = 'regalia_ask'")).toBe(1);

  await workRows(m.page).locator('.rg-work-done').click();
  await expect(workRows(m.page).locator('.rg-confirm')).toContainText('Finished? You will no longer see these sizes.');
  await Promise.all([m.page.waitForEvent('load'), workRows(m.page).locator('.rg-confirm-yes').click()]);
  await expect(workRows(m.page)).toHaveCount(0);
  await go(m.page, `Regalia/profile/${ID.owner}`);
  await expect(m.page.locator('body')).toContainText('This job is no longer shared with you.');

  await openLine(o.page, ID.court, ID.master);
  await expect(status).toHaveValue('2');
  await ownerSaves(browser, { hood_drape: '30 1/2' });
  await m.close();
  await o.close();
});

test('8. a changed maker loses access, and the job follows the line to another court', async ({ browser }) => {
  const o = await login(browser, U.officer);
  await openLine(o.page, ID.court, ID.master);
  await send(o.page, item(o.page, ID.master, 'sash'));

  const m = await login(browser, U.maker);
  await go(m.page, 'Regalia/work');
  await expect(workRows(m.page)).toHaveCount(1);

  await nameMaker(o.page, item(o.page, ID.master, 'sash'), SECOND);
  await go(m.page, `Regalia/profile/${ID.owner}`);
  await expect(m.page.locator('body')).toContainText('This job is no longer shared with you.');
  await send(o.page, item(o.page, ID.master, 'sash'));

  await o.page.locator(`#cp-aw-${ID.master} .cp-move-court-btn`).click();
  await o.page.locator('#cp-move-target').selectOption(String(ID.later));
  await written(o.page, /move_award/, () => o.page.locator('[data-cp-ok]').click());
  await expect(o.page.locator(`#cp-aw-${ID.master}`)).toHaveCount(0);

  const s = await login(browser, U.stranger);
  await go(s.page, 'Regalia/work');
  await expect(workRows(s.page)).toHaveCount(1);
  await expect(workRows(s.page)).toContainText('Regalia E2E Later Court');
  await m.close();
  await s.close();
  await o.close();
});

test('9. printed court sheets name the pieces and show no sizes', async ({ browser }) => {
  const o = await login(browser, U.officer);
  await go(o.page, `Court/detail/${ID.later}`);
  await o.page.locator('#cp-script-btn').click();
  const sheets = o.page.locator('#cp-script-body');
  await expect(sheets).toContainText('Hood');
  await expect(sheets).toContainText('Sash');
  const text = (await sheets.textContent()) || '';
  for (const size of ['22 1/2', '30 1/2', 'Sash loop', 'Around your', 'Shoulder to shoulder']) {
    expect(text).not.toContain(size);
  }
  await o.close();
});

test('10. the desk leaves out the viewer\'s own item and does not count their own work as unsent', async ({ browser }) => {
  const o = await login(browser, U.officer);
  await openLine(o.page, ID.court, ID.noble);
  await addSuggested(o.page, ID.noble);

  const c = await login(browser, U.coord);
  await go(c.page, `Regalia/profile/${ID.coord}`);
  await c.page.locator('#rg-intro-later').click();
  await c.page.locator('a', { hasText: 'Regalia Desk' }).click();
  await dismissWhatsNew(c.page);

  const count = async (key: string) => parseInt(await c.page.locator(`.rg-counts [data-count="${key}"] strong`).innerText(), 10);
  const circlet = num(`SELECT item_id FROM ork_court_regalia_item WHERE court_award_id = ${ID.noble}`);
  const table = c.page.locator('#rg-desk-table');
  await expect(c.page.locator('#rg-desk')).not.toContainText(COORD);
  await expect(c.page.locator(`[data-item-id="${ID.coordBelt}"]`)).toHaveCount(0);
  const search = c.page.locator('#rg-desk-table_filter input');
  const row = async () => {
    if (await search.count()) await search.fill(OWNER);
    return table.locator(`tr[data-item-id="${circlet}"]`);
  };
  await expect(await row()).toContainText('Needs a maker');
  const needs = await count('NeedsMaker');
  const unsent = await count('NotSent');

  // The officer names the coordinator as its maker.
  await openLine(o.page, ID.court, ID.noble);
  await nameMaker(o.page, items(o.page, ID.noble).first(), COORD);

  await c.page.reload();
  expect(await count('NeedsMaker')).toBe(needs - 1);
  expect(await count('NotSent')).toBe(unsent);
  const mine = await row();
  await mine.locator('.rg-desk-send', { hasText: 'Add to my work list' }).click();
  await Promise.all([c.page.waitForEvent('load'), mine.locator('.rg-confirm-yes').click()]);
  await expect(await row()).toContainText('On your work list');
  await expect(c.page.locator('#rg-desk')).toContainText(/\d+ of \d+ active players have given the starter sizes\./);

  // The park officer's way in.
  await go(o.page, 'Park/profile/7');
  await expect(o.page.locator('a[href*="Regalia/desk/park/7"]')).toHaveCount(1);
  await go(o.page, 'Regalia/desk/park/7');
  await expect(o.page.locator('#rg-desk')).toContainText(COORD);
  await c.close();
  await o.close();
});

test('11. no regalia screen scrolls sideways, on any width or theme', async ({ browser }) => {
  if (SHOTS) fs.mkdirSync(SHOTS, { recursive: true });
  const screens: Array<{ name: string; user: string; route: () => string; ready: string; prepare?: (page: Page) => Promise<void> }> = [
    { name: 'player', user: U.owner, route: () => `Regalia/profile/${ID.owner}`, ready: '#rg-shelf' },
    { name: 'sheet', user: U.stranger, route: () => `Regalia/profile/${ID.owner}`, ready: '.rg-tomake' },
    { name: 'work', user: U.stranger, route: () => 'Regalia/work', ready: '#rg-work-table' },
    { name: 'desk', user: U.coord, route: () => 'Regalia/desk/kingdom/1', ready: '#rg-desk-table' },
    { name: 'planner', user: U.officer, route: () => `Court/detail/${ID.later}`, ready: `#cp-aw-${ID.master}`, prepare: (page) => showLine(page, ID.master) },
  ];
  const problems: string[] = [];
  for (const screen of screens) {
    for (const dark of [false, true]) {
      const s = await login(browser, screen.user, { dark });
      for (const width of [320, 390, 1280]) {
        await s.page.setViewportSize({ width, height: 800 });
        await go(s.page, screen.route());
        await expect(s.page.locator(screen.ready).first()).toBeVisible();
        if (screen.prepare) await screen.prepare(s.page);
        const over = await s.page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
        if (over > 0) problems.push(`${screen.name} ${width}px ${dark ? 'dark' : 'light'}: ${over}px wider than the screen`);
        if (SHOTS) await s.page.screenshot({ path: path.join(SHOTS, `${screen.name}-${width}-${dark ? 'dark' : 'light'}.png`), fullPage: true });
      }
      await s.close();
    }
  }
  expect(problems).toEqual([]);
});

test('12. a send goes only to the maker the officer was shown', async ({ browser }) => {
  const o = await login(browser, U.officer);
  await openLine(o.page, ID.court, ID.paragon);
  if (!(await items(o.page, ID.paragon).count())) await addSuggested(o.page, ID.paragon);
  const row = items(o.page, ID.paragon).first();
  const id = Number(await row.getAttribute('data-item-id'));
  await nameMaker(o.page, row, MAKER);
  await row.locator('.cp-rg-send').click();
  await expect(row.locator('.cp-rg-ask')).toContainText(`${MAKER} will see`);
  // Unsaved text holds the piece as it is on screen while a peer changes its maker.
  await row.locator('.cp-rg-note').pressSequentially('Blue');
  db(`UPDATE ork_court_regalia_item SET maker_id = ${ID.stranger} WHERE item_id = ${id};
      UPDATE ork_court_award SET regalia_maker_id = ${ID.stranger}, row_version = row_version + 1 WHERE court_award_id = ${ID.paragon};`);
  const poll = o.page.waitForResponse((r) => r.url().includes('court_state'));
  await o.page.evaluate(() => (window as any).cpHeartbeatPoll(false));
  await poll;
  await o.page.waitForTimeout(300);
  await expect(row.locator('.cp-rg-ask')).toContainText(`${MAKER} will see`);

  const reply = o.page.waitForResponse((r) => /RegaliaAjax\/send/.test(r.url()));
  await row.locator('.cp-rg-send-go').click();
  expect((await (await reply).json()).status).toBe(9);
  expect(num(`SELECT COUNT(*) FROM ork_regalia_assignment WHERE item_id = ${id}`)).toBe(0);
  await o.close();
});

test('13. settling every line at once leaves a way back, and a job needs its piece chosen', async ({ browser }) => {
  const o = await login(browser, U.officer, { width: 390 });
  const errors: string[] = [];
  o.page.on('pageerror', (e) => errors.push(e.message));
  // Lines with nothing chosen again, whatever the earlier tests left.
  db(`DELETE i FROM ork_court_regalia_item i JOIN ork_court_award ca USING (court_award_id) WHERE ca.court_id = ${ID.court} AND ca.mundane_id = ${ID.owner};
      UPDATE ork_court_award SET regalia_status = 0, regalia_maker_id = NULL, row_version = row_version + 1 WHERE court_id = ${ID.court} AND mundane_id = ${ID.owner};`);
  await go(o.page, `Court/detail/${ID.court}`);
  // On a phone the guide starts closed, or the awards are several screens down.
  await expect(o.page.locator('#cp-about')).not.toHaveAttribute('open', /.*/);
  await o.page.locator('button.cp-view-tab', { hasText: 'Resource Planning' }).click();
  await o.page.locator('[data-rp-filter="undecided"]').click();
  await o.page.locator('[data-rgk="bulk-add_suggested"]').click();
  await written(o.page, /regalia_bulk/, () => o.page.locator('[data-rgk="bulk-go"]').click());
  const empty = o.page.locator('.cp-rp-nomatch');
  await expect(empty).toContainText('Regalia is settled on every line.');
  await expect(o.page.locator('.cp-rp-bulk')).toHaveCount(0);
  await empty.locator('button', { hasText: 'Show all lines' }).click();
  await expect(o.page.locator('.cp-rp-item').first()).toBeVisible();

  // The officer's own form on the player's sheet: a maker alone is not a job.
  await go(o.page, `Regalia/profile/${ID.owner}`);
  const give = o.page.locator('#rg-assign-btn');
  await o.page.locator('#rg-assign-search').pressSequentially(MAKER, { delay: 20 });
  await o.page.locator('#rg-assign-results .kn-ac-item', { hasText: MAKER }).click();
  await expect(give).toBeDisabled();
  await o.page.locator('#rg-assign-piece').selectOption('hood');
  await expect(give).toBeEnabled();
  expect(errors).toEqual([]);
  await o.close();
});

test('14. six court cards fit one printed page', async ({ browser }) => {
  const o = await login(browser, U.officer);
  await go(o.page, `Court/detail/${ID.court}`);
  await o.page.evaluate(() => { window.print = () => {}; });
  await o.page.locator('#cp-script-btn').click();
  await o.page.locator('button:visible', { hasText: 'Court Cards' }).click();
  await o.page.evaluate(() => {
    const page = document.querySelector('.cp-card-page')!;
    while (page.children.length < 6) page.appendChild(page.children[0].cloneNode(true));
    document.body.classList.add('cp-print-cards');
  });
  const pdf = (await o.page.pdf({ preferCSSPageSize: true })).toString('latin1');
  expect(pdf.match(/\/Type\s*\/Page\b/g)?.length).toBe(1);
  await o.close();
});
