/**
 * IMP (photo library + post studio), end to end on the local docker dev DB.
 *
 * One photo goes the whole way through the UI:
 *   1. a park officer uploads it to their park (all four attestations);
 *   2. asks to share it up to the kingdom;
 *   3. a kingdom officer approves the share from the kingdom's Queues page;
 *   4. the photo is now found from a sibling park's library (it was not before);
 *   5. the uploader opens it in the studio and downloads it ("*-ig_portrait.jpg");
 *   6. the uploader reports it as showing a minor, and it drops out of library
 *      search at once, for both the park and the sibling park.
 * Then the ImpAjax gates (CSRF token, logged out, IMP off, a member on an
 * officer-only action), and a second, credit-required photo: the studio locks its
 * credit and captions it, and the kingdom officer takes it down directly.
 * Plus the entry points: the Marketing button on the kingdom and park pages for
 * officers once IMP is on, the kingdom's "Marketing (IMP)" Admin Tasks entry
 * while it is off, and no Marketing button for a plain player.
 *
 * Accounts come from the environment only; with any of these unset the whole
 * spec skips. They are dedicated local test accounts on the docker dev DB, with
 * a dev-only password. Pick and set them up with
 *   docker exec -e DEV_TIERS=imp -e DEV_PARK=<park id> ork3-php8-app \
 *     php /var/www/ork.amtgard.com/db-migrations/dev-set-test-logins.php
 * which prints the exports below (see tests/e2e/README.md):
 *   ORK3_E2E_IMP_PARK_OFFICER     username with CREATE on the park
 *   ORK3_E2E_IMP_KINGDOM_OFFICER  username with CREATE on the park's kingdom
 *   ORK3_E2E_IMP_PLAYER           username of a plain player of the park
 *   ORK3_E2E_PASSWORD             their shared local password
 *   ORK3_E2E_IMP_KINGDOM, ORK3_E2E_IMP_PARK, ORK3_E2E_IMP_SIBLING_PARK
 *                                 the kingdom id, the park id, and another park of
 *                                 the same kingdom
 * Player ids are looked up from the usernames at run time.
 *
 * Set-up and clean-up touch the DB directly (there is no UI to delete a photo's
 * rows or the audit trail), through ORK3_E2E_IMP_DB (default: docker exec into
 * ork3-php8-db, database `ork`) and ORK3_E2E_IMP_APP (default: docker exec into
 * ork3-php8-app, for leftover files). The spec turns IMP on for the kingdom
 * itself, through the kingdom officer's own setenabled, and afterwards removes
 * exactly what it made: its photo (titled "E2E IMP <run stamp>") with its
 * shares, takedowns, tags and files, the kingdom's enable row (only if the
 * kingdom was off when the run started), and the Imp:: audit rows its accounts
 * wrote during the run.
 *
 * Run:  npx playwright test tests/e2e/imp.spec.ts --project=chromium
 */
import { test, expect, Browser, BrowserContext, Page } from '@playwright/test';
import { execSync } from 'child_process';

test.describe.configure({ mode: 'serial' });
test.setTimeout(120_000);

const PASS = process.env.ORK3_E2E_PASSWORD || '';
const PARK_OFFICER = process.env.ORK3_E2E_IMP_PARK_OFFICER || '';
const KINGDOM_OFFICER = process.env.ORK3_E2E_IMP_KINGDOM_OFFICER || '';
const PLAYER = process.env.ORK3_E2E_IMP_PLAYER || '';
const K = parseInt(process.env.ORK3_E2E_IMP_KINGDOM || '0', 10);
const P = parseInt(process.env.ORK3_E2E_IMP_PARK || '0', 10);
const SIB = parseInt(process.env.ORK3_E2E_IMP_SIBLING_PARK || '0', 10);
const USERNAME = /^[A-Za-z0-9_.@-]+$/;
const READY = !!PASS && [PARK_OFFICER, KINGDOM_OFFICER, PLAYER].every((u) => USERNAME.test(u)) && K > 0 && P > 0 && SIB > 0;
test.skip(!READY, 'Set ORK3_E2E_IMP_PARK_OFFICER, ORK3_E2E_IMP_KINGDOM_OFFICER, ORK3_E2E_IMP_PLAYER, '
  + 'ORK3_E2E_PASSWORD, ORK3_E2E_IMP_KINGDOM, ORK3_E2E_IMP_PARK and ORK3_E2E_IMP_SIBLING_PARK '
  + '(DEV_TIERS=imp db-migrations/dev-set-test-logins.php prints them; see tests/e2e/README.md)');
