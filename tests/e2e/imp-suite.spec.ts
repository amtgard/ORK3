/**
 * IMP suite, end to end on the local docker dev DB (Task 88; run in Task 91).
 *
 * The Planner ↔ Image Studio deep link the whole way through the UI:
 *   1. a plan item (an Instagram post due in two days) shows on the hub's
 *      This week with "Make the image";
 *   2. the link opens Image Studio with the context chip ("Making the image
 *      for …"); the studio attaches the export to the plan ("Attach to plan");
 *   3. "Back to the plan" opens the item, whose image slot shows the thumbnail;
 *   4. moved to today and Ready, the hub row's action is **Post now**, which
 *      opens the post-now kit; "Mark posted on {channel}" closes the item.
 * Then the leave bar: a dirty studio asks before the suite nav or the
 * "Working for" switcher leaves it, and Stay keeps the work. Then each public
 * page signed out, and its 404 once its switch goes off (the brand page's own
 * switch; the press page's switch is Marketing for the kingdom).
 *
 * Accounts: dedicated local test accounts only, never a real person's. The
 * same environment as tests/e2e/imp.spec.ts (DEV_TIERS=imp
 * db-migrations/dev-set-test-logins.php prints the exports):
 *   ORK3_E2E_IMP_PARK_OFFICER     username with CREATE on the park (does the work)
 *   ORK3_E2E_PASSWORD             the shared local password
 *   ORK3_E2E_IMP_KINGDOM, ORK3_E2E_IMP_PARK
 * With any unset the whole spec skips. The kingdom must have Marketing on, or
 * the spec turns it on through the DB and turns it off again afterwards.
 *
 * Set-up and clean-up go straight to the DB (ORK3_E2E_IMP_DB, default docker
 * exec into ork3-php8-db, database `ork`) and the app container for files
 * (ORK3_E2E_IMP_APP). Files live under ORK3_E2E_IMP_ASSETS (default
 * /var/www/ork.amtgard.com/assets/imp, the main checkout served on :19080).
 * For a worktree run through the host proxy (ORK3_E2E_BASE_URL=
 * http://127.0.0.1:19081/orkui/) the app writes under the worktree's own
 * assets, so set ORK3_E2E_IMP_ASSETS=/var/www/ork.amtgard.com/.worktrees/<name>/assets/imp
 * or the clean-up looks in the wrong place. Everything the run makes is named "E2E SUITE <stamp>"
 * and removed afterwards: the plan item with its channel rows, attachments and
 * their files, the channel, the photo with its files, the brand row's public
 * switch (put back as it was) and the Imp:: audit rows of the run. The
 * kingdom's Marketing row (ork_imp_enabled) goes back exactly as it was,
 * enabled_by and enabled_at included. Dates come from the app's clock: PHP
 * date() after loading the app's startup.php, so in the zone its config sets
 * (America/Chicago), not the container's or the DB's UTC.
 *
 * Run:  npx playwright test tests/e2e/imp-suite.spec.ts --project=chromium
 */
import { test, expect, Browser, BrowserContext, Page } from '@playwright/test';
import { execSync } from 'child_process';

test.describe.configure({ mode: 'serial' });
test.setTimeout(120_000);
test.use({ actionTimeout: 20_000 });

const PASS = process.env.ORK3_E2E_PASSWORD || '';
const PARK_OFFICER = process.env.ORK3_E2E_IMP_PARK_OFFICER || '';
const K = parseInt(process.env.ORK3_E2E_IMP_KINGDOM || '0', 10);
const P = parseInt(process.env.ORK3_E2E_IMP_PARK || '0', 10);
const USERNAME = /^[A-Za-z0-9_.@-]+$/;
const READY = !!PASS && USERNAME.test(PARK_OFFICER) && K > 0 && P > 0;
test.skip(!READY, 'Set ORK3_E2E_IMP_PARK_OFFICER, ORK3_E2E_PASSWORD, ORK3_E2E_IMP_KINGDOM and ORK3_E2E_IMP_PARK '
  + '(DEV_TIERS=imp db-migrations/dev-set-test-logins.php prints them; see tests/e2e/README.md)');
