/**
 * Scrollery print artwork (scrollery-print-art.js) and the gated Print button.
 *
 * Needs no ORK3 server or database: the page is built here round the real script and
 * the real print gate, and every request is answered by the test.
 *
 *   npx playwright test tests/e2e/scrollery-print-art.spec.ts --project=chromium
 */
import { test, expect, Page } from '@playwright/test';
import { readFileSync } from 'fs';
import { join } from 'path';
import { deflateSync, crc32 } from 'zlib';

const FRONT = join(__dirname, '../../orkui/template/revised-frontend');
const SCRIPT = readFileSync(join(FRONT, 'script/scrollery-print-art.js'), 'utf8');
const TPL = readFileSync(join(FRONT, 'Scrollery_render.tpl'), 'utf8');
const FIREFOX = 'Mozilla/5.0 (X11; Linux x86_64; rv:140.0) Gecko/20100101 Firefox/140.0';

type Paint = (x: number, y: number) => [number, number, number, number];

function png(w: number, h: number, paint: Paint): Buffer {
  const raw = Buffer.alloc((w * 4 + 1) * h);
  for (let y = 0; y < h; y++) {
    for (let x = 0; x < w; x++) { raw.set(paint(x, y), y * (w * 4 + 1) + 1 + x * 4); }
  }
  const chunk = (type: string, data: Buffer) => {
    const body = Buffer.concat([Buffer.from(type), data]);
    const out = Buffer.alloc(body.length + 8);
    out.writeUInt32BE(data.length, 0);
    body.copy(out, 4);
    out.writeUInt32BE(crc32(body), body.length + 4);
    return out;
  };
  const head = Buffer.alloc(13);
  head.writeUInt32BE(w, 0);
  head.writeUInt32BE(h, 4);
  head.set([8, 6, 0, 0, 0], 8);
  return Buffer.concat([
    Buffer.from([137, 80, 78, 71, 13, 10, 26, 10]),
    chunk('IHDR', head), chunk('IDAT', deflateSync(raw)), chunk('IEND', Buffer.alloc(0)),
  ]);
}

const PICTURES: Record<string, Buffer> = {
  '/ground.png': png(255, 330, () => [230, 210, 180, 255]),
  '/frame.png': png(255, 330, (x, y) => (x < 20 || x > 234 || y < 20 || y > 309 ? [90, 30, 140, 255] : [0, 0, 0, 0])),
  '/signature.png': png(1200, 600, (x, y) => (Math.abs(x / 2 - y) < 20 ? [0, 0, 0, 255] : [0, 0, 0, 0])),
};

function certificate(opts: { style?: string; award?: string } = {}): string {
  return `<div class="scroll-page"><div class="sc-paper">
    <div class="sc-paper-trim"><div class="award-template" data-order="lion" style="${opts.style ?? ''}">
      <img src="/ground.png" width="2550" height="3300"><img src="/frame.png" width="2550" height="3300"><div class="probe"></div>
      <div class="Award">${opts.award ?? '<p>For service</p>'}</div>
    </div></div></div></div>`;
}

const CSS = `body{margin:0}.scroll-page{position:relative;width:2550px;height:3300px;overflow:hidden}
  .sc-paper,.sc-paper-trim,.award-template,.award-template>*{position:absolute;inset:0}
  .award-template>.probe{inset:auto;left:1000px;top:1000px;width:500px;height:500px}
  [data-scroll-plain="1"] .probe{background:#f00}`;

async function open(page: Page, certs: string[], script = SCRIPT) {
  await page.route('**/*', (route) => {
    const url = new URL(route.request().url());
    if (url.pathname === '/art.js') { return route.fulfill({ contentType: 'text/javascript', body: script }); }
    if (PICTURES[url.pathname]) { return route.fulfill({ contentType: 'image/png', body: PICTURES[url.pathname] }); }
    if (url.pathname === '/') {
      return route.fulfill({
        contentType: 'text/html',
        body: `<!doctype html><style>${CSS}</style><body class="scroll-surface">${certs.join('')}
          <script>window.ScrolleryAutofit = { ready: Promise.resolve() };</script><script src="/art.js"></script></body>`,
      });
    }
    return route.fulfill({ status: 404, body: '' });
  });
  await page.goto('http://scrollery.test/');
}

const prepare = (page: Page) => page.evaluate(() => (window as any).ScrolleryPrintArt.prepare());
const flats = (page: Page) => page.evaluate(() => [...document.querySelectorAll<HTMLImageElement>('.sc-flat')].map((i) => i.src));