const DB = process.env.ORK3_E2E_IMP_DB || 'docker exec -i ork3-php8-db mariadb -uroot -proot -N -B ork';
const APP = process.env.ORK3_E2E_IMP_APP || 'docker exec ork3-php8-app';
const ASSETS = process.env.ORK3_E2E_IMP_ASSETS || '/var/www/ork.amtgard.com/assets/imp';

const STAMP = new Date().toISOString().slice(5, 19).replace(/[-T:]/g, '');
const TITLE = `E2E IMP ${STAMP}`;
/** The Marketing button on a Kingdom or Park profile (old Imp/index links included), and nothing else. */
const MARKETING_BTN = 'a.imp-mkt-btn, a[href*="Route=Imp/home"], a[href*="Route=Imp/index"]';

function sql(q: string): string {
  return execSync(DB, { input: q, encoding: 'utf8' }).trim();
}

/** The player id behind a username (validated against USERNAME before it reaches SQL). */
function mundaneId(username: string): number {
  if (!USERNAME.test(username)) throw new Error(`not a username: ${username}`);
  const id = parseInt(sql(`SELECT mundane_id FROM ork_mundane WHERE username = '${username}' LIMIT 1`) || '0', 10);
  if (!id) throw new Error(`no player with username ${username} in the dev DB`);
  return id;
}

const run = {
  auditFrom: 0,
  wasEnabled: false,
  actorIds: [] as number[],
  photoId: 0,
  /** The plain player, while the gate test has them as a member of the park (cleared in afterAll too). */
  grantedPlayer: 0,
};

async function login(browser: Browser, username: string): Promise<{ ctx: BrowserContext; page: Page; uid: number }> {
  const ctx = await browser.newContext({ viewport: { width: 1280, height: 900 }, acceptDownloads: true });
  const page = await ctx.newPage();
  await page.goto('./index.php?Route=Login');
  await page.fill('input[name="username"]', username);
  await page.fill('input[name="password"]', PASS);
  await page.click('button[type="submit"], input[type="submit"]');
  await page.waitForURL(/Route=Player\/profile\/\d+/, { timeout: 20_000 });
  const uid = mundaneId(username);
  expect(page.url()).toContain(`Player/profile/${uid}`);
  await dismissWhatsNew(page);
  return { ctx, page, uid };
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

/** POST an ImpAjax action from an IMP page, with that page's CSRF token. */
async function impAjax(page: Page, action: string, fields: Record<string, string>): Promise<any> {
  return page.evaluate(async ({ action, fields }) => {
    const c = (window as any).ImpConfig;
    const res = await fetch(c.uir + 'ImpAjax/' + action, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-CSRF-Token': c.csrf },
      body: new URLSearchParams(fields).toString(),
    });
    return res.json();
  }, { action, fields });
}

/** Library search from the page's own scope, through the same action the grid uses. */
async function searchTotal(page: Page, q: string): Promise<number> {
  const r = await impAjax(page, 'search', { scope: await page.evaluate(() => (window as any).ImpConfig.scope), q, page: '1', per: '48' });
  expect(r.status, JSON.stringify(r)).toBe(0);
  return r.total;
}

