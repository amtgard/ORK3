/**
 * Event Site Map: the Map tab of the event page (viewer) and its in-page editor.
 *
 * Environment (never use a personal or owner account; use a dedicated test account):
 *   ORK3_E2E_BASE_URL            the app's /orkui/ URL (playwright.config.ts has a default)
 *   ORK3_E2E_SITEMAP_EVENT       "eventId/detailId" (or Event/detail/eventId/detailId) of a published event
 *                                that already has a site map with markers. Viewer tests run signed out and
 *                                skip without it.
 *   ORK3_E2E_USERNAME,
 *   ORK3_E2E_PASSWORD            the dedicated test account.
 *   ORK3_E2E_SITEMAP_EDIT_EVENT  "eventId/detailId" of a published TEST event that account can edit and that
 *                                runs over a Saturday (the quick-line test types "sat"). Editor tests skip
 *                                without all three. Each editor test sets up its own state: if the event has
 *                                no map, the test uploads a generated PNG and the run removes it again; if
 *                                the event already has a map, tests that would replace or remove the picture
 *                                skip with a reason and the others only add and remove their own markers
 *                                and schedule rows (locations starting "E2E ").
 *   ORK3_E2E_REQUIRE=1           turns the set-up skips into failures, so a run that tested nothing cannot
 *                                report green.
 *
 * Clean-up is by identity: markers this run adds are removed, as are schedule items whose location starts with
 * "E2E ". No native alert/confirm/prompt may ever appear (beforeunload is the one allowed prompt).
 */
import { test, expect, type Page, type TestInfo } from '@playwright/test';
import { deflateSync } from 'node:zlib';

