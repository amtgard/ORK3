/**
 * recorder.js: drives the real ORK UI and writes high-resolution stills plus a
 * timeline (shots.json). render.py turns those into the video and draws the
 * cursor, halo, arrow, spotlight and captions. See README.md.
 *
 * Captions may mark words with **double asterisks** to print them in the accent colour.
 * The narrator reads the caption, or opts.say when the spoken words should differ.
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

const PORTRAIT = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 100 100"><rect width="100" height="100" fill="#cbd5e0"/><circle cx="50" cy="40" r="18" fill="#718096"/><path d="M14 100a36 36 0 0 1 72 0z" fill="#718096"/></svg>';

const addStyle = (css) => {
  const add = () => { const s = document.createElement('style'); s.textContent = css; document.documentElement.appendChild(s); };
  if (document.documentElement) { add(); } else { document.addEventListener('DOMContentLoaded', add); }
};

async function open(demo, outDir) {
  fs.rmSync(outDir, { recursive: true, force: true });
  fs.mkdirSync(outDir, { recursive: true });
  const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_PATH || undefined, args: [`--host-resolver-rules=MAP ork.amtgard.com:80 ${LOCAL}`] });
  const context = await browser.newContext({ viewport: VIEW, deviceScaleFactor: DRAFT ? 1 : 8 / 3, timezoneId: 'America/Chicago' });
  context.setDefaultTimeout(6000);
  await context.route(/googletagmanager|cloudflareinsights/, (r) => r.abort());
  // Default portraits are not in the repository, so a local checkout shows broken images.
  // Always answer here: route.fetch() would ignore the host mapping and reach the live site.
  await context.route(/assets\/(players|heraldry\/player)\//, (r) => r.fulfill({ contentType: 'image/svg+xml', body: PORTRAIT }));
  const page = await context.newPage();
  page.on('pageerror', (e) => console.log('  page error:', e.message));
  await page.addInitScript(addStyle, DEV_ONLY_CSS);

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

  /**
   * A second, signed-out visitor on a phone. Its screen is shown inside a drawn phone on
   * a plain stage, so a viewer can tell whose screen they are looking at.
   */
  async function phone(route, label) {
    const W = 390, H = 610, SCALE = 610 / H, X = 800, Y = 40;       // the phone screen on the stage
    const own = await browser.newContext({ viewport: { width: W, height: H }, deviceScaleFactor: DRAFT ? 1 : 3, isMobile: true, hasTouch: true, timezoneId: 'America/Chicago' });
    own.setDefaultTimeout(6000);
    await own.route(/googletagmanager|cloudflareinsights/, (r) => r.abort());
    await own.route(/assets\/(players|heraldry\/player)\//, (r) => r.fulfill({ contentType: 'image/svg+xml', body: PORTRAIT }));
    const p = await own.newPage();
    await p.addInitScript(addStyle, DEV_ONLY_CSS);
    await p.goto(SITE + route); await p.waitForLoadState('networkidle', { timeout: 4000 }).catch(() => {});
    const stage = await context.newPage();
    await stage.setContent(`<style>body{margin:0;height:${VIEW.height}px;background:linear-gradient(135deg,#dfe7f1,#b9c7da);font-family:Inter,sans-serif;color:#1e2942;overflow:hidden}
      .t{position:absolute;left:110px;top:225px;width:560px}.t b{display:block;font-size:54px;line-height:1.12;letter-spacing:-1px}.t span{display:block;margin-top:18px;font-size:25px;line-height:1.4;color:#475569}
      .p{position:absolute;left:${X - 14}px;top:${Y - 20}px;width:${W * SCALE + 28}px;height:${H * SCALE + 40}px;border-radius:40px;background:#111827;box-shadow:0 24px 60px rgba(15,23,42,.45)}
      img{position:absolute;left:14px;top:20px;width:${W * SCALE}px;height:${H * SCALE}px;border-radius:22px;background:#fff}</style>
      <div class="t"><b></b><span></span></div><div class="p"><img></div>`);
    await stage.evaluate(([a, b]) => { document.querySelector('.t b').textContent = a; document.querySelector('.t span').textContent = b; }, label);
    const snap = async () => {
      const png = await p.screenshot({ type: 'jpeg', quality: 95 });
      await stage.evaluate((src) => { const i = document.querySelector('img'); i.src = src; return i.decode(); }, 'data:image/jpeg;base64,' + png.toString('base64'));
      const file = String(++count).padStart(4, '0') + '.jpg';
      await stage.screenshot({ path: path.join(outDir, file), type: 'jpeg', quality: 93 });
      return file;
    };
    const rect = async (t) => {
      if (!t) { return [X, Y, W * SCALE, H * SCALE]; }
      const b = await p.locator(t).first().boundingBox();
      const top = Math.max(0, b.y), bottom = Math.min(H, b.y + b.height);
      return [X + b.x * SCALE, Y + top * SCALE, b.width * SCALE, (bottom - top) * SCALE].map((v) => Math.round(v * 10) / 10);
    };
    const add = (shot) => push({ flat: true, ...shot });            // flat: keep the whole stage in view
    return {
      page: p,
      async point(targets, caption, opts = {}) {
        const list = Array.isArray(targets) ? targets : [targets];
        const rects = [];
        for (const t of list) { rects.push(await rect(t)); }
        await add({ kind: 'point', img: [await snap()], rects, caption, ...opts });
      },
      async tap(target, caption, opts = {}) {
        const r = await rect(target);
        await add({ kind: 'click', img: [await snap()], rects: [r], at: r, caption, ...opts });
        await p.locator(target).first().click();
        await p.waitForLoadState('networkidle', { timeout: 5000 }).catch(() => {});
        await p.waitForTimeout(opts.wait || 500);
      },
      async type(target, text, caption, opts = {}) {
        await p.locator(target).first().click(); await p.waitForTimeout(200);
        const img = [await snap()];
        for (let i = 0; i < text.length; i += 2) { await p.keyboard.type(text.slice(i, i + 2)); img.push(await snap()); }
        await p.waitForTimeout(700); img.push(await snap());
        await add({ kind: 'type', img, rects: [await rect(target)], caption, chars: text.length, ...opts });
      },
      async scrollTo(target, where = 0.4) {
        const [from, to] = await p.locator(target).first().evaluate((el, w) => {
          const r = el.getBoundingClientRect();
          return [scrollY, Math.max(0, Math.min(document.documentElement.scrollHeight - innerHeight, scrollY + r.top + r.height / 2 - innerHeight * w))];
        }, where);
        for (let i = 1; i <= 12; i++) { const t = i / 12; await p.evaluate((y) => scrollTo(0, y), from + (to - from) * t * t * (3 - 2 * t)); pre.push(await snap()); }
      },
      async close() { await own.close(); await stage.close(); },
    };
  }

  const api = {
    page, settle, phone,
    async goto(route) { await page.goto(SITE + route); await page.waitForLoadState('networkidle', { timeout: 4000 }).catch(() => {}); await settle(); },

    /** Full-screen card. items makes a list. */
    card(title, subtitle, opts = {}) { shots.push({ kind: 'card', title, subtitle, chapter: { ...chapter }, pre: [], ...opts }); },
    chapter(title, subtitle, opts = {}) { chapter = { n: chapter.n + 1, title }; camera = null; api.card(title, subtitle, { number: chapter.n, ...opts }); },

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
      if (opts.until) { await loc(opts.until).waitFor(); }              // e.g. slow search results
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

  // The logo is an SVG; draw it once as a transparent picture for the title cards.
  const art = await context.newPage();
  const svg = fs.readFileSync(path.join(__dirname, '../../assets/images/logo-ork-wide-ondark.svg')).toString('base64');
  await art.setContent(`<style>body{margin:0;background:transparent}</style><img width="900" src="data:image/svg+xml;base64,${svg}">`);
  await art.locator('img').evaluate((i) => i.decode());
  await art.locator('img').screenshot({ path: path.join(outDir, 'logo.png'), omitBackground: true });
  await art.close();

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