/** A 1600×1200 JPEG drawn in the browser: no real photo, no people. */
async function fixtureJpeg(page: Page): Promise<Buffer> {
  const b64 = await page.evaluate(() => {
    const c = document.createElement('canvas');
    c.width = 1600; c.height = 1200;
    const x = c.getContext('2d')!;
    const g = x.createLinearGradient(0, 0, 1600, 1200);
    g.addColorStop(0, '#14285a'); g.addColorStop(1, '#2f855a');
    x.fillStyle = g; x.fillRect(0, 0, 1600, 1200);
    x.fillStyle = '#f2c230'; x.beginPath(); x.arc(800, 600, 260, 0, Math.PI * 2); x.fill();
    return c.toDataURL('image/jpeg', 0.9).split(',')[1];
  });
  return Buffer.from(b64, 'base64');
}

let officer: { ctx: BrowserContext; page: Page; uid: number };
let kingdom: { ctx: BrowserContext; page: Page; uid: number };

test.beforeAll(async ({ browser }) => {
  run.auditFrom = parseInt(sql('SELECT COALESCE(MAX(danger_audit_id),0) FROM ork_danger_audit') || '0', 10);
  run.wasEnabled = sql(`SELECT COUNT(*) FROM ork_imp_enabled WHERE kingdom_id = ${K}`) !== '0';
  // Separation of duties only gets tested when the three roles are three different
  // people and the player starts with no IMP grant: fail loudly otherwise.
  const ids = [PARK_OFFICER, KINGDOM_OFFICER, PLAYER].map(mundaneId);
  expect(new Set(ids).size, `the park officer, kingdom officer and player must be different people (${ids.join(', ')}); `
    + 're-run DEV_TIERS=imp db-migrations/dev-set-test-logins.php').toBe(3);
  expect(sql(`SELECT COUNT(*) FROM ork_imp_member WHERE mundane_id = ${ids[2]}`),
    `the player ${PLAYER} already holds an IMP grant; pick another with dev-set-test-logins.php`).toBe('0');
  officer = await login(browser, PARK_OFFICER);
  kingdom = await login(browser, KINGDOM_OFFICER);
  run.actorIds = [officer.uid, kingdom.uid];
});

test.afterAll(async () => {
  if (!READY) return;
  // Through the app first: removing the open report deletes the photo's files.
  try {
    if (run.photoId && kingdom) {
      await kingdom.page.goto(`./index.php?Route=Imp/access/k${K}`);
      const q = await impAjax(kingdom.page, 'queue', { scope: `p${P}` });
      for (const t of (q.takedowns || []).filter((t: any) => t.PhotoId === run.photoId)) {
        await impAjax(kingdom.page, 'takedowndecide', { takedown_id: String(t.TakedownId), outcome: 'remove', note: 'E2E clean-up' });
      }
    }
  } catch (e) { console.log('NOTE: in-app removal failed, falling back to file delete: ' + e); }

  const ids = sql(`SELECT imp_photo_id FROM ork_imp_photo WHERE title LIKE '${TITLE}%'`).split(/\s+/).filter(Boolean).map(Number);
  for (const id of ids) {
    const key = sql(`SELECT file_key FROM ork_imp_photo WHERE imp_photo_id = ${id}`);
    if (/^[0-9a-f]{32}$/.test(key)) {
      execSync(`${APP} find ${ASSETS} -name '${key}*' -delete`);
    }
    sql(`DELETE FROM ork_imp_photo_tag WHERE imp_photo_id = ${id};
         DELETE FROM ork_imp_share WHERE imp_photo_id = ${id};
         DELETE FROM ork_imp_takedown WHERE imp_photo_id = ${id};
         DELETE FROM ork_imp_photo WHERE imp_photo_id = ${id};`);
  }
  if (!run.wasEnabled) {
    sql(`DELETE FROM ork_imp_enabled WHERE kingdom_id = ${K}`);
  }
  if (run.grantedPlayer) {
    sql(`DELETE FROM ork_imp_member WHERE kingdom_id = ${K} AND park_id = ${P} AND mundane_id = ${run.grantedPlayer}`);
  }
  if (run.actorIds.length) {
    sql(`DELETE FROM ork_danger_audit WHERE danger_audit_id > ${run.auditFrom}
           AND method_call LIKE 'Imp::%' AND by_whom_id IN (${run.actorIds.join(',')})`);
  }
  await officer?.ctx.close();
  await kingdom?.ctx.close();
});