const DB = process.env.ORK3_E2E_IMP_DB || 'docker exec -i ork3-php8-db mariadb -uroot -proot -N -B ork';
const APP = process.env.ORK3_E2E_IMP_APP || 'docker exec ork3-php8-app';
/** The app's bootstrap inside the app container; day() loads it for the app's timezone. */
const APP_STARTUP = '/var/www/ork.amtgard.com/startup.php';
const ASSETS = process.env.ORK3_E2E_IMP_ASSETS || '/var/www/ork.amtgard.com/assets/imp';

const STAMP = new Date().toISOString().slice(5, 19).replace(/[-T:]/g, '');
const TITLE = `E2E SUITE ${STAMP}`;
const CHANNEL = `Instagram ${STAMP}`;

function sql(q: string): string {
  return execSync(DB, { input: q, encoding: 'utf8' }).trim();
}

function mundaneId(username: string): number {
  if (!USERNAME.test(username)) throw new Error(`not a username: ${username}`);
  const id = parseInt(sql(`SELECT mundane_id FROM ork_mundane WHERE username = '${username}' LIMIT 1`) || '0', 10);
  if (!id) throw new Error(`no player with username ${username} in the dev DB`);
  return id;
}

let appToday = '';

/**
 * 'Y-m-d' $n days from today, on the app's clock, not the DB's UTC CURDATE().
 * A bare `php -r` runs in the container's UTC (php.ini sets no date.timezone);
 * the app's zone comes from its config (config.dev.php / config.test.php /
 * config.php, picked by startup.php: date_default_timezone_set('America/Chicago')).
 * So the call loads startup.php first, as the web app does, with HTTP_HOST set
 * so the config's URL constants raise no warnings, and its output swallowed.
 */
function day(n: number): string {
  if (!appToday) {
    const php = `$_SERVER["HTTP_HOST"] = "localhost"; ob_start(); require "${APP_STARTUP}"; ob_end_clean(); echo date("Y-m-d");`;
    appToday = execSync(`${APP} php -r '${php}'`, { encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] }).trim();
    if (!/^\d{4}-\d{2}-\d{2}$/.test(appToday)) throw new Error(`the app's clock gave no date: ${appToday}`);
  }
  const [y, m, d] = appToday.split('-').map((v) => parseInt(v, 10));
  return new Date(Date.UTC(y, m - 1, d + n)).toISOString().slice(0, 10);
}

/** Delete files under the app's assets by key prefix; a missing directory or file is not an error. */
function removeFiles(dir: string, key: string): void {
  execSync(`${APP} sh -c "test -d '${dir}' && find '${dir}' -name '${key}*' -delete 2>/dev/null || true"`);
}

/** Turn Marketing on for K: as it was before the run when it was on, else as the run's own row. */
function enableKingdom(): void {
  const by = run.enabledWas ? parseInt(run.enabledWas.by, 10) : 0;
  const at = run.enabledWas ? `'${run.enabledWas.at}'` : 'NOW()';
  sql(`INSERT INTO ork_imp_enabled (kingdom_id, enabled_by, enabled_at) VALUES (${K}, ${by}, ${at})
       ON DUPLICATE KEY UPDATE enabled_by = VALUES(enabled_by), enabled_at = VALUES(enabled_at)`);
}

const run = {
  auditFrom: 0,
  wasEnabled: false,
  /** The kingdom's ork_imp_enabled row before the run: null when there was none. */
  enabledWas: null as null | { by: string; at: string },
  uid: 0,
  photoId: 0,
  channelId: 0,
  itemId: 0,
  /** The park's brand row before the run: null when there was none. */
  brandWas: null as null | { publicOn: string; publicListed: string },
};

let officer: { ctx: BrowserContext; page: Page; uid: number };

async function login(browser: Browser, username: string): Promise<{ ctx: BrowserContext; page: Page; uid: number }> {
  const ctx = await browser.newContext({ viewport: { width: 1280, height: 900 }, acceptDownloads: true });
  const page = await ctx.newPage();
  await page.goto('./index.php?Route=Login');
  await page.fill('input[name="username"]', username);
  await page.fill('input[name="password"]', PASS);
  await page.click('button[type="submit"], input[type="submit"]');
  await page.waitForURL(/Route=Player\/profile\/\d+/, { timeout: 20_000 });
  const uid = mundaneId(username);
  const overlay = page.locator('#wn-overlay.wn-open');
  if (await overlay.count()) {
    await page.evaluate(() => { const w = window as any; if (typeof w.wnDismiss === 'function') { w.wnDismiss(); } });
    await expect(overlay).toHaveCount(0);
  }
  return { ctx, page, uid };
}