const REQUIRE = process.env.ORK3_E2E_REQUIRE === '1';
const normEvent = (v: string | undefined) => (v ?? '').trim().replace(/^.*Event\/detail\//, '').replace(/^\/+|\/+$/g, '');
const VIEW_EVENT = normEvent(process.env.ORK3_E2E_SITEMAP_EVENT);
const EDIT_EVENT = normEvent(process.env.ORK3_E2E_SITEMAP_EDIT_EVENT);
const HAVE_ACCOUNT = !!(process.env.ORK3_E2E_USERNAME && process.env.ORK3_E2E_PASSWORD);
const EDIT_READY = HAVE_ACCOUNT && !!EDIT_EVENT;
const EDIT_MISSING = 'ORK3_E2E_USERNAME, ORK3_E2E_PASSWORD and ORK3_E2E_SITEMAP_EDIT_EVENT are not all set';
const PREFIX = 'E2E ';
const PLACE = `${PREFIX}Main Fighting Field`;
const WIDTHS = [1280, 390];

function needSetup(testInfo: TestInfo, ok: boolean, what: string) {
  if (ok) return;
  if (REQUIRE) throw new Error(`${what}, and ORK3_E2E_REQUIRE=1 is set`);
  testInfo.skip(true, what);
}

// ---- A generated test picture (no binary fixture is committed) ----

function crc32(buf: Buffer): number {
  let c = ~0;
  for (const b of buf) {
    c ^= b;
    for (let k = 0; k < 8; k++) c = (c >>> 1) ^ (0xedb88320 & -(c & 1));
  }
  return ~c >>> 0;
}
function chunk(type: string, data: Buffer): Buffer {
  const len = Buffer.alloc(4); len.writeUInt32BE(data.length);
  const body = Buffer.concat([Buffer.from(type, 'ascii'), data]);
  const crc = Buffer.alloc(4); crc.writeUInt32BE(crc32(body));
  return Buffer.concat([len, body, crc]);
}
// An opaque RGB PNG with a gradient, so it is plainly a picture and not a blank.
function makePng(w: number, h: number): Buffer {
  const ihdr = Buffer.alloc(13);
  ihdr.writeUInt32BE(w, 0); ihdr.writeUInt32BE(h, 4); ihdr[8] = 8; ihdr[9] = 2;
  const raw = Buffer.alloc((w * 3 + 1) * h);
  for (let y = 0; y < h; y++) {
    const o = y * (w * 3 + 1);
    for (let x = 0; x < w; x++) {
      raw[o + 1 + x * 3] = 90 + Math.floor((x / w) * 80);
      raw[o + 2 + x * 3] = 150 + Math.floor((y / h) * 60);
      raw[o + 3 + x * 3] = 90;
    }
  }
  return Buffer.concat([
    Buffer.from([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a]),
    chunk('IHDR', ihdr), chunk('IDAT', deflateSync(raw)), chunk('IEND', Buffer.alloc(0)),
  ]);
}

// ---- Page helpers ----

async function signIn(page: Page) {
  await page.goto('index.php?Route=Login');
  await page.fill('input[name="username"]', process.env.ORK3_E2E_USERNAME ?? '');
  await page.fill('input[name="password"]', process.env.ORK3_E2E_PASSWORD ?? '');
  await Promise.all([
    page.waitForURL(/Player\/profile\/\d+/),
    page.click('#lg-submit-btn'),
  ]);
}

async function openMap(page: Page, event: string, hash = 'ev-tab-map') {
  // Leave the page first: a goto to the URL we are already on only changes the hash and would keep stale data.
  await page.goto('about:blank');
  await page.goto(`index.php?Route=Event/detail/${event}#${hash}`);
  // A signed-in account sees "What's New" until it dismisses the current release.
  const whatsNew = page.locator('#wn-overlay.wn-open .wn-dismiss');
  if (await whatsNew.isVisible()) await whatsNew.click();
  await expect(page.locator('#esm-root')).toBeVisible();
}

// A POST to an EventAjax endpoint with the page's own session (fields and an optional file).
async function ajax(page: Page, action: string, fields: Record<string, string> = {},
  file?: { name: string; type: string; b64: string }): Promise<any> {
  return page.evaluate(async ([a, f, fl]) => {
    const c = (window as any).EvConfig;
    const fd = new FormData();
    Object.keys(f as any).forEach(k => fd.append(k, (f as any)[k]));
    if (fl) {
      const bin = atob((fl as any).b64);
      const bytes = new Uint8Array(bin.length);
      for (let i = 0; i < bin.length; i++) bytes[i] = bin.charCodeAt(i);
      fd.append('Image', new Blob([bytes], { type: (fl as any).type }), (fl as any).name);
    }
    const res = await fetch(c.uir + 'EventAjax/' + a + '/' + c.eventId + '/' + c.detailId, {
      method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' },
    });
    return res.json();
  }, [action, fields, file ?? null] as [string, Record<string, string>, any]);
}

const KEY_CHARS = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_-';
function clientKey(): string {
  let s = '';
  for (let i = 0; i < 24; i++) s += KEY_CHARS[Math.floor(Math.random() * KEY_CHARS.length)];
  return s;
}

type Seed = { label: string; x: number; y: number };
// Adds markers through the same endpoint the editor uses; resolves to their ids.
async function seedMarkers(page: Page, seeds: Seed[]): Promise<number[]> {
  const icon: string = await page.evaluate(() => (window as any).EvConfig.siteMap.catalogue.groups[0].icons[0].key);
  const ids: number[] = [];
  for (const s of seeds) {
    const r = await ajax(page, 'sitemap_poi_save', {
      ClientKey: clientKey(), Label: s.label, Aliases: '[]', Icon: icon, Color: '', X: String(s.x), Y: String(s.y),
    });
    if (r.status !== 0 || !r.poi) throw new Error('seed failed: ' + JSON.stringify(r));
    ids.push(Number(r.poi.id));
  }
  return ids;
}

async function hasMap(page: Page): Promise<boolean> {
  return page.evaluate(() => !!(window as any).EvConfig.siteMap.map);
}

// Removes every schedule row whose location starts with the run prefix.
async function removeE2eScheduleRows(page: Page) {
  await page.evaluate(async prefix => {
    const c = (window as any).EvConfig;
    const hdr = { 'X-Requested-With': 'XMLHttpRequest' };
    const list = await (await fetch(c.uir + 'EventAjax/schedule_list/' + c.eventId + '/' + c.detailId, { credentials: 'same-origin', headers: hdr })).json();
    const ids = (list.schedule || []).filter((r: any) => String(r.Location || '').startsWith(prefix)).map((r: any) => r.EventScheduleId ?? r.Id);
    if (!ids.length) return;
    const fd = new FormData();
    fd.append('Ops', JSON.stringify(ids.map((id: number) => ({ op: 'remove', id }))));
    await fetch(c.uir + 'EventAjax/schedule_batch/' + c.eventId + '/' + c.detailId, { method: 'POST', body: fd, credentials: 'same-origin', headers: hdr });
  }, PREFIX);
}

// Percentages the DOM holds for a marker (its inline left/top), by id.
async function domPct(page: Page, id: number): Promise<{ x: number; y: number }> {
  return page.locator(`.esm-poi[data-id="${id}"]`).evaluate((li: HTMLElement) => ({ x: parseFloat(li.style.left), y: parseFloat(li.style.top) }));
}
const poiLi = (page: Page, id: number) => page.locator(`.esm-poi[data-id="${id}"]`);
const poiBtn = (page: Page, id: number) => page.locator(`.esm-poi[data-id="${id}"] .esm-marker`);

async function waitSaved(page: Page) {
  await expect(page.locator('#esm-bar-status')).toHaveAttribute('data-state', 'idle');
  await expect(page.locator('#esm-bar-status')).toContainText(/All changes saved|Renamed|Picture replaced|Markers kept/i);
}

// Each marker's anchor point is where its percentage says (within 1 px of the image's drawn size), and no
// label crosses the picture's left, right or bottom edge.
async function checkGeometry(page: Page, opts: { labels: boolean }) {
  await expect(page.locator('.esm-poi').first()).toBeAttached();   // a 0x0 anchor; its .esm-pin is the visible icon
  const r = await page.evaluate(() => {
    const img = document.getElementById('esm-img')!.getBoundingClientRect();
    const out: any[] = [];
    document.querySelectorAll<HTMLElement>('.esm-poi').forEach(li => {
      const p = li.getBoundingClientRect();
      const l = li.querySelector('.esm-label')!.getBoundingClientRect();
      out.push({
        id: li.getAttribute('data-id'),
        dx: p.left - (img.left + parseFloat(li.style.left) / 100 * img.width),
        dy: p.top - (img.top + parseFloat(li.style.top) / 100 * img.height),
        left: l.left - img.left, right: img.right - l.right, bottom: img.bottom - l.bottom,
      });
    });
    return out;
  });
  expect(r.length).toBeGreaterThan(0);
  for (const m of r) {
    expect(Math.abs(m.dx), `marker ${m.id} x`).toBeLessThanOrEqual(1);
    expect(Math.abs(m.dy), `marker ${m.id} y`).toBeLessThanOrEqual(1);
    if (opts.labels) {
      expect(m.left, `label ${m.id} left`).toBeGreaterThanOrEqual(-0.5);
      expect(m.right, `label ${m.id} right`).toBeGreaterThanOrEqual(-0.5);
      expect(m.bottom, `label ${m.id} bottom`).toBeGreaterThanOrEqual(-0.5);
    }
  }
}

// Geometry at both widths, then again after one "+" zoom.
async function checkGeometryAllWidths(page: Page, event: string, opts: { labels: boolean }) {
  for (const w of WIDTHS) {
    await page.setViewportSize({ width: w, height: 900 });
    await openMap(page, event);
    await page.locator('#esm-img').evaluate((i: HTMLImageElement) => i.complete || new Promise(res => i.addEventListener('load', res, { once: true })));
    await page.waitForTimeout(400); // label placement runs on the next animation frame
    await checkGeometry(page, opts);
    await page.locator('[data-esm-zoom="in"]').click();
    await page.waitForTimeout(400);
    await checkGeometry(page, opts);
  }
}

// ======================= Viewer (signed out, an existing map) =======================

test.describe('viewer', () => {
  test.beforeEach(async ({}, testInfo) => {
    needSetup(testInfo, !!VIEW_EVENT, 'ORK3_E2E_SITEMAP_EVENT is not set');
  });

  test('markers sit at their percentages at 1280 and 390 px, and after a zoom', async ({ page }) => {
    await checkGeometryAllWidths(page, VIEW_EVENT, { labels: false });
  });

  test('a signed-out visitor sees the map and no Edit button', async ({ page }) => {
    await openMap(page, VIEW_EVENT);
    await expect(page.locator('#esm-img')).toBeVisible();
    await expect(page.locator('#esm-edit-btn')).toHaveCount(0);
  });

  test('390 px: the page does not scroll sideways, in either theme', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 800 });
    for (const theme of ['light', 'dark']) {
      await page.addInitScript(t => localStorage.setItem('ork_theme', t), theme);
      await openMap(page, VIEW_EVENT);
      const [sw, iw] = await page.evaluate(() => [document.documentElement.scrollWidth, window.innerWidth]);
      expect(sw, `${theme} scrollWidth`).toBeLessThanOrEqual(iw);
    }
  });

  test('zoom: Fit, +, +, then - steps down again', async ({ page }) => {
    await page.setViewportSize({ width: 1280, height: 900 });
    await openMap(page, VIEW_EVENT);
    const width = async () => (await page.locator('#esm-img').boundingBox())!.width;
    await page.locator('[data-esm-zoom="fit"]').click();
    await page.waitForTimeout(300);
    const fit = await width();
    await page.locator('[data-esm-zoom="in"]').click();
    await page.waitForTimeout(300);
    const one = await width();
    await page.locator('[data-esm-zoom="in"]').click();
    await page.waitForTimeout(300);
    const two = await width();
    await page.locator('[data-esm-zoom="out"]').click();
    await page.waitForTimeout(300);
    const back = await width();
    expect(one).toBeGreaterThan(fit);
    expect(two).toBeGreaterThan(one);
    expect(back).toBeLessThan(two);
    expect(back).toBeGreaterThanOrEqual(fit);
  });

  test('dark theme paints the map frame and buttons with the dark palette', async ({ page }) => {
    await page.addInitScript(() => localStorage.setItem('ork_theme', 'dark'));
    await openMap(page, VIEW_EVENT);
    await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');
    const css = await page.evaluate(() => {
      const g = (sel: string, prop: string) => getComputedStyle(document.querySelector(sel)!).getPropertyValue(prop);
      return {
        viewport: g('.esm-viewport', 'background-color'),
        heading: g('#esm-root .esm-h', 'color'),
        button: g('#esm-root .esm-btn', 'background-color'),
      };
    });
    expect(css.viewport).toBe('rgb(26, 32, 44)');
    expect(css.heading).toBe('rgb(226, 232, 240)');
    expect(css.button).toBe('rgb(45, 55, 72)');
  });
});