test('while IMP is off: the kingdom officer is offered the switch, no Marketing buttons', async () => {
  test.skip(run.wasEnabled, `kingdom ${K} already has IMP on; the off-state checks need it off`);
  await kingdom.page.goto(`./index.php?Route=Kingdom/profile/${K}`);
  await expect(kingdom.page.locator('.kn-hero-actions').locator(MARKETING_BTN)).toHaveCount(0);
  await expect(kingdom.page.locator(`#kn-tab-admin a[href*="Imp/access/k${K}"]`)).toHaveCount(1);
  await expect(kingdom.page.locator('#kn-tab-admin h5', { hasText: /^\s*Marketing\s*$/ })).toHaveCount(1);

  // A park officer can't turn it on, so the park page offers nothing.
  await officer.page.goto(`./index.php?Route=Park/profile/${P}`);
  await expect(officer.page.locator('a[href*="Route=Imp/"]')).toHaveCount(0);
});

test('the kingdom officer turns IMP on from the access page', async () => {
  await kingdom.page.goto(`./index.php?Route=Imp/access/k${K}`);
  const r = await impAjax(kingdom.page, 'setenabled', { scope: `k${K}`, enabled: '1' });
  expect(r).toEqual({ status: 0, enabled: true });

  await kingdom.page.goto(`./index.php?Route=Kingdom/profile/${K}`);
  // The Marketing buttons go to the home page (spec §9, an intended change).
  const btn = kingdom.page.locator(`.kn-hero-actions a[href*="Imp/home/k${K}"]`);
  await expect(btn).toContainText('Marketing');
  await expect(kingdom.page.locator(`#kn-tab-admin a[href*="Imp/access/k${K}"]`)).toHaveCount(0);

  await officer.page.goto(`./index.php?Route=Park/profile/${P}`);
  await officer.page.locator(`.pk-hero-actions a[href*="Imp/home/p${P}"]`).click();
  await expect(officer.page).toHaveURL(new RegExp(`Route=Imp/home/p${P}`));
  await officer.page.goto(`./index.php?Route=Imp/index/p${P}`);
  await expect(officer.page.locator('.imp-rule')).toContainText('Photos may never show anyone under 18.');
  // The Marketing shell: the two-level nav (no old tab strip) and the "Working for" switcher.
  await expect(officer.page.locator('#imp-suite-nav')).toHaveCount(1);
  await expect(officer.page.locator('.imp-tabs')).toHaveCount(0);
  await expect(officer.page.locator('.imp-scope')).toContainText('Working for');
});

test('a plain player sees no Marketing button', async ({ browser }) => {
  let player: { ctx: BrowserContext; page: Page; uid: number } | null = null;
  try {
    player = await login(browser, PLAYER);
  } catch (e) {
    test.skip(true, `could not log in as ${PLAYER}; set ORK3_E2E_IMP_PLAYER to a plain player with the local password`);
  }
  try {
    await player!.page.goto(`./index.php?Route=Park/profile/${P}`);
    await expect(player!.page.locator('.pk-hero-actions')).toHaveCount(1);
    // Only the Marketing button: the public Press, Downloads and Brand links (spec §7.10) may show for anyone.
    await expect(player!.page.locator(MARKETING_BTN)).toHaveCount(0);
    await player!.page.goto(`./index.php?Route=Kingdom/profile/${K}`);
    await expect(player!.page.locator(MARKETING_BTN)).toHaveCount(0);
    await player!.page.goto(`./index.php?Route=Imp/index/p${P}`);
    await expect(player!.page.getByRole('alert')).toContainText('You do not have access');
  } finally {
    await player?.ctx.close();
  }
});

