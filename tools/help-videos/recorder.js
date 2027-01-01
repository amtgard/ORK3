/**
 * recorder.js: drives the real ORK UI and writes high-resolution stills plus a
 * timeline (shots.json). render.py turns those into the video and draws the
 * cursor, halo, arrow, spotlight and captions. See README.md.
 *
 * Captions may mark words with **double asterisks** to print them in the accent colour.
 */
const fs = require('fs');
const path = require('path');
const { chromium } = require('playwright');

const SITE = 'http://ork.amtgard.com/orkui/index.php?Route=';
const LOCAL = process.env.ORK_LOCAL || '127.0.0.1:19080';
const DRAFT = !!process.env.DRAFT; // quick low-resolution pass
const VIEW = { width: 1440, height: 690 };

// The dev site differs from the live one in ways a viewer should not see.
const DEV_ONLY_CSS = `
  #ork-env-banner { display: none !important; }
  html::-webkit-scrollbar { width: 0 !important; }
  *, *::before, *::after { animation-duration: 0s !important; transition-duration: 0s !important; caret-color: transparent; }
  /* The Amtgard-wide survey list is real data, not part of the demo park. */
  .sv-hide-real { display: none !important; }`;

async function open(demo, outDir) {
  fs.rmSync(outDir, { recursive: true, force: true });
  fs.mkdirSync(outDir, { recursive: true });
  const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_PATH || undefined, args: [`--host-resolver-rules=MAP ork.amtgard.com:80 ${LOCAL}`] });
  const context = await browser.newContext({ viewport: VIEW, deviceScaleFactor: DRAFT ? 1 : 8 / 3, timezoneId: 'America/Chicago' });
  context.setDefaultTimeout(6000);
  await context.route(/googletagmanager|cloudflareinsights/, (r) => r.abort());
  // Default portraits are not in the repository, so a local checkout shows broken images.
  // Always answer here: route.fetch() would ignore the host mapping and reach the live site.
  await context.route(/assets\/(players|heraldry\/player)\//, (r) => r.fulfill({ contentType: 'image/svg+xml', body: '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 100 100"><rect width="100" height="100" fill="#cbd5e0"/><circle cx="50" cy="40" r="18" fill="#718096"/><path d="M14 100a36 36 0 0 1 72 0z" fill="#718096"/></svg>' }));
  const page = await context.newPage();
  page.on('pageerror', (e) => console.log('  page error:', e.message));
  await page.addInitScript((css) => {
    const add = () => { const s = document.createElement('style'); s.textContent = css; document.documentElement.appendChild(s); };
    if (document.documentElement) { add(); } else { document.addEventListener('DOMContentLoaded', add); }
  }, DEV_ONLY_CSS);

  const shots = [];
  let chapter = { n: 0, title: '' };
  let camera = null;
  let pre = [];
  let count = 0;

  const loc = (t) => (typeof t === 'string' ? page.locator(t).first() : t);
  const settle = (ms = 450) => page.waitForTimeout(ms);

  // Search boxes reach every park in the local database. Keep only demo players.
  const hideRealPeople = async () => {
    const hidden = await page.evaluate(() => {
      let n = 0;
      document.querySelectorAll('[class*="ac-item"], .ui-autocomplete li').forEach((el) => {
        const home = el.textContent.match(/\b([A-Z0-9]{1,4}):[A-Z0-9]{1,4}\b/);
        if (home && home[1] !== 'SVR') { el.remove(); n++; }
      });
      return n;
    });
    if (hidden) { console.log(`      (kept ${hidden} real players out of a search list)`); }
  };

  async function still() {
    await hideRealPeople();
    const file = String(++count).padStart(4, '0') + '.jpg';
    await page.screenshot({ path: path.join(outDir, file), type: 'jpeg', quality: 93 });
    return file;
  }

  async function rectOf(target) {
    const box = await loc(target).boundingBox();
    if (!box) { throw new Error('not visible: ' + target); }
    return [box.x, box.y, box.width, box.height].map((v) => Math.round(v * 10) / 10);
  }

  async function push(shot) {
    const cam = camera ? await rectOf(camera.target) : null;
    shots.push({ ...shot, pre, chapter: { ...chapter }, camera: cam, maxZoom: camera ? camera.maxZoom : 1 });
    pre = [];
    console.log(`${String(shots.length).padStart(3)} ${shot.kind.padEnd(6)} ${shot.caption || shot.title}`);
  }

  const api = {
    page, settle,
    async goto(route) { await page.goto(SITE + route); await page.waitForLoadState('networkidle', { timeout: 4000 }).catch(() => {}); await settle(); },

    /** Full-screen card. items makes a list. */
    card(title, subtitle, opts = {}) { shots.push({ kind: 'card', title, subtitle, chapter: { ...chapter }, pre: [], ...opts }); },
    chapter(title, subtitle) { chapter = { n: chapter.n + 1, title }; camera = null; api.card(title, subtitle, { number: chapter.n }); },

    /** One chapter. A draft run reports a broken scene and carries on, so one pass finds them all. */
    async scene(run) {
      const only = (process.env.ONLY || '').split(',').filter(Boolean).map(Number);
      if (only.length && !only.includes(chapter.n + 1)) { chapter.n += 1; return; }
      const n = chapter.n + 1;
      try { await run(); } catch (e) {
        if (!DRAFT) { throw e; }
        console.log(`!! chapter ${n}: ` + e.message.split('\n').slice(0, 5).join(' '));
        await page.screenshot({ path: path.join(outDir, `FAILED-${n}.png`) });
        process.exitCode = 1;
      }
      chapter.n = n; pre = []; camera = null;
    },

    /** Frame an element (usually an open dialog) until changed. null = whole page. */
    frame(target, maxZoom = 1.45) { camera = target ? { target, maxZoom } : null; },

    /** Point at one or more elements without clicking. */
    async point(targets, caption, opts = {}) {
      const list = Array.isArray(targets) ? targets : [targets];
      const rects = [];
      for (const t of list) { rects.push(await rectOf(t)); }
      await push({ kind: 'point', img: [await still()], rects, caption, ...opts });
    },

    /** Show the pointer travel to the element and click it, then really click it. */
    async click(target, caption, opts = {}) {
      const rects = [await rectOf(opts.halo || target)];
      const at = await rectOf(target);
      await push({ kind: 'click', img: [await still()], rects, at, caption, ...opts });
      await loc(target).click();
      await page.mouse.move(3, 400);
      await settle(opts.wait);
    },

    /** Type into a field, a couple of characters per still. */
    async type(target, text, caption, opts = {}) {
      await loc(target).click();
      await page.mouse.move(3, 400);
      await settle(200);
      const img = [await still()];
      const step = opts.step || 2;
      for (let i = 0; i < text.length; i += step) {
        await page.keyboard.type(text.slice(i, i + step));
        await page.waitForTimeout(30);
        img.push(await still());
      }
      await settle(700);
      img.push(await still());
      await push({ kind: 'type', img, rects: [await rectOf(target)], caption, chars: text.length, ...opts });
    },

    /** Smoothly scroll until the element sits at a fraction of the screen height. */
    async scrollTo(target, where = 0.45) {
      const [from, to] = await loc(target).evaluate((el, w) => {
        const r = el.getBoundingClientRect();
        const max = document.documentElement.scrollHeight - innerHeight;
        return [scrollY, Math.max(0, Math.min(max, scrollY + r.top + r.height / 2 - innerHeight * w))];
      }, where);
      if (Math.abs(to - from) < 8) { return; }
      for (let i = 1; i <= 12; i++) {
        const t = i / 12; const e = t * t * (3 - 2 * t);
        await page.evaluate((y) => scrollTo(0, y), from + (to - from) * e);
        pre.push(await still());
      }
      await settle(150);
    },

    async close() {
      fs.writeFileSync(path.join(outDir, 'shots.json'), JSON.stringify({ view: VIEW, demo: demo.park_id, shots }, null, 1));
      await browser.close();
      console.log(`${shots.length} shots, ${count} stills in ${outDir}`);
    },
  };

  // Sign in off camera and clear the one-time What's New window.
  await api.goto('Login');
  await page.fill('#lg-username', demo.username);
  await page.fill('#lg-password', demo.password);
  await page.click('#lg-submit-btn');
  await settle(1200);
  if (await page.locator('.wn-dismiss').count()) { await page.click('.wn-dismiss'); await settle(600); }
  return api;
}

module.exports = { open };