/** A 1600×1200 JPEG drawn in the browser: no real photo, no people. */
async function fixtureJpeg(page: Page): Promise<Buffer> {
  const b64 = await page.evaluate(() => {
    const c = document.createElement('canvas');
    c.width = 1600; c.height = 1200;
    const x = c.getContext('2d')!;
    x.fillStyle = '#14285a'; x.fillRect(0, 0, 1600, 1200);
    x.fillStyle = '#f2c230'; x.beginPath(); x.arc(800, 600, 260, 0, Math.PI * 2); x.fill();
    return c.toDataURL('image/jpeg', 0.9).split(',')[1];
  });
  return Buffer.from(b64, 'base64');
}

/** Upload a library photo to park P through the upload form; returns its id. */
async function uploadViaUi(page: Page, title: string): Promise<number> {
  await page.goto(`./index.php?Route=Imp/upload/p${P}`);
  await page.setInputFiles('#imp-file', { name: 'e2e-suite.jpg', mimeType: 'image/jpeg', buffer: await fixtureJpeg(page) });
  await expect(page.locator('#imp-preview-wrap')).toBeVisible();
  await page.fill('#imp-title', title);
  await page.check('input[name="imp-who"][value="1"]');
  await page.check('input[name="imp-creq"][value="1"]');
  const boxes = page.locator('input[name="imp-attest"]');
  await expect(boxes).toHaveCount(4);
  for (let i = 0; i < 4; i++) await boxes.nth(i).check();
  await page.click('#imp-submit');
  await page.waitForURL(/Route=Imp\/index\/p\d+.*&photo=\d+/, { timeout: 30_000 });
  return parseInt(page.url().match(/photo=(\d+)/)![1], 10);
}

/** The hub's This-week row for the run's item. */
function hubRow(page: Page) {
  return page.locator(`.imp-hub-week li.imp-hub-row[data-item-id="${run.itemId}"]`);
}

test.beforeAll(async ({ browser }) => {
  run.auditFrom = parseInt(sql('SELECT COALESCE(MAX(danger_audit_id),0) FROM ork_danger_audit') || '0', 10);
  const en = sql(`SELECT CONCAT(enabled_by, '/', DATE_FORMAT(enabled_at, '%Y-%m-%d %H:%i:%s')) FROM ork_imp_enabled WHERE kingdom_id = ${K}`);
  run.wasEnabled = en !== '';
  if (run.wasEnabled) {
    const m = en.match(/^(-?\d+)\/(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})$/);
    if (!m) throw new Error(`unexpected ork_imp_enabled row for kingdom ${K}: ${en}`);
    run.enabledWas = { by: m[1], at: m[2] };
  } else {
    enableKingdom();
  }
  officer = await login(browser, PARK_OFFICER);
  run.uid = officer.uid;

  // The work: a library photo, an Instagram channel and a post due in two days, made by the officer.
  run.photoId = await uploadViaUi(officer.page, TITLE);
  sql(`INSERT INTO ork_imp_plan_channel (kingdom_id, park_id, name, platform, created_by, created_at, updated_at)
       VALUES (${K}, ${P}, '${CHANNEL}', 'instagram', ${run.uid}, UTC_TIMESTAMP(), UTC_TIMESTAMP())`);
  run.channelId = parseInt(sql(`SELECT MAX(imp_plan_channel_id) FROM ork_imp_plan_channel WHERE name = '${CHANNEL}'`), 10);
  const due = day(2);
  sql(`INSERT INTO ork_imp_plan_item (kingdom_id, park_id, type, title, status, plan_date, due_utc, overdue_utc,
         caption, notes, details, created_by, created_at, updated_by, updated_at)
       VALUES (${K}, ${P}, 'social', '${TITLE}', 'draft', '${due}', '${due} 23:00:00', '${due} 23:59:59',
         'Come fight with us.', '', '{}', ${run.uid}, UTC_TIMESTAMP(), ${run.uid}, UTC_TIMESTAMP())`);
  run.itemId = parseInt(sql(`SELECT MAX(imp_plan_item_id) FROM ork_imp_plan_item WHERE title = '${TITLE}'`), 10);
  sql(`INSERT INTO ork_imp_plan_item_channel (imp_plan_item_id, imp_plan_channel_id, caption_override, state) VALUES (${run.itemId}, ${run.channelId}, '', 'pending')`);

  const b = sql(`SELECT CONCAT(public_on, '/', public_listed) FROM ork_imp_brand WHERE kingdom_id = ${K} AND park_id = ${P}`);
  run.brandWas = b === '' ? null : { publicOn: b.split('/')[0], publicListed: b.split('/')[1] };
});