/** Upload a credit-required photo to park P through the upload form; returns its id. */
async function uploadViaUi(page: Page, title: string): Promise<number> {
  await page.goto(`./index.php?Route=Imp/upload/p${P}`);
  await page.setInputFiles('#imp-file', { name: 'e2e-imp.jpg', mimeType: 'image/jpeg', buffer: await fixtureJpeg(page) });
  await expect(page.locator('#imp-preview-wrap')).toBeVisible();
  await page.fill('#imp-title', title);
  await page.check('input[name="imp-who"][value="1"]');
  await expect(page.locator('#imp-credit')).not.toHaveValue('');
  await page.check('input[name="imp-creq"][value="1"]');
  const boxes = page.locator('input[name="imp-attest"]');
  await expect(boxes).toHaveCount(4);
  for (let i = 0; i < 3; i++) await boxes.nth(i).check();
  await expect(page.locator('#imp-submit')).toBeDisabled();
  await boxes.nth(3).check();
  await expect(page.locator('#imp-submit')).toBeEnabled();
  await page.click('#imp-submit');
  await page.waitForURL(/Route=Imp\/index\/p\d+.*&photo=\d+/, { timeout: 30_000 });
  const id = parseInt(page.url().match(/photo=(\d+)/)![1], 10);
  expect(id).toBeGreaterThan(0);
  return id;
}

/** POST an ImpAjax action with Playwright's request API (no page script), from a context's cookies. */
async function rawAjax(ctx: BrowserContext, uir: string, action: string, fields: Record<string, string>,
  headers: Record<string, string> = {}): Promise<any> {
  const res = await ctx.request.post(uir + 'ImpAjax/' + action, { form: fields, headers });
  expect(res.status()).toBe(200);
  return res.json();
}

test('upload with all four attestations', async () => {
  const page = officer.page;
  run.photoId = await uploadViaUi(page, TITLE);
  expect(sql(`SELECT CONCAT(release_version,'/',credit_required,'/',status) FROM ork_imp_photo WHERE imp_photo_id = ${run.photoId}`))
    .toBe('amr-1.0/1/active');
});

test('request share up; the sibling park cannot see it yet', async () => {
  const page = officer.page;
  await page.goto(`./index.php?Route=Imp/index/p${P}&photo=${run.photoId}`);
  await page.locator('[data-act="share"]').click();
  await expect(page.locator('#imp-panel-status')).toContainText('Share request sent');
  await expect(page.locator('.imp-pending-note')).toBeVisible();

  await kingdom.page.goto(`./index.php?Route=Imp/index/p${SIB}`);
  expect(await searchTotal(kingdom.page, TITLE)).toBe(0);
});

test('the kingdom officer approves the share from the Queues page', async () => {
  const page = kingdom.page;
  await page.goto(`./index.php?Route=Imp/queues/k${K}`);
  const row = page.locator('#imp-shares tr', { hasText: TITLE });
  await expect(row).toHaveCount(1);
  await row.locator('[data-act="approve"]').click();
  await expect(page.locator('#imp-shares-msg')).toContainText('is approved');
  expect(sql(`SELECT status FROM ork_imp_share WHERE imp_photo_id = ${run.photoId}`)).toBe('approved');
});

test('the photo is now visible from a sibling park', async () => {
  const page = kingdom.page;
  await page.goto(`./index.php?Route=Imp/index/p${SIB}`);
  await page.fill('#imp-q', TITLE);
  await expect(page.locator('#imp-grid .imp-tile', { hasText: TITLE })).toHaveCount(1, { timeout: 15_000 });
});

test('open the studio and download the Instagram portrait', async () => {
  const page = officer.page;
  await page.goto(`./index.php?Route=Imp/studio/p${P}&photo=${run.photoId}`);
  await expect(page.locator('h1.rp-header-title')).toHaveText('Posts');
  await page.locator('[data-purpose="photo"]').click();   // "What is your post for?": Just a photo
  const dl = page.locator('#imp-dl');
  await expect(dl).toBeEnabled({ timeout: 30_000 });
  const [download] = await Promise.all([
    page.waitForEvent('download', { timeout: 60_000 }),
    dl.click(),
  ]);
  expect(download.suggestedFilename()).toMatch(/-ig_portrait\.jpg$/);
});