// ---- Editor helpers ----

let uploadedByRun = false;        // this run put the picture there, so it may replace and remove it
const PNG_WIDE = () => makePng(800, 400).toString('base64');

// Makes sure the event has a map: uploads a generated one when it has none. Resolves to true when the picture is the run's.
async function ensureMap(page: Page): Promise<boolean> {
  await openMap(page, EDIT_EVENT);
  if (await hasMap(page)) return uploadedByRun;
  const r = await ajax(page, 'sitemap_image', { Markers: 'keep' }, { name: 'e2e-map.png', type: 'image/png', b64: PNG_WIDE() });
  if (r.status !== 0) throw new Error('could not seed a map: ' + JSON.stringify(r));
  uploadedByRun = true;
  await openMap(page, EDIT_EVENT);
  await expect(page.locator('#esm-img')).toBeVisible();
  return true;
}

// Opens the editor and waits until it is really on (the bar is up and the Edit button has gone).
async function enterEdit(page: Page) {
  await page.locator('#esm-edit-btn').click();
  await expect(page.locator('#esm-editbar')).toBeVisible();
  await expect(page.locator('#esm-done-btn')).toBeVisible();
  await expect(page.locator('#esm-edit-btn')).not.toBeVisible();
  await expect(page.locator('#esm-next-btn')).toBeFocused();
}