test.afterAll(async () => {
  if (!READY) return;
  // Files first, but a file clean-up that fails never stops the DB clean-up.
  try {
    if (run.itemId) {
      const keys = sql(`SELECT file_key FROM ork_imp_plan_asset WHERE imp_plan_item_id = ${run.itemId} AND file_key <> ''`)
        .split(/\s+/).filter((k) => /^[0-9a-f]{32}$/.test(k));
      for (const key of keys) removeFiles(`${ASSETS}/plan`, key);
    }
    if (run.photoId) {
      const key = sql(`SELECT file_key FROM ork_imp_photo WHERE imp_photo_id = ${run.photoId}`);
      if (/^[0-9a-f]{32}$/.test(key)) removeFiles(ASSETS, key);
    }
  } catch (e) {
    console.warn(`imp-suite clean-up: files not removed: ${(e as Error).message}`);
  } finally {
    cleanDb();
  }
  await officer?.ctx.close();
});

function cleanDb(): void {
  if (run.itemId) {
    sql(`DELETE ap FROM ork_imp_plan_asset_photo ap JOIN ork_imp_plan_asset a ON a.imp_plan_asset_id = ap.imp_plan_asset_id
           WHERE a.imp_plan_item_id = ${run.itemId};
         DELETE FROM ork_imp_plan_asset WHERE imp_plan_item_id = ${run.itemId};
         DELETE FROM ork_imp_plan_item_channel WHERE imp_plan_item_id = ${run.itemId};
         DELETE FROM ork_imp_plan_notice WHERE imp_plan_item_id = ${run.itemId};
         DELETE FROM ork_imp_plan_log WHERE entity = 'item' AND entity_id = ${run.itemId};
         DELETE FROM ork_imp_plan_item WHERE imp_plan_item_id = ${run.itemId};`);
  }
  if (run.channelId) sql(`DELETE FROM ork_imp_plan_channel WHERE imp_plan_channel_id = ${run.channelId}`);
  if (run.photoId) {
    sql(`DELETE FROM ork_imp_photo_tag WHERE imp_photo_id = ${run.photoId};
         DELETE FROM ork_imp_takedown WHERE imp_photo_id = ${run.photoId};
         DELETE FROM ork_imp_photo WHERE imp_photo_id = ${run.photoId};`);
  }
  if (run.brandWas === null) {
    sql(`DELETE FROM ork_imp_brand WHERE kingdom_id = ${K} AND park_id = ${P} AND created_at >= NOW() - INTERVAL 1 DAY AND about_one = ''`);
  } else {
    sql(`UPDATE ork_imp_brand SET public_on = ${parseInt(run.brandWas.publicOn, 10)}, public_listed = ${parseInt(run.brandWas.publicListed, 10)}
          WHERE kingdom_id = ${K} AND park_id = ${P}`);
  }
  if (run.wasEnabled) {
    enableKingdom();
  } else {
    sql(`DELETE FROM ork_imp_enabled WHERE kingdom_id = ${K}`);
  }
  sql(`DELETE FROM ork_danger_audit WHERE danger_audit_id > ${run.auditFrom} AND method_call LIKE 'Imp::%' AND by_whom_id = ${run.uid}`);
}