/** The colour the flattened artwork has at a point of the 2550 x 3300 sheet. */
const colourAt = (page: Page, x: number, y: number) => page.evaluate(async ([px, py]) => {
  const c = document.createElement('canvas');
  c.width = 255; c.height = 330;
  const g = c.getContext('2d')!;
  for (const i of document.querySelectorAll<HTMLImageElement>('.sc-flat')) {
    await i.decode();
    g.drawImage(i, 0, 0, 255, 330);
  }
  return [...g.getImageData(px / 10, py / 10, 1, 1).data].slice(0, 3);
}, [x, y]);

const near = (got: number[], want: number[]) => got.every((v, i) => Math.abs(v - want[i]) < 16);

for (const [engine, userAgent] of [['one JPEG', undefined], ['two layers', FIREFOX]] as const) {
  test.describe(`artwork as ${engine}`, () => {
    if (userAgent) { test.use({ userAgent }); }

    test('is drawn whole', async ({ page }) => {
      await open(page, [certificate()]);
      await prepare(page);
      expect((await flats(page)).length).toBe(userAgent ? 2 : 1);
      expect(near(await colourAt(page, 1250, 1250), [230, 210, 180])).toBe(true);
      expect(near(await colourAt(page, 100, 100), [90, 30, 140])).toBe(true);
    });

    test('never mixes parchment with plain paper switched on midway', async ({ page }) => {
      await page.addInitScript(() => {
        const real = window.fetch;
        const gate = new Promise<void>((resolve) => { (window as any).release = resolve; });
        window.fetch = (...a) => { (window as any).asked = true; return gate.then(() => real(...a)); };
      });
      await open(page, [certificate()]);
      await page.waitForFunction(() => (window as any).asked);
      await page.evaluate(() => { document.body.setAttribute('data-scroll-plain', '1'); (window as any).release(); });
      await prepare(page);
      expect(near(await colourAt(page, 1250, 1250), [255, 0, 0])).toBe(true);
      await page.evaluate(() => document.body.removeAttribute('data-scroll-plain'));
      await prepare(page);
      expect(near(await colourAt(page, 1250, 1250), [230, 210, 180])).toBe(true);
    });
  });
}

test('a picture shrunk for a small box is redone when the box grows', async ({ page }) => {
  await open(page, [certificate({ award: '<img id="sig" src="/signature.png" style="width:300px;height:150px">' })]);
  await prepare(page);
  const width = () => page.evaluate(async () => {
    const i = document.querySelector<HTMLImageElement>('#sig')!;
    await i.decode();
    return (await createImageBitmap(await (await fetch(i.currentSrc)).blob())).width;
  });
  expect(await width()).toBe(200);
  await page.evaluate(() => { document.querySelector<HTMLElement>('#sig')!.style.cssText = 'width:900px;height:450px'; });
  await prepare(page);
  expect(await width()).toBe(600);
  await page.evaluate(() => { document.querySelector<HTMLElement>('#sig')!.style.cssText = 'width:1500px;height:750px'; });
  await expect.poll(width).toBe(1200);   // with no print asked for: Ctrl+P must find it right
});

test('nothing is measured before autofit has finished', async ({ page }) => {
  await page.addInitScript(() => { document.addEventListener('DOMContentLoaded', () => document.body.setAttribute('data-scroll-plain', '1')); });
  await open(page, [certificate()], `window.ScrolleryAutofit.ready = new Promise(function (r) { window.fitted = r; });${SCRIPT}`);
  await page.waitForTimeout(1500);
  expect(await flats(page)).toEqual([]);
  await page.evaluate(() => (window as any).fitted());
  await prepare(page);
  expect((await flats(page)).length).toBe(1);
});

test('scrolls that differ only in the signature lift share one picture', async ({ page }) => {
  await open(page, [
    certificate({ style: '--sc-sign-lift-want:300px;' }),
    certificate({ style: '--sc-sign-lift-want: 300px; --sc-sign-lift: 40px;' }),
    certificate({ style: '--sc-sign-lift-want: 300px; --sc-sign-lift: 220px;' }),
  ]);
  await prepare(page);
  const got = await flats(page);
  expect(got.length).toBe(3);
  expect(new Set(got).size).toBe(1);

  await page.evaluate(() => {
    document.querySelector<HTMLElement>('.award-template')!.style.setProperty('--sc-sign-lift', '99px');
    window.dispatchEvent(new Event('beforeprint'));
  });
  expect((await flats(page)).length).toBe(3);
});

test('one unreadable picture does not stop the certificates after it', async ({ page }) => {
  await open(page, [
    certificate({ award: '<img src="http://elsewhere.test/signature.png" style="width:300px;height:150px">' }),
    certificate({ style: 'color:red;' }),
  ]);
  await prepare(page);
  expect((await flats(page)).length).toBe(2);
});