// The page has no hashchange handler, so a tab is opened by its own button.
async function showTab(page: Page, tab: string) {
  await page.evaluate(t => (document.querySelector(`[data-tab="${t}"]`) as HTMLElement).click(), tab);
}
async function openSchedule(page: Page, view?: 'list' | 'board') {
  await page.goto('about:blank');
  await page.goto(`index.php?Route=Event/detail/${EDIT_EVENT}#ev-tab-schedule`);
  await showTab(page, 'ev-tab-schedule');
  if (view) await page.locator(`[data-ev-view="${view}"]`).click();
}

// A schedule row on the event's first day, through the form's own endpoint.
async function seedRow(page: Page, title: string, location: string): Promise<void> {
  const day: string = await page.evaluate(() => String((window as any).EvConfig.eventStart).slice(0, 10));
  const r = await ajax(page, 'add_schedule', {
    Title: title, StartTime: `${day} 10:00:00`, EndTime: `${day} 11:00:00`, Location: location, Category: 'Other',
  });
  if (r.status !== 0) throw new Error('could not seed a schedule row: ' + JSON.stringify(r));
}

// Closes the schedule modal; a dirty form asks "Discard changes?" in the page, and the test confirms.
async function closeScheduleModal(page: Page) {
  await page.locator('#ev-schedule-modal .ev-modal-close').click();
  const confirm = page.locator('#kn-confirm-overlay').getByRole('button', { name: 'Confirm' });
  if (await confirm.isVisible()) await confirm.click();
  await expect(page.locator('#ev-schedule-modal')).toBeHidden();
}


// ======================= Editor (a dedicated test account) =======================