test('a minor report hides the photo from library search at once', async () => {
  const page = officer.page;
  await page.goto(`./index.php?Route=Imp/index/p${P}&photo=${run.photoId}`);
  await page.locator('[data-act="report"]').click();
  await page.check('input[name="imp-rep-reason"][value="minor"]');
  await page.locator('#imp-panel-form button[type="submit"]').click();
  await expect(page.locator('#imp-lib-status')).toContainText('is hidden everywhere');
  await expect(page.locator(`#imp-grid .imp-tile[data-id="${run.photoId}"]`)).toHaveCount(0);

  // My reports is the small link under the filters; it opens in place and lists the report.
  const myReports = page.locator('a.imp-reports-link');
  await myReports.click();
  await expect(myReports).toHaveAttribute('aria-current', 'page');
  await expect(page.locator('#imp-myreports')).toBeVisible();
  await expect(page.locator('#imp-myreports-body')).toContainText(TITLE);
  await page.locator('a.imp-sub-link[data-imp-page="browse"]').click();
  await expect(page.locator('#imp-myreports')).toBeHidden();

  await page.fill('#imp-q', TITLE);
  await expect(page.locator('#imp-empty')).toContainText(`No photos match “${TITLE}”.`, { timeout: 15_000 });
  expect(await searchTotal(page, TITLE)).toBe(0);
  await expect(page.locator('#imp-grid .imp-tile', { hasText: TITLE })).toHaveCount(0);

  await kingdom.page.goto(`./index.php?Route=Imp/index/p${SIB}`);
  expect(await searchTotal(kingdom.page, TITLE)).toBe(0);
  expect(sql(`SELECT status FROM ork_imp_photo WHERE imp_photo_id = ${run.photoId}`)).toBe('hidden');
});

test('ImpAjax gates: CSRF token, logged out, IMP off, member on an officer action', async ({ browser }) => {
  const page = kingdom.page;
  await page.goto(`./index.php?Route=Imp/index/p${P}`);
  const uir: string = await page.evaluate(() => (window as any).ImpConfig.uir);
  const search = { scope: `p${P}`, q: TITLE, page: '1', per: '1' };

  // Every action but tagsuggest needs the session's token in X-CSRF-Token.
  const noToken = await rawAjax(kingdom.ctx, uir, 'search', search);
  expect(noToken).toMatchObject({ status: 3, csrf: true });
  const badToken = await rawAjax(kingdom.ctx, uir, 'search', search, { 'X-CSRF-Token': 'not-the-token' });
  expect(badToken).toMatchObject({ status: 3, csrf: true });
  expect((await impAjax(page, 'search', search)).status).toBe(0);

  // Logged out: 5, before any token check.
  const anon = await browser.newContext();
  try {
    expect(await rawAjax(anon, uir, 'search', search)).toEqual({ status: 5, error: 'Not logged in.' });
    expect(await rawAjax(anon, uir, 'search', search, { 'X-CSRF-Token': 'x' })).toEqual({ status: 5, error: 'Not logged in.' });
  } finally {
    await anon.close();
  }

  // IMP off for the kingdom: its park's library answers 3 (switched back on at once).
  expect(await impAjax(page, 'setenabled', { scope: `k${K}`, enabled: '0' })).toEqual({ status: 0, enabled: false });
  try {
    const off = await impAjax(page, 'search', search);
    expect(off.status).toBe(3);
    expect(off.error).toMatch(/^Marketing tools are not turned on for .+\.$/);
  } finally {
    expect(await impAjax(page, 'setenabled', { scope: `k${K}`, enabled: '1' })).toEqual({ status: 0, enabled: true });
  }

  // A member (not an officer) calling an officer-only action: 3.
  const playerUid = mundaneId(PLAYER);
  expect(await impAjax(page, 'grant', { scope: `p${P}`, mundane_id: String(playerUid) })).toEqual({ status: 0 });
  run.grantedPlayer = playerUid;
  let player: { ctx: BrowserContext; page: Page; uid: number } | null = null;
  try {
    try {
      player = await login(browser, PLAYER);
    } catch (e) {
      test.skip(true, `could not log in as ${PLAYER}`);
    }
    await player!.page.goto(`./index.php?Route=Imp/index/p${P}`);
    expect((await impAjax(player!.page, 'search', search)).status).toBe(0);
    for (const action of ['queue', 'members']) {
      const r = await impAjax(player!.page, action, { scope: `p${P}` });
      expect(r.status, action).toBe(3);
      expect(r.error, action).toMatch(/^Only officers and Marketing leads of .+ can do that\.$/);
    }
  } finally {
    await player?.ctx.close();
    expect(await impAjax(page, 'revoke', { scope: `p${P}`, mundane_id: String(playerUid) })).toEqual({ status: 0 });
    run.grantedPlayer = 0;
  }
});