test('hub → Make the image → the studio shows the plan chip', async () => {
  const page = officer.page;
  await page.goto(`./index.php?Route=Imp/home/p${P}`);
  const row = hubRow(page);
  await expect(row).toBeVisible();
  const make = row.getByRole('link', { name: 'Make the image' });
  await expect(make).toHaveAttribute('href', new RegExp(`Imp/studio/p${P}&plan=${run.itemId}&size=ig_portrait`));
  await make.click();
  await expect(page).toHaveURL(new RegExp(`Route=Imp/studio/p${P}&plan=${run.itemId}`));
  const chip = page.locator('#imp-context');
  await expect(chip).toBeVisible();
  await expect(chip).toContainText('Making the image for');
  await expect(chip).toContainText(TITLE);
});

test('Attach to plan → Back to the plan → the thumbnail is on the item', async () => {
  const page = officer.page;
  // The item has no photo yet: open the same handoff with the run's photo.
  await page.goto(`./index.php?Route=Imp/studio/p${P}&plan=${run.itemId}&size=ig_portrait&photo=${run.photoId}`);
  await expect(page.locator('#imp-context')).toContainText('Making the image for');
  const attach = page.locator('#imp-plan-attach');
  await expect(attach).toBeVisible({ timeout: 30_000 });
  await attach.click();
  const done = page.locator('#imp-plan-done');
  await expect(done).toBeVisible({ timeout: 60_000 });
  await expect(done).toContainText(`Attached to ${TITLE}`);
  expect(sql(`SELECT COUNT(*) FROM ork_imp_plan_asset WHERE imp_plan_item_id = ${run.itemId} AND kind = 'image' AND size_key = 'ig_portrait'`)).toBe('1');
  expect(sql(`SELECT caption FROM ork_imp_plan_item WHERE imp_plan_item_id = ${run.itemId}`)).toContain('Photo: ');

  await done.getByRole('link', { name: 'Back to the plan' }).click();
  await expect(page).toHaveURL(new RegExp(`ImpPlan/(item|index)/p${P}.*${run.itemId}`));
  await expect(page.locator(`img[src*="ImpPlan/file/"][src$=".thumb"]`).first()).toBeVisible();
});

test('a post made on its own: Add to the plan makes one draft; a new post makes another', async () => {
  const page = officer.page;
  const items = () => sql(`SELECT GROUP_CONCAT(imp_plan_item_id ORDER BY imp_plan_item_id) FROM ork_imp_plan_item WHERE park_id = ${P} AND created_by = ${run.uid} AND imp_plan_item_id > ${run.itemId}`)
    .split(',').filter((s) => /^\d+$/.test(s));
  const start = async () => {
    await page.locator('#imp-start-grid .imp-start-opt[data-purpose]').filter({ hasText: 'Come try it' }).click();
    const day = page.locator('#imp-event-list .imp-event-opt').first();
    if (await day.isVisible()) await day.click();
    await page.locator('#imp-plan-add').click();
    await expect(page.locator('#imp-plan-done')).toContainText('On the plan as a draft for today', { timeout: 60_000 });
    await expect(page.locator('#imp-plan-add')).toBeHidden();
  };
  try {
    await page.goto(`./index.php?Route=Imp/studio/p${P}`);
    await start();
    expect(items()).toHaveLength(1);
    const [first] = items();
    expect(sql(`SELECT COUNT(*) FROM ork_imp_plan_asset WHERE imp_plan_item_id = ${first} AND kind = 'image'`)).toBe('1');
    expect(sql(`SELECT assignee_id FROM ork_imp_plan_item WHERE imp_plan_item_id = ${first}`)).toBe(String(run.uid));

    await page.locator('#imp-new-post').click();
    await start();
    expect(items()).toHaveLength(2);
    expect(sql(`SELECT COUNT(*) FROM ork_imp_plan_asset WHERE imp_plan_item_id = ${first}`)).toBe('1');

    await page.locator('#imp-plan-done a').click();
    await expect(page).toHaveURL(new RegExp(`ImpPlan/item/p${P}&id=${items()[1]}`));
  } finally {
    // Deleting through the app removes the files too.
    for (const id of items()) {
      await page.evaluate((n) => (window as any).ImpApi.post('ImpPlanAjax/itemdelete', { item_id: n }), Number(id));
    }
  }
});

