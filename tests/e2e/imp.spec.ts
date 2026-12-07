/**
 * IMP (photo library + post studio), end to end on the local docker dev DB.
 *
 * One photo goes the whole way through the UI:
 *   1. a park officer uploads it to their park (all four attestations);
 *   2. asks to share it up to the kingdom;
 *   3. a kingdom officer approves the share from the kingdom's Queues page;
 *   4. the photo is now found from a sibling park's library (it was not before);
 *   5. the uploader opens it in the studio and downloads it ("*-ig_square.jpg");
 *   6. the uploader reports it as showing a minor, and it drops out of library
 *      search at once, for both the park and the sibling park.
 * Plus the entry points: the Marketing button on the kingdom and park pages for
 * officers once IMP is on, the kingdom's "Marketing (IMP)" Admin Tasks entry
 * while it is off, and no Marketing button for a plain player.
 *
 * Accounts (dedicated local test accounts, never a real user's; password set
 * on the dev DB only, the way db-migrations/dev-set-test-logins.php does it):
 *   ORK3_E2E_IMP_PARK_OFFICER    default andrew239 (117)  park 1136 officer, kingdom 8
 *   ORK3_E2E_IMP_KINGDOM_OFFICER default Jweed (135858)   kingdom 8 manager (CREATE)
 *   ORK3_E2E_IMP_PLAYER          default jayse2606 (187838) plain player of park 1136
 *   ORK3_E2E_IMP_PASSWORD        default "password"
 *   ORK3_E2E_IMP_KINGDOM / _PARK / _SIBLING_PARK  default 8 / 1136 / 555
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
 * Run:  npx playwright test tests/e2e/imp.spec.ts
 */
import { test, expect, Browser, BrowserContext, Page } from '@playwright/test';
import { execSync } from 'child_process';

test.describe.configure({ mode: 'serial' });
test.setTimeout(120_000);

const PASS = process.env.ORK3_E2E_IMP_PASSWORD || 'password';
const PARK_OFFICER = process.env.ORK3_E2E_IMP_PARK_OFFICER || 'andrew239';
const KINGDOM_OFFICER = process.env.ORK3_E2E_IMP_KINGDOM_OFFICER || 'Jweed';
const PLAYER = process.env.ORK3_E2E_IMP_PLAYER || 'jayse2606';
const K = parseInt(process.env.ORK3_E2E_IMP_KINGDOM || '8', 10);
const P = parseInt(process.env.ORK3_E2E_IMP_PARK || '1136', 10);
const SIB = parseInt(process.env.ORK3_E2E_IMP_SIBLING_PARK || '555', 10);
const DB = process.env.ORK3_E2E_IMP_DB || 'docker exec -i ork3-php8-db mariadb -uroot -proot -N -B ork';
const APP = process.env.ORK3_E2E_IMP_APP || 'docker exec ork3-php8-app';
const ASSETS = process.env.ORK3_E2E_IMP_ASSETS || '/var/www/ork.amtgard.com/assets/imp';

const STAMP = new Date().toISOString().slice(5, 19).replace(/[-T:]/g, '');
const TITLE = `E2E IMP ${STAMP}`;

function sql(q: string): string {
  return execSync(DB, { input: q, encoding: 'utf8' }).trim();
}

const run = {
  auditFrom: 0,
  wasEnabled: false,
  actorIds: [] as number[],
  photoId: 0,
};

async function login(browser: Browser, username: string): Promise<{ ctx: BrowserContext; page: Page; uid: number }> {
  const ctx = await browser.newContext({ viewport: { width: 1280, height: 900 }, acceptDownloads: true });
  const page = await ctx.newPage();
  await page.goto('./index.php?Route=Login');
  await page.fill('input[name="username"]', username);
  await page.fill('input[name="password"]', PASS);
  await page.click('button[type="submit"], input[type="submit"]');
  await page.waitForURL(/Route=Player\/profile\/\d+/, { timeout: 20_000 });
  const uid = parseInt(page.url().match(/Player\/profile\/(\d+)/)![1], 10);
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
  officer = await login(browser, PARK_OFFICER);
  kingdom = await login(browser, KINGDOM_OFFICER);
  run.actorIds = [officer.uid, kingdom.uid];
});

test.afterAll(async () => {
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
  await expect(kingdom.page.locator(`.kn-hero-actions a[href*="Imp/index/k${K}"]`)).toHaveCount(0);
  await expect(kingdom.page.locator(`#kn-tab-admin a[href*="Imp/access/k${K}"]`)).toHaveCount(1);
  await expect(kingdom.page.locator('#kn-tab-admin h5', { hasText: 'Marketing (IMP)' })).toHaveCount(1);

  // A park officer can't turn it on, so the park page offers nothing.
  await officer.page.goto(`./index.php?Route=Park/profile/${P}`);
  await expect(officer.page.locator('a[href*="Route=Imp/"]')).toHaveCount(0);
});