test('a credit-required photo: the studio locks its credit and captions it; a manager takes it down', async () => {
  const id = await uploadViaUi(officer.page, `${TITLE} B`);
  const credit = sql(`SELECT photographer_credit FROM ork_imp_photo WHERE imp_photo_id = ${id}`);
  expect(credit).not.toBe('');
  expect(sql(`SELECT credit_required FROM ork_imp_photo WHERE imp_photo_id = ${id}`)).toBe('1');

  // Studio: the credit is locked on (no toggle), and the caption after download carries it.
  const page = officer.page;
  await page.goto(`./index.php?Route=Imp/studio/p${P}&photo=${id}`);
  await page.locator('[data-purpose="photo"]').click();   // "What is your post for?": Just a photo
  const dl = page.locator('#imp-dl');
  await expect(dl).toBeEnabled({ timeout: 30_000 });
  await expect(page.locator('#imp-credit-ctl .imp-credit-lock')).toContainText(`Photo: ${credit}`);
  await expect(page.locator('#imp-credit-on')).toHaveCount(0);
  const [download] = await Promise.all([page.waitForEvent('download', { timeout: 60_000 }), dl.click()]);
  expect(download.suggestedFilename()).toMatch(/\.jpg$/);
  await expect(page.locator('#imp-caption')).toBeVisible();
  await expect(page.locator('#imp-caption-text')).toHaveValue(new RegExp(`Photo: ${credit.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}`));

  // The kingdom officer manages the park through the kingdom: they see the photo's
  // bytes and take it down directly from the library.
  const k = kingdom.page;
  await k.goto(`./index.php?Route=Imp/index/p${P}&photo=${id}`);
  const img = k.locator('.imp-panel-media img');
  await expect(img).toBeVisible({ timeout: 15_000 });
  await expect.poll(() => img.evaluate((el: HTMLImageElement) => el.complete && el.naturalWidth), { timeout: 15_000 }).toBeGreaterThan(0);
  expect(await searchTotal(k, `${TITLE} B`)).toBe(1);
  await k.locator('[data-act="takedown"]').click();
  await k.check('input[name="imp-td-reason"][value="inappropriate"]');
  await k.fill('#imp-td-note', 'E2E direct takedown');
  await k.locator('#imp-panel-form button[type="submit"]').click();
  await k.locator('#imp-panel-form [data-act="confirm"]').click();
  await expect(k.locator('#imp-lib-status')).toContainText('was taken down');
  expect(await searchTotal(k, `${TITLE} B`)).toBe(0);
  expect(sql(`SELECT status FROM ork_imp_photo WHERE imp_photo_id = ${id}`)).toBe('removed');
  expect(sql(`SELECT CONCAT(kind,'/',status) FROM ork_imp_takedown WHERE imp_photo_id = ${id}`)).toBe('direct/removed');
});