test.describe('editor', () => {
  let before = new Set<number>();
  const dialogs: string[] = [];

  // Removes what a run adds: schedule rows located at "E2E ...", markers by prefix or not present before, the run's own picture.
  async function sweep(page: Page, snapshot: boolean) {
    await openMap(page, EDIT_EVENT);
    await removeE2eScheduleRows(page);
    if (await hasMap(page)) {
      const pois = await page.evaluate(() => ((window as any).EvConfig.siteMap.pois || []).map((p: any) => ({ id: p.id, label: p.label })));
      for (const p of pois) {
        if (String(p.label).startsWith(PREFIX) || (!snapshot && !before.has(Number(p.id)))) await ajax(page, 'sitemap_poi_delete', { Id: String(p.id) });
      }
      if (uploadedByRun && !snapshot) await ajax(page, 'sitemap_remove');
    }
  }

  test.beforeAll(async ({ browser, baseURL }) => {
    if (!EDIT_READY) return;
    const ctx = await browser.newContext({ baseURL });
    const page = await ctx.newPage();
    await signIn(page);
    await sweep(page, true);                                 // leftovers of a crashed run
    await openMap(page, EDIT_EVENT);
    before = new Set((await page.evaluate(() => ((window as any).EvConfig.siteMap.pois || []).map((p: any) => Number(p.id)))) as number[]);
    await ctx.close();
  });

  test.afterAll(async ({ browser, baseURL }) => {
    if (!EDIT_READY) return;
    const ctx = await browser.newContext({ baseURL });
    const page = await ctx.newPage();
    await signIn(page);
    await sweep(page, false);
    await ctx.close();
  });

  test.beforeEach(async ({ page }, testInfo) => {
    needSetup(testInfo, EDIT_READY, EDIT_MISSING);
    dialogs.length = 0;
    page.on('dialog', async d => {
      if (d.type() === 'beforeunload') { await d.accept(); return; }
      dialogs.push(`${d.type()}: ${d.message()}`);
      await d.dismiss();
    });
    await signIn(page);
    // Each test starts clean: a marker or schedule row an earlier test left under the same name would make the
    // rename test's place "shared" (the server then, correctly, leaves the schedule's wording alone).
    await sweep(page, true);
  });

  test.afterEach(async () => {
    expect(dialogs, 'a native dialog appeared').toEqual([]);
  });

  test('the Edit button shows for the editor, never for a signed-out visitor, and is hidden without a map', async ({ page, browser, baseURL }) => {
    await ensureMap(page);
    await expect(page.locator('#esm-edit-btn')).toBeVisible();
    const anon = await browser.newContext({ baseURL });
    const ap = await anon.newPage();
    await openMap(ap, EDIT_EVENT);
    await expect(ap.locator('#esm-edit-btn')).toHaveCount(0);
    await expect(ap.locator('#esm-editbar-file')).toHaveCount(0);
    await anon.close();
    await enterEdit(page);                                   // while editing the button is gone, not just hidden
    await expect(page.locator('#esm-edit-btn')).not.toBeVisible();
  });

  test('no map: the Edit button is hidden and the upload card is offered', async ({ page }) => {
    await openMap(page, EDIT_EVENT);
    test.skip(await hasMap(page) && !uploadedByRun, 'the edit event already has a site map, so the empty state cannot be shown');
    if (await hasMap(page)) { await ajax(page, 'sitemap_remove'); await openMap(page, EDIT_EVENT); }
    await expect(page.locator('#esm-edit-btn')).not.toBeVisible();
    await expect(page.locator('#esm-upload-btn')).toBeVisible();
  });

  test('upload a generated picture through the page', async ({ page }) => {
    await openMap(page, EDIT_EVENT);
    test.skip(await hasMap(page) && !uploadedByRun, 'the edit event already has a site map; the run leaves its picture alone');
    if (await hasMap(page)) { await ajax(page, 'sitemap_remove'); await openMap(page, EDIT_EVENT); }
    uploadedByRun = true;
    await expect(page.locator('#esm-upload-btn')).toBeVisible();
    const [chooser] = await Promise.all([
      page.waitForEvent('filechooser'),
      page.locator('#esm-upload-btn').click(),
    ]);
    await chooser.setFiles({ name: 'e2e-map.png', mimeType: 'image/png', buffer: makePng(800, 400) });
    await expect(page.locator('#esm-img')).toBeVisible({ timeout: 20_000 });
    await expect(page.locator('#esm-editbar')).toBeVisible();      // the editor opens on a new map
    await expect(page.locator('#esm-editbar-file')).toBeVisible();
    await page.locator('#esm-done-btn').click();
    await expect(page.locator('#esm-edit-btn')).toBeVisible();
    await page.reload();
    await expect(page.locator('#esm-img')).toBeVisible();
  });

  test('click to drop a marker, label it, and it survives a reload', async ({ page }) => {
    await ensureMap(page);
    const name = `${PREFIX}Gate ${Date.now() % 100000}`;
    await enterEdit(page);
    await page.locator('#esm-img').click({ position: { x: 100, y: 80 } });
    const input = page.locator('#esm-ed-label');
    await expect(input).toBeVisible();
    await input.fill(name);
    await input.press('Enter');
    await waitSaved(page);
    await expect(page.locator('.esm-label', { hasText: name })).toHaveCount(1);
    await page.locator('#esm-done-btn').click();
    await page.reload();
    await expect(page.locator('.esm-label', { hasText: name })).toHaveCount(1);
  });

  test('drag puts the marker under the pointer; arrows move it 1%; both persist', async ({ page }) => {
    await ensureMap(page);
    const [id] = await seedMarkers(page, [{ label: `${PREFIX}Drag me`, x: 30, y: 30 }]);
    await openMap(page, EDIT_EVENT);
    await enterEdit(page);
    await expect(poiBtn(page, id)).toBeAttached();
    const pin = page.locator(`.esm-poi[data-id="${id}"] .esm-pin`);

    const g = await page.evaluate(i => {
      const li = document.querySelector(`.esm-poi[data-id="${i}"]`)!.getBoundingClientRect();
      const b = document.querySelector(`.esm-poi[data-id="${i}"] .esm-pin`)!.getBoundingClientRect();
      const img = document.getElementById('esm-img')!.getBoundingClientRect();
      return { ax: li.left, ay: li.top, gx: b.left + b.width / 2, gy: b.top + b.height / 2, il: img.left, it: img.top, iw: img.width, ih: img.height };
    }, id);
    await expect(pin).toBeVisible();
    const dx = 160, dy = 50;
    await page.mouse.move(g.gx, g.gy);
    await page.mouse.down();
    await page.mouse.move(g.gx + dx / 2, g.gy + dy / 2, { steps: 6 });
    await page.mouse.move(g.gx + dx, g.gy + dy, { steps: 6 });
    await page.mouse.up();
    const want = { x: (g.ax + dx - g.il) / g.iw * 100, y: (g.ay + dy - g.it) / g.ih * 100 };
    const got = await domPct(page, id);
    expect(Math.abs(got.x - want.x)).toBeLessThan(0.3);
    expect(Math.abs(got.y - want.y)).toBeLessThan(0.3);
    await waitSaved(page);
    await page.reload();
    const saved = await domPct(page, id);
    expect(Math.abs(saved.x - got.x)).toBeLessThan(0.05);
    expect(Math.abs(saved.y - got.y)).toBeLessThan(0.05);

    // ArrowRight on a focused marker: +1%. The bar shows a pending state until the save lands.
    await enterEdit(page);
    await poiBtn(page, id).focus();
    await page.keyboard.press('ArrowRight');
    const moved = await domPct(page, id);
    expect(moved.x).toBeCloseTo(saved.x + 1, 1);
    expect(moved.y).toBeCloseTo(saved.y, 1);
    await expect(page.locator('#esm-bar-status')).not.toContainText('All changes saved');   // inside the 600 ms debounce
    await waitSaved(page);
    await page.reload();
    expect((await domPct(page, id)).x).toBeCloseTo(saved.x + 1, 1);
  });

  test('a late reply to the first save does not undo the second drag', async ({ page }) => {
    await ensureMap(page);
    const [id] = await seedMarkers(page, [{ label: `${PREFIX}Stale`, x: 20, y: 60 }]);
    await openMap(page, EDIT_EVENT);
    await enterEdit(page);
    await expect(poiBtn(page, id)).toBeAttached();

    let n = 0;
    const route = /EventAjax\/sitemap_poi_save\//;
    await page.route(route, async r => {
      n++;
      if (n === 1) {                                    // the server takes it at once; the reply comes 1.5 s late
        const res = await r.fetch();
        await new Promise(done => setTimeout(done, 1500));
        await r.fulfill({ response: res });
      } else {
        await r.continue();
      }
    });

    async function dragBy(dx: number, dy: number) {
      const b = await page.locator(`.esm-poi[data-id="${id}"] .esm-pin`).boundingBox();
      const cx = b!.x + b!.width / 2, cy = b!.y + b!.height / 2;
      await page.mouse.move(cx, cy);
      await page.mouse.down();
      await page.mouse.move(cx + dx, cy + dy, { steps: 8 });
      await page.mouse.up();
    }
    await dragBy(120, 0);
    await dragBy(80, 40);
    const second = await domPct(page, id);
    await expect(page.locator('#esm-bar-status')).toHaveAttribute('data-state', 'idle', { timeout: 15_000 });
    await page.waitForTimeout(500);
    expect(n).toBeGreaterThanOrEqual(2);
    const after = await domPct(page, id);
    expect(Math.abs(after.x - second.x)).toBeLessThan(0.05);
    expect(Math.abs(after.y - second.y)).toBeLessThan(0.05);
    await page.unroute(route);
    await page.reload();
    const saved = await domPct(page, id);
    expect(Math.abs(saved.x - second.x)).toBeLessThan(0.05);
    expect(Math.abs(saved.y - second.y)).toBeLessThan(0.05);
  });

  test('label in place: double-click a marker, type, Enter', async ({ page }) => {
    await ensureMap(page);
    const [id] = await seedMarkers(page, [{ label: `${PREFIX}Inline old`, x: 55, y: 40 }]);
    await openMap(page, EDIT_EVENT);
    await enterEdit(page);
    await page.locator(`.esm-poi[data-id="${id}"] .esm-pin`).dblclick();
    const input = page.locator('.esm-label-input');
    await expect(input).toBeVisible();
    await input.fill(`${PREFIX}Inline new`);
    await input.press('Enter');
    await waitSaved(page);
    await expect(poiLi(page, id).locator('.esm-label')).toHaveText(`${PREFIX}Inline new`);
  });

  test('delete asks in the page, not with a native dialog', async ({ page }) => {
    await ensureMap(page);
    const [id] = await seedMarkers(page, [{ label: `${PREFIX}Delete me`, x: 70, y: 70 }]);
    await openMap(page, EDIT_EVENT);
    await enterEdit(page);
    await poiBtn(page, id).focus();
    await page.keyboard.press('Delete');
    await expect(page.locator('#kn-confirm-overlay')).toBeVisible();
    await page.locator('#kn-confirm-ok-btn').click();
    await expect(poiLi(page, id)).toHaveCount(0);
    await waitSaved(page);
    await page.reload();
    await expect(poiLi(page, id)).toHaveCount(0);
  });

  test('labels stay inside the picture for markers on every corner and side; no sideways scroll', async ({ page, browser, baseURL }) => {
    await ensureMap(page);
    const edges: Seed[] = [
      [0, 0], [50, 0], [100, 0], [0, 50], [100, 50], [0, 100], [50, 100], [100, 100],
    ].map(([x, y], i) => ({ label: `${PREFIX}Edge ${i} with a rather long name`, x, y }));
    await seedMarkers(page, edges);
    const anon = await browser.newContext({ baseURL });
    const ap = await anon.newPage();
    await checkGeometryAllWidths(ap, EDIT_EVENT, { labels: true });
    await ap.setViewportSize({ width: 390, height: 800 });
    for (const theme of ['light', 'dark']) {
      await ap.addInitScript(t => localStorage.setItem('ork_theme', t), theme);
      await openMap(ap, EDIT_EVENT);
      const [sw, iw] = await ap.evaluate(() => [document.documentElement.scrollWidth, window.innerWidth]);
      expect(sw, `${theme} scrollWidth`).toBeLessThanOrEqual(iw);
    }
    await anon.close();
  });

  test('schedule: the location list offers the place; the quick line resolves it; the row links to the map', async ({ page }) => {
    await ensureMap(page);
    const [id] = await seedMarkers(page, [{ label: PLACE, x: 45, y: 45 }]);

    // The schedule form's Location list.
    await openSchedule(page);
    await page.getByRole('button', { name: 'Add Schedule Item' }).click();
    await expect(page.locator('#ev-schedule-modal')).toBeVisible();
    await page.locator('#ev-sched-location').fill(`${PREFIX}Main`);
    await expect(page.locator('#ev-sched-location-ac .ev-sched-loc-item', { hasText: PLACE })).toBeVisible();
    await closeScheduleModal(page);

    // The quick line.
    await openSchedule(page, 'board');
    await page.locator('.evb-edit-btn').click();
    const line = page.locator('.evb-quickline .evb-entry-input');
    await line.fill(`sat 4pm Tournament at ${PLACE}`);
    const chip = page.locator('.evb-chip[data-part="location"]');
    await expect(chip).toContainText(PLACE);
    await expect(chip.locator('.esm-pin')).toHaveCount(1);
    await line.press('Enter');
    await expect(page.locator('.evb-save-state')).toHaveText('All changes saved');
    await page.locator('.evb-done').click();

    // The list row links to the map and the marker rings.
    await openSchedule(page, 'list');
    const link = page.locator('#ev-schedule-container .esm-place-link', { hasText: PLACE });
    await expect(link.first()).toBeVisible();
    await link.first().click();
    await expect(page.locator('#esm-root')).toBeVisible();
    await expect(poiLi(page, id)).toHaveClass(/esm-ring/);
  });

  test('renaming a place updates the schedule row, its link and the places list without a reload', async ({ page }) => {
    await ensureMap(page);
    const [id] = await seedMarkers(page, [{ label: PLACE, x: 45, y: 45 }]);
    await seedRow(page, `${PREFIX}Rename probe`, PLACE);
    await openMap(page, EDIT_EVENT);
    const renamed = `${PREFIX}Main Field`;
    await enterEdit(page);
    await poiBtn(page, id).focus();
    await page.keyboard.press('Enter');
    const input = page.locator('#esm-ed-label');
    await expect(input).toBeVisible();
    await input.fill(renamed);
    await input.press('Enter');
    await waitSaved(page);
    await page.locator('#esm-done-btn').click();

    // No reload: the places list and the schedule follow the rename.
    await expect(page.locator(`.esm-place-row[data-place="${renamed}"] .esm-place-count`)).toHaveText('1');
    await expect(page.locator(`.esm-place-row[data-place="${PLACE}"]`)).toHaveCount(0);
    await showTab(page, 'ev-tab-schedule');
    await page.locator('[data-ev-view="list"]').click();
    const row = page.locator('#ev-schedule-container tr[data-schedule-id]', { hasText: `${PREFIX}Rename probe` }).first();
    await expect(row).toContainText(renamed);
    await expect(row).not.toContainText(PLACE);
    await expect(row.locator(`.esm-place-link[data-place="${renamed}"]`)).toHaveCount(1);
  });

  test('replacing the picture with a different shape asks what to do with the markers', async ({ page }) => {
    await ensureMap(page);
    test.skip(!uploadedByRun, 'the edit event already has a site map; the run does not replace its picture');
    await seedMarkers(page, [{ label: `${PREFIX}Replace probe`, x: 50, y: 50 }]);
    await openMap(page, EDIT_EVENT);
    await enterEdit(page);
    const [chooser] = await Promise.all([
      page.waitForEvent('filechooser'),
      page.locator('#esm-replace-btn').click(),
    ]);
    await chooser.setFiles({ name: 'e2e-tall.png', mimeType: 'image/png', buffer: makePng(400, 800) });   // 2:1 became 1:2
    const dlg = page.locator('#esm-replace-dialog');
    await expect(dlg).toBeVisible({ timeout: 20_000 });
    await expect(dlg).toContainText('different shape');
    for (const name of ['Keep markers', 'Remove all markers', 'Cancel']) {
      await expect(dlg.getByRole('button', { name })).toBeVisible();
    }
    await dlg.getByRole('button', { name: 'Keep markers' }).click();
    await expect(page.locator('#esm-replace-overlay')).toBeHidden();
    await expect(page.locator('#esm-bar-status')).toContainText(/Picture replaced|Markers kept/);
    await expect(page.locator('.esm-label', { hasText: `${PREFIX}Replace probe` })).toHaveCount(1);
  });

  test('removing the map keeps the schedule text', async ({ page }) => {
    await ensureMap(page);
    test.skip(!uploadedByRun, 'the edit event already has a site map; the run does not remove its picture');
    await seedMarkers(page, [{ label: PLACE, x: 40, y: 40 }]);
    await seedRow(page, `${PREFIX}Remove probe`, PLACE);
    await openMap(page, EDIT_EVENT);
    await enterEdit(page);
    await page.locator('#esm-remove-btn').click();
    await expect(page.locator('#kn-confirm-overlay')).toBeVisible();
    await expect(page.locator('#kn-confirm-overlay')).toContainText('Schedule items keep their location text');
    await page.locator('#kn-confirm-ok-btn').click();
    await expect(page.locator('#esm-img')).toHaveCount(0, { timeout: 15_000 });
    await expect(page.locator('#esm-upload-btn')).toBeVisible();
    uploadedByRun = false;                                  // nothing left to clean
    await openSchedule(page, 'list');
    const row = page.locator('#ev-schedule-container tr[data-schedule-id]', { hasText: `${PREFIX}Remove probe` }).first();
    await expect(row).toContainText(PLACE);
    await expect(row.locator('.esm-place-link')).toHaveCount(0);   // plain text now
  });
});