test('an officer sends a waiting post back from its own page, and the note stays on it', async () => {
  const page = officer.page;
  const at = `imp_plan_item_id = ${run.itemId}`;
  sql(`UPDATE ork_imp_plan_item SET status = 'awaiting_ok', ok_requested_by = ${run.uid} WHERE ${at}`);
  await page.goto(`./index.php?Route=ImpPlan/item/p${P}&id=${run.itemId}`);
  const step = page.locator('#imp-plan-step');
  await expect(step.getByRole('button', { name: 'Give the OK' })).toBeVisible();
  await step.getByRole('button', { name: 'Send it back' }).click();
  const form = page.locator('#imp-plan-sendback');
  await form.getByRole('button', { name: 'Send it back' }).click();
  await expect(form.getByRole('alert')).toContainText('Say what needs changing');
  await form.getByLabel('What needs changing?').fill('Add the park address.');
  await form.getByRole('button', { name: 'Send it back' }).click();
  await expect(page.locator('#imp-plan-sentback')).toContainText('Add the park address.');
  await expect(form).toBeHidden();
  expect(sql(`SELECT status FROM ork_imp_plan_item WHERE ${at}`)).toBe('draft');
});

test('due today and Ready: Post now opens the kit, and Mark posted closes the item', async () => {
  const page = officer.page;
  const today = day(0);
  sql(`UPDATE ork_imp_plan_item SET status = 'ready', plan_date = '${today}', due_utc = '${today} 23:00:00', overdue_utc = '${today} 23:59:59'
        WHERE imp_plan_item_id = ${run.itemId}`);
  await page.goto(`./index.php?Route=Imp/home/p${P}`);
  const post = hubRow(page).getByRole('link', { name: 'Post now' });
  await expect(post).toHaveAttribute('href', new RegExp(`ImpPlan/item/p${P}&id=${run.itemId}&kit=1`));
  await expect(hubRow(page).locator('[data-hub-post]')).toHaveCount(0);   // Mark posted is for overdue rows only
  await post.click();
  const kit = page.locator('#imp-plan-kit');
  await expect(kit).toBeVisible();
  const mark = kit.getByRole('button', { name: `Mark posted on ${CHANNEL}` });
  await expect(mark).toBeVisible();
  await mark.click();
  await expect(kit.locator(`[data-kit-row="${run.channelId}"]`)).toHaveAttribute('data-state', 'posted');
  await expect.poll(() => sql(`SELECT status FROM ork_imp_plan_item WHERE imp_plan_item_id = ${run.itemId}`)).toBe('posted');
});

test('the leave bar: a dirty studio asks before the nav or the switcher leaves it', async () => {
  const page = officer.page;
  await page.goto(`./index.php?Route=Imp/studio/p${P}&photo=${run.photoId}`);
  await page.locator('[data-purpose="news"]').click();   // "What is your post for?"
  const headline = page.locator('#imp-f-title');
  await headline.click();
  await headline.fill('New park day');
  await headline.press('Tab');
  await page.waitForTimeout(500);   // the studio records the edit on its next checkpoint

  // Through the suite nav.
  await page.locator('#imp-suite-nav a').filter({ hasText: 'Photos' }).first().click();
  const bar = page.locator('#imp-leave');
  await expect(bar).toBeVisible();
  await expect(page.locator('#imp-leave-text')).toContainText('Leave Posts?');
  await page.click('#imp-leave-stay');
  await expect(bar).toBeHidden();
  await expect(page).toHaveURL(new RegExp(`Route=Imp/studio/p${P}`));
  await expect(headline).toHaveValue('New park day');

  // Through the "Working for" switcher (only when the account works for more than one group).
  const select = page.locator('#imp-scope-select');
  if (await select.count()) {
    const other = await select.locator('option:not([selected])').first().getAttribute('value');
    if (other) {
      await select.selectOption(other);
      await expect(bar).toBeVisible();
      await page.click('#imp-leave-stay');
      await expect(page).toHaveURL(new RegExp(`Route=Imp/studio/p${P}`));
    }
  }
});