test('a picture that never settles does not hold up the rest', async ({ page }) => {
  await page.addInitScript(() => {
    const real = HTMLImageElement.prototype.decode;
    HTMLImageElement.prototype.decode = function () { return this.src.startsWith('blob:') ? new Promise(() => {}) : real.call(this); };
  });
  await open(page, [certificate({ award: '<img src="/signature.png" style="width:300px;height:150px">' })],
    SCRIPT.replace(/LOOSE_MS = \d+/, 'LOOSE_MS = 300'));
  await prepare(page);
  expect((await flats(page)).length).toBe(1);
});

test.describe('an engine that draws a sheet before its pictures are in', () => {
  test.use({ userAgent: FIREFOX });

  /* Stands in for WebKit: `times` drawings of the sheet come out alike and wrong. */
  const early = (page: Page, times: number) => page.addInitScript((n) => {
    const real = CanvasRenderingContext2D.prototype.drawImage as any;
    (window as any).sheets = 0;
    CanvasRenderingContext2D.prototype.drawImage = function (this: CanvasRenderingContext2D, what: any, ...a: any[]) {
      real.call(this, what, ...a);
      if (!/^data:image\/svg/.test(what.src || '')) { return; }
      if (++(window as any).sheets > n) { return; }
      this.fillStyle = '#0a0';
      this.fillRect(0, 0, 2550, 1650);
      this.fillStyle = '#00a';
      this.fillRect(0, 1650, 2550, 1650);
      this.fillStyle = '#f0f';
      this.fillRect(0, 3300, 2550, 8);
    } as any;
  }, times);

  test('waits for the whole of it', async ({ page }) => {
    await early(page, 4);
    await open(page, [certificate()]);
    await prepare(page);
    expect((await flats(page)).length).toBe(2);
    expect(near(await colourAt(page, 1250, 1250), [230, 210, 180])).toBe(true);
  });

  test('gives up, keeps the plates and stops drawing', async ({ page }) => {
    await early(page, 1e9);
    await open(page, [certificate()], SCRIPT.replace(/EACH_MS = \d+/, 'EACH_MS = 1500'));
    await prepare(page);
    expect(await flats(page)).toEqual([]);
    expect(await page.locator('iframe').count()).toBe(0);
    const drawn = await page.evaluate(() => (window as any).sheets);
    await page.waitForTimeout(1500);
    expect(await page.evaluate(() => (window as any).sheets)).toBeLessThanOrEqual(drawn + 1);
  });
});

test.describe('the Print button', () => {
  const from = TPL.indexOf('(function () {', TPL.indexOf('scPrintWhenReady — the one gated print'));
  const GATE = TPL.slice(from, TPL.indexOf('</script>', from));

  test.beforeEach(async ({ page }) => {
    await page.clock.install();
    await page.setContent('<button id="sc-print">Print</button>');
    await page.evaluate((gate) => {
      const w = window as any;
      w.printed = 0;
      w.print = () => { w.printed++; };
      w.ScrolleryPrintArt = { prepare: (fn: any) => { fn(3, 25); w.tell = fn; return new Promise((r) => { w.finish = r; }); } };
      // eslint-disable-next-line no-eval
      (0, eval)(gate);
    }, GATE);
    await page.click('#sc-print');
    await expect(page.locator('#sc-print')).toHaveText('Preparing 3 of 25…');
  });
  const printed = (page: Page) => page.evaluate(() => (window as any).printed);

  test('ignores a second click at first, then offers to print now', async ({ page }) => {
    /* Not click(): that waits for aria-disabled to go, which is the thing under test. */
    await page.dispatchEvent('#sc-print', 'click');
    expect(await printed(page)).toBe(0);
    await page.clock.fastForward(5000);
    await expect(page.locator('#sc-print')).toHaveText('Print now (3 of 25 ready)');
    await page.click('#sc-print');
    expect(await printed(page)).toBe(1);
    await expect(page.locator('#sc-print')).toHaveText('Print');
    await page.evaluate(() => { (window as any).tell(9, 25); (window as any).finish(); });
    await expect(page.locator('#sc-print')).toHaveText('Print');
    await page.clock.fastForward(300000);
    expect(await printed(page)).toBe(1);
  });

  test('prints in the end even if the artwork never finishes', async ({ page }) => {
    await page.clock.fastForward(240000);
    expect(await printed(page)).toBe(1);
    await expect(page.locator('#sc-print')).toHaveText('Print');
  });

  test('prints once when the artwork is ready', async ({ page }) => {
    await page.evaluate(() => (window as any).finish());
    await expect.poll(() => printed(page)).toBe(1);
  });
});