test('the kingdom officer turns IMP on from the access page', async () => {
  await kingdom.page.goto(`./index.php?Route=Imp/access/k${K}`);
  const r = await impAjax(kingdom.page, 'setenabled', { scope: `k${K}`, enabled: '1' });
  expect(r).toEqual({ status: 0, enabled: true });

  await kingdom.page.goto(`./index.php?Route=Kingdom/profile/${K}`);
  const btn = kingdom.page.locator(`.kn-hero-actions a[href*="Imp/index/k${K}"]`);
  await expect(btn).toContainText('Marketing');
  await expect(kingdom.page.locator(`#kn-tab-admin a[href*="Imp/access/k${K}"]`)).toHaveCount(0);

  await officer.page.goto(`./index.php?Route=Park/profile/${P}`);
  await officer.page.locator(`.pk-hero-actions a[href*="Imp/index/p${P}"]`).click();
  await expect(officer.page).toHaveURL(new RegExp(`Route=Imp/index/p${P}`));
  await expect(officer.page.locator('.imp-rule')).toContainText('Photos may never show anyone under 18.');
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
    await expect(player!.page.locator('a[href*="Route=Imp/index"]')).toHaveCount(0);
    await player!.page.goto(`./index.php?Route=Kingdom/profile/${K}`);
    await expect(player!.page.locator('a[href*="Route=Imp/index"]')).toHaveCount(0);
    await player!.page.goto(`./index.php?Route=Imp/index/p${P}`);
    await expect(player!.page.getByRole('alert')).toContainText('You do not have access');
  } finally {
    await player?.ctx.close();
  }
});

test('upload with all four attestations', async () => {
  const page = officer.page;
  await page.goto(`./index.php?Route=Imp/upload/p${P}`);
  await page.setInputFiles('#imp-file', { name: 'e2e-imp.jpg', mimeType: 'image/jpeg', buffer: await fixtureJpeg(page) });
  await expect(page.locator('#imp-preview-wrap')).toBeVisible();
  await page.fill('#imp-title', TITLE);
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
  run.photoId = parseInt(page.url().match(/photo=(\d+)/)![1], 10);
  expect(run.photoId).toBeGreaterThan(0);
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
  await expect(page.locator('#imp-q-status')).toContainText('approved');
  expect(sql(`SELECT status FROM ork_imp_share WHERE imp_photo_id = ${run.photoId}`)).toBe('approved');
});

test('the photo is now visible from a sibling park', async () => {
  const page = kingdom.page;
  await page.goto(`./index.php?Route=Imp/index/p${SIB}`);
  await page.fill('#imp-q', TITLE);
  await expect(page.locator('#imp-grid .imp-tile', { hasText: TITLE })).toHaveCount(1, { timeout: 15_000 });
});

test('open the studio and download the Instagram square', async () => {
  const page = officer.page;
  await page.goto(`./index.php?Route=Imp/studio/p${P}&photo=${run.photoId}`);
  const dl = page.locator('#imp-dl');
  await expect(dl).toBeEnabled({ timeout: 30_000 });
  const [download] = await Promise.all([
    page.waitForEvent('download', { timeout: 60_000 }),
    dl.click(),
  ]);
  expect(download.suggestedFilename()).toMatch(/-ig_square\.jpg$/);
});

test('a minor report hides the photo from library search at once', async () => {
  const page = officer.page;
  await page.goto(`./index.php?Route=Imp/index/p${P}&photo=${run.photoId}`);
  await page.locator('[data-act="report"]').click();
  await page.check('input[name="imp-rep-reason"][value="minor"]');
  await page.locator('#imp-panel-form button[type="submit"]').click();
  await expect(page.locator('#imp-lib-status')).toContainText('is hidden everywhere');
  await expect(page.locator(`#imp-grid .imp-tile[data-id="${run.photoId}"]`)).toHaveCount(0);

  await page.fill('#imp-q', TITLE);
  await expect(page.locator('#imp-empty')).toContainText('No photos match these filters.', { timeout: 15_000 });
  expect(await searchTotal(page, TITLE)).toBe(0);
  await expect(page.locator('#imp-grid .imp-tile', { hasText: TITLE })).toHaveCount(0);

  await kingdom.page.goto(`./index.php?Route=Imp/index/p${SIB}`);
  expect(await searchTotal(kingdom.page, TITLE)).toBe(0);
  expect(sql(`SELECT status FROM ork_imp_photo WHERE imp_photo_id = ${run.photoId}`)).toBe('hidden');
});