test('on a phone an open post fills the screen: sheets over the dock, a finish step, and desktop put back', async () => {
  const page = officer.page;
  const wide = page.viewportSize()!;
  await page.setViewportSize({ width: 390, height: 760 });
  await page.goto(`./index.php?Route=Imp/studio/p${P}&photo=${run.photoId}`);
  await page.locator('[data-purpose="news"]').click();
  const studio = page.locator('#imp-studio');
  await expect(studio).toHaveClass(/is-phone/);
  expect(await page.evaluate(() => !!document.querySelector('#imp-suite-nav')!.closest('[inert]') || document.querySelector<HTMLElement>('#imp-suite-nav')!.inert)).toBe(true);

  // Words opens as a sheet that leaves the picture in sight.
  if (!(await page.locator('#imp-f-title').isVisible())) await page.click('#imp-t-words');
  await page.fill('#imp-f-title', 'Phone post');
  const gap = await page.evaluate(() => {
    const pop = document.querySelector('#imp-f-title')!.closest('.imp-pop')!.getBoundingClientRect();
    return pop.top - document.querySelector('.imp-studio canvas')!.getBoundingClientRect().bottom;
  });
  expect(gap).toBeGreaterThanOrEqual(0);
  await page.locator('.imp-sheet-done:visible').click();
  await expect(page.locator('.imp-ftitle-text')).toHaveText('Phone post');
  await expect(page.locator('#imp-save-post')).toHaveClass(/kn-save-dirty/);

  // Choose and Adjust are two views of the Photo sheet.
  await page.click('#imp-t-photo');
  await expect(page.locator('.imp-strip')).toBeVisible();
  await page.click('.imp-ftabs [data-tab="set"]');
  await expect(page.locator('.imp-strip')).toBeHidden();
  await page.keyboard.press('Escape');

  await page.click('#imp-fgo');
  await expect(page.locator('.imp-finish')).toBeVisible();
  await expect(page.locator('.imp-finish #imp-caption-text, .imp-finish textarea').first()).toBeVisible();
  await page.click('#imp-finish-back');

  // Wide again: the page's own places, and nothing left out of reach.
  await page.setViewportSize(wide);
  await expect(studio).not.toHaveClass(/is-phone/);
  expect(await page.evaluate(() => document.querySelectorAll('.imp-fbar, .imp-finish, .imp-sheet-head').length
    + Array.from(document.querySelectorAll<HTMLElement>('*')).filter(e => e.inert).length)).toBe(0);
  await expect(page.locator('#imp-f-title')).toHaveValue('Phone post');
});

test('each public page opens signed out, and is a 404 once its switch goes off', async ({ browser }) => {
  const anon = await browser.newContext();
  try {
    // The brand page: its own switch.
    if (run.brandWas === null) {
      sql(`INSERT INTO ork_imp_brand (kingdom_id, park_id, palette_json, taglines_json, hashtags_json, handles_json, required_json,
             voice_words_json, rules_json, created_at, updated_at) VALUES (${K}, ${P}, '[]', '[]', '[]', '[]', '[]', '[]', '[]', NOW(), NOW())`);
    }
    sql(`UPDATE ork_imp_brand SET public_on = 1, public_listed = 1 WHERE kingdom_id = ${K} AND park_id = ${P}`);
    const page = await anon.newPage();
    let res = await page.goto(`./index.php?Route=ImpBrand/public/p${P}`);
    expect(res!.status()).toBe(200);
    await expect(page.locator('body')).not.toContainText('Log in to');
    sql(`UPDATE ork_imp_brand SET public_on = 0 WHERE kingdom_id = ${K} AND park_id = ${P}`);
    res = await page.goto(`./index.php?Route=ImpBrand/public/p${P}`);
    expect(res!.status()).toBe(404);

    // The press page: live only once its checklist is complete; Marketing for the kingdom is its switch.
    res = await page.goto(`./index.php?Route=ImpPress/kit/k${K}`);
    test.skip(res!.status() !== 200, `the press page of kingdom ${K} is not live on this DB (finish its checklist to run this step)`);
    sql(`DELETE FROM ork_imp_enabled WHERE kingdom_id = ${K}`);
    try {
      res = await page.goto(`./index.php?Route=ImpPress/kit/k${K}`);
      expect(res!.status()).toBe(404);
    } finally {
      enableKingdom();
    }
  } finally {
    await anon.close();
  }
});
