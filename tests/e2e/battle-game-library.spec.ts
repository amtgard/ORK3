/**
 * Battle game library, phase 1 (write and keep), end to end. Local docker mirror only.
 *
 * Accounts (local password "password"): the "as _test" group signs in only as the test account _test, so it
 * can be run alone (-g "as _test"). The "as local players" group uses Dex_FF, who owns the games, and
 * Emily_BH, a second player who must not see them. Never sign in as admin here.
 *
 * Run:  npm run test:e2e:battlegames
 * Every test deletes the games it makes (through the UI where it can, else the JSON endpoint).
 */
import { test, expect, Browser, BrowserContext, Page } from '@playwright/test';
import * as fs from 'fs';
import * as path from 'path';

test.describe.configure({ mode: 'serial' });
test.setTimeout(120_000);

const SHOTS = process.env.ORK3_E2E_SHOTS || path.join(__dirname, '..', '..', 'tmp-shots');
fs.mkdirSync(SHOTS, { recursive: true });

const STAMP = new Date().toISOString().slice(5, 19).replace(/[-T:]/g, '');
const PASS = 'password';
const DEX = { u: 'Dex_FF' };
const EMILY = { u: 'Emily_BH' };

let browserRef: Browser;
let dex: { ctx: BrowserContext; page: Page };
let emily: { ctx: BrowserContext; page: Page };
const made: number[] = [];

// The game form's sections are collapsed cards (only Basics starts open): open one before touching its fields.
async function openSection(page: Page, id: string) {
  const toggle = page.locator('#bgl-sec-' + id + ' .bgl-sec-toggle');
  if ((await toggle.getAttribute('aria-expanded')) !== 'true') await toggle.click();
}

async function loginAs(browser: Browser, who: { u: string }, viewport = { width: 1280, height: 900 }) {
  const ctx = await browser.newContext({ viewport });
  const page = await ctx.newPage();
  await page.goto('./index.php?Route=Login');
  await page.fill('input[name="username"]', who.u);
  await page.fill('input[name="password"]', PASS);
  await page.click('button[type="submit"], input[type="submit"]');
  await page.waitForURL(/Route=Player\/profile\/\d+/, { timeout: 20_000 });
  await dismissWhatsNew(page);
  return { ctx, page };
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

/** Save and wait for the "Saved" status; returns the game id from the address bar once created. */
async function save(page: Page): Promise<number> {
  await page.click('#bgl-save');
  await expect(page.locator('#bgl-status')).toHaveText('Saved', { timeout: 15_000 });
  const m = page.url().match(/BattleGame\/edit\/(\d+)/);
  expect(m).not.toBeNull();
  return parseInt(m![1], 10);
}

/** Delete, Unshare, Print, "Use at my field" and the like sit under More on the game page. */
async function openMore(page: Page) {
  const more = page.locator('#bgl-more-actions');
  if ((await more.getAttribute('open')) === null) await more.locator('> summary').click();
}

/** The library's "Filters" drawer and the "More filters" group inside it. */
async function openFilters(page: Page) {
  for (const id of ['#bgl-filters', '#bgl-more']) {
    const box = page.locator(id);
    if ((await box.getAttribute('open')) === null) await box.locator('> summary').click();
  }
}

async function newGame(page: Page, title: string) {
  await page.goto('./index.php?Route=BattleGame/create/full');
  await expect(page.locator('#bgl-form')).toBeVisible();
  await page.fill('#bgl-f-title', title);
}

/** Delete through the endpoint with the page's own token (cleanup that must not depend on the UI under test). */
async function deleteViaApi(page: Page, id: number) {
  await page.goto('./index.php?Route=BattleGame/game/' + id);
  await page.evaluate(async (gid) => {
    const cfg = (window as any).BglConfig;
    const fd = new FormData();
    fd.append('id', String(gid));
    await fetch(cfg.uir + 'BattleGameAjax/delete', { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-CSRF-Token': cfg.csrf } });
  }, id);
}

/** A game that meets every sharing requirement (README section 6). */
function completeDoc(title: string) {
  return {
    core: { title, summary: 'E2E objective game', players_min: 6, team_structure: 'two_team', lives_mode: 'single', respawn_trigger: 'none' },
    modes: [{ mode: 'ditch', fit: 'designed' }],
    objectives: [{ key: 'o1', type: 'strike_target', role: 'win', params: {} }],
  };
}

async function api(page: Page, action: string, data: Record<string, string>) {
  return page.evaluate(async ([a, d]) => {
    const cfg = (window as any).BglConfig;
    const fd = new FormData();
    Object.keys(d as any).forEach((k) => fd.append(k, (d as any)[k]));
    const r = await fetch(cfg.uir + 'BattleGameAjax/' + a, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-CSRF-Token': cfg.csrf } });
    return r.json();
  }, [action, data] as [string, Record<string, string>]);
}

/** A game made through the endpoint; the caller cleans it up. */
async function makeFor(page: Page, doc: object): Promise<{ id: number }> {
  await page.goto('./index.php?Route=BattleGame/create');
  const r = await api(page, 'create', { game: JSON.stringify(doc) });
  expect(r.status).toBe(0);
  return { id: r.id };
}

async function makeGame(page: Page, doc: object, visibility?: string): Promise<{ id: number }> {
  const r = await makeFor(page, doc);
  made.push(r.id);
  if (visibility) {
    const v = await api(page, 'set_visibility', { id: String(r.id), visibility });
    expect(v.status).toBe(0);
  }
  return { id: r.id };
}

// ------------------------------------------------------------------------------------------------
// The quick paths, signed in as the test account only. Every test deletes the game it makes.
// ------------------------------------------------------------------------------------------------

test.describe('as _test', () => {
  const TEST = { u: '_test' };
  let me: { ctx: BrowserContext; page: Page };
  let mine: number[] = [];

  test.beforeAll(async ({ browser }) => {
    me = await loginAs(browser, TEST);
  });

  test.afterEach(async () => {
    if (!mine.length) return;
    // Quick add is a light page that holds the token the endpoint needs.
    await me.page.goto('./index.php?Route=BattleGame/create');
    for (const id of mine) expect((await api(me.page, 'delete', { id: String(id) })).status).toBe(0);
    mine = [];
  });

  test.afterAll(async () => {
    await me?.ctx.close();
  });

  /** The first-visit modals (What's New and the like) sit over the page until they are dismissed. */
  async function open(route: string) {
    await me.page.goto('./index.php?Route=' + route);
    await dismissWhatsNew(me.page);
    for (const name of ['Skip for now', 'Got it!']) {
      const b = me.page.getByRole('button', { name });
      if (await b.first().isVisible().catch(() => false)) await b.first().click();
    }
  }

  const idFrom = (re: RegExp) => parseInt(me.page.url().match(re)![1], 10);

  test('quick add saves a game and shares it with the park', async () => {
    const p = me.page;
    const title = `E2E Quick ${STAMP}`;
    await open('BattleGame/create');
    await p.fill('#bglq-title', title);
    await p.fill('#bglq-summary', 'Hold the hill until the count ends.');
    await p.fill('#bglq-rules', 'Two teams start at opposite ends and fight for the hill.');
    await p.fill('#bglq-players', '6');
    for (const q of ['teams-two', 'deaths-one', 'win-last']) await p.locator('#bglq-r-' + q).check();
    await p.locator('input[name="mode"]').first().check();
    await expect(p.locator('#bglq-share')).toBeVisible();   // needs a home park on the account
    await p.click('#bglq-share');
    await expect(p).toHaveURL(/BattleGame\/game\/\d+/, { timeout: 20_000 });
    mine.push(idFrom(/BattleGame\/game\/(\d+)/));
    await expect(p.locator('.bgl-title')).toContainText(title);
    await expect(p.locator('input[name="bgl-visibility"][value="park"]')).toBeChecked();
  });

  test('"Start from" a starter game makes a copy that opens in the full form', async () => {
    const p = me.page;
    await open('BattleGame/create');
    const start = p.locator('#bglq-start');
    test.skip((await start.count()) === 0, 'no starter games are imported on this site');
    const like = (await start.locator('option').nth(1).innerText()).replace(/^Like /, '').trim();
    await start.selectOption({ index: 1 });
    await expect(p.locator('#bglq-title')).toBeHidden();
    await p.click('#bglq-copy');
    await expect(p).toHaveURL(/BattleGame\/edit\/\d+/, { timeout: 20_000 });
    mine.push(idFrom(/BattleGame\/edit\/(\d+)/));
    await expect(p.locator('#bgl-f-title')).toHaveValue(new RegExp(like.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')));
  });

  test('a player count of 14 leads with the best fits, each with Run', async () => {
    const p = me.page;
    const title = `E2E Fit ${STAMP}`;
    mine.push((await makeFor(p, completeDoc(title))).id);
    await open('BattleGame/index');
    await p.fill('#bgl-players', '14');
    await p.fill('#bgl-q', title);
    await p.click('#bgl-go');
    await expect(p.locator('.bgl-group-h').first()).toHaveText('Best for 14 players');
    const card = p.locator('.bgl-card').first();
    await expect(card).toContainText(title);
    await expect(card.getByRole('link', { name: 'Run', exact: true })).toBeVisible();
  });

  test('a new game saved in the full form gets a map without a reload', async () => {
    const p = me.page;
    await open('BattleGame/create/full');
    await p.fill('#bgl-f-title', `E2E Map ${STAMP}`);
    await p.evaluate(() => { (window as any).__sameDocument = true; });
    mine.push(await save(p));
    await p.locator('#bgl-sec-layouts').getByRole('button', { name: 'Add a map' }).click();
    expect(await p.evaluate(() => (window as any).__sameDocument)).toBe(true);
    await p.locator('.bgl-layout-add').getByRole('button', { name: 'Create map' }).click();
    await expect(p).toHaveURL(/BattleGame\/layout\/\d+/, { timeout: 20_000 });
    await expect(p.locator('.bgm-app')).toBeVisible();
  });
});

// ------------------------------------------------------------------------------------------------
// Everything below signs in as other local players.
// ------------------------------------------------------------------------------------------------

test.describe('as local players', () => {

test.beforeAll(async ({ browser }) => {
  browserRef = browser;
  dex = await loginAs(browser, DEX);
  emily = await loginAs(browser, EMILY);
});

test.afterAll(async () => {
  for (const id of made) {
    try { await deleteViaApi(dex.page, id); } catch (e) { /* already gone */ }
  }
  await dex?.ctx.close();
  await emily?.ctx.close();
});

test('the library opens from the user menu', async () => {
  const p = dex.page;
  // loginAs leaves the page on the player's profile, where the user menu lives.
  await p.click('.nav-avatar-btn');
  await p.click('.nav-dropdown-menu a:has-text("Battle Games")');
  await expect(p).toHaveURL(/Route=BattleGame\/index/);
  await expect(p.locator('h1')).toContainText('Battle Game Library');
});

test('a draft saves with a title alone and reopens', async () => {
  const p = dex.page;
  const title = `E2E Draft ${STAMP}`;
  await newGame(p, title);
  const id = await save(p);
  made.push(id);
  await p.goto('./index.php?Route=BattleGame/edit/' + id);
  await expect(p.locator('#bgl-f-title')).toHaveValue(title);
  await p.goto('./index.php?Route=BattleGame/index');
  await expect(p.locator('.bgl-card', { hasText: title })).toBeVisible();
});

test('an objective shows its own parameters, which survive a reload and show in the summary', async () => {
  const p = dex.page;
  const title = `E2E Flag ${STAMP}`;
  await newGame(p, title);
  await openSection(p, 'objectives');
  await p.click('[data-list=objectives] .bgl-add');
  await p.selectOption('#bgl-objectives0-type', 'capture_flag');
  await expect(p.locator('label', { hasText: 'Captures to win' })).toBeVisible();
  await p.fill('#bgl-o0-captures_to_win', '3');
  await expect(p.locator('#bgl-summary-strip')).toContainText('(3 to win)');
  const id = await save(p);
  made.push(id);
  await p.reload();
  await openSection(p, 'objectives');
  await expect(p.locator('#bgl-o0-captures_to_win')).toHaveValue('3');
  await expect(p.locator('#bgl-summary-strip')).toContainText('(3 to win)');
});

test('script in a title and in Markdown is saved and rendered inert', async () => {
  const p = dex.page;
  const title = `E2E XSS ${STAMP} <script>window.__x=1</script>`;
  await newGame(p, title);
  await openSection(p, 'text');
  await p.fill('#bgl-f-rules_md', 'Hello\n\n<img src=x onerror="window.__y=1">\n\n[bad](javascript:window.__y=2)');
  const id = await save(p);
  made.push(id);
  await p.goto('./index.php?Route=BattleGame/game/' + id);
  await expect(p.locator('.bgl-title')).toContainText('<script>');
  await expect(p.locator('.bgl-md[data-md=rules]')).toContainText('Hello');
  expect(await p.evaluate(() => (window as any).__x)).toBeUndefined();
  expect(await p.evaluate(() => (window as any).__y)).toBeUndefined();
  await expect(p.locator('.bgl-md img')).toHaveCount(0);
  await expect(p.locator('.bgl-md a[href^="javascript"]')).toHaveCount(0);
});

test('another player sees "Battle game not found." for a private game', async () => {
  const p = dex.page;
  await newGame(p, `E2E Private ${STAMP}`);
  const id = await save(p);
  made.push(id);
  await emily.page.goto('./index.php?Route=BattleGame/game/' + id);
  await expect(emily.page.locator('.bgl-error')).toHaveText('Battle game not found.');
  await emily.page.goto('./index.php?Route=BattleGame/game/999999999');
  await expect(emily.page.locator('.bgl-error')).toHaveText('Battle game not found.');
  await emily.page.goto('./index.php?Route=BattleGame/edit/' + id);
  await expect(emily.page.locator('.bgl-error')).toHaveText('Battle game not found.');
});

test('delete asks through the themed dialog and removes the game from Mine', async () => {
  const p = dex.page;
  const title = `E2E Delete ${STAMP}`;
  await newGame(p, title);
  const id = await save(p);
  made.push(id);
  await p.goto('./index.php?Route=BattleGame/game/' + id);
  await openMore(p);
  await p.click('#bgl-delete');
  await expect(p.locator('.ork-dialog')).toBeVisible();
  await p.click('.ork-dialog-ok');
  await expect(p).toHaveURL(/Route=BattleGame\/index/);
  await expect(p.locator('.bgl-card', { hasText: title })).toHaveCount(0);
});

test('a 390px viewport does not scroll sideways on the form or the game page', async () => {
  const { ctx, page } = await loginAs(browserRef, DEX, { width: 390, height: 844 });
  try {
    await newGame(page, `E2E Narrow ${STAMP}`);
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(390);
    const id = await save(page);
    made.push(id);
    await page.goto('./index.php?Route=BattleGame/game/' + id);
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(390);
    await page.screenshot({ path: path.join(SHOTS, 'battlegame-390.png') });
  } finally {
    await ctx.close();
  }
});

test('the dark theme renders the form', async () => {
  const p = dex.page;
  await p.goto('./index.php?Route=BattleGame/create/full');
  await p.evaluate(() => { document.documentElement.setAttribute('data-theme', 'dark'); });
  await expect(p.locator('#bgl-form')).toBeVisible();
  await p.screenshot({ path: path.join(SHOTS, 'battlegame-dark.png') });
  await p.evaluate(() => { document.documentElement.removeAttribute('data-theme'); });
});

// ------------------------------------------------------------------------------------------------
// Phase 2: sharing and browsing. Extra accounts: loulee (same park as Dex_FF, Felfrost), Carter_EtH
// (another park, other kingdom), and Emily_BH (Nine Blades, same kingdom as Dex_FF's park for the
// kingdom level). Games are made through the JSON endpoints with the page's own token.
// ------------------------------------------------------------------------------------------------

const LOULEE = { u: 'loulee' };
const CARTER = { u: 'Carter_EtH' };

test.describe('phase 2: sharing and browsing', () => {
  let loulee: { ctx: BrowserContext; page: Page };
  let carter: { ctx: BrowserContext; page: Page };

  test.beforeAll(async ({ browser }) => {
    loulee = await loginAs(browser, LOULEE);
    carter = await loginAs(browser, CARTER);
  });

  test.afterAll(async () => {
    await loulee?.ctx.close();
    await carter?.ctx.close();
  });

  test('sharing is refused until the game is complete, and the problems are listed as links', async () => {
    const p = dex.page;
    await newGame(p, `E2E Share ${STAMP}`);
    const id = await save(p);
    made.push(id);
    await p.goto('./index.php?Route=BattleGame/game/' + id);
    await p.check('input[name="bgl-visibility"][value="park"]');
    await p.click('#bgl-share-save');
    await expect(p.locator('#bgl-share-problems a').first()).toBeVisible();
    await expect(p.locator('#bgl-share-problems a[href*="BattleGame/edit/' + id + '"]').first()).toBeVisible();
    const hrefs = await p.locator('#bgl-share-problems a').evaluateAll((as) => as.map((a) => (a as HTMLAnchorElement).href));
    expect(hrefs.every((h) => h.includes('#bgl-sec-'))).toBe(true);
    // Following a problem link opens the section it names (the form's sections are collapsible) and shows its first field.
    const hash = new URL(hrefs[0]).hash;
    await p.locator('#bgl-share-problems a').first().click();
    await expect(p).toHaveURL(/BattleGame\/edit\/\d+#bgl-sec-/);
    await expect(p.locator(hash + ' input, ' + hash + ' select, ' + hash + ' textarea').first()).toBeVisible({ timeout: 10_000 });
  });

  test('visibility levels: signed out sees public only; park, kingdom and private reach the right people', async ({ browser }) => {
    const tag = `E2E Vis ${STAMP}`;
    const pub = await makeGame(dex.page, completeDoc(`${tag} public`), 'public');
    const park = await makeGame(dex.page, completeDoc(`${tag} park`), 'park');
    const kingdom = await makeGame(dex.page, completeDoc(`${tag} kingdom`), 'kingdom');
    const priv = await makeGame(dex.page, completeDoc(`${tag} private`));

    const list = (id: number) => `./index.php?Route=BattleGame/game/${id}`;

    // Signed out: only the public game opens, and it opens with the library's no-index rule for id pages off.
    const anon = await browser.newContext();
    const ap = await anon.newPage();
    await ap.goto('./index.php?Route=BattleGame/index&q=' + encodeURIComponent(tag));
    await expect(ap.locator('.bgl-card', { hasText: `${tag} public` })).toBeVisible();
    await expect(ap.locator('.bgl-card', { hasText: `${tag} park` })).toHaveCount(0);
    await expect(ap.locator('.bgl-card', { hasText: `${tag} kingdom` })).toHaveCount(0);
    await ap.goto(list(park.id));
    await expect(ap.locator('.bgl-error')).toHaveText('Battle game not found.');
    await anon.close();

    // loulee shares Dex_FF's park: sees park and kingdom, not private. Carter does not see the park game.
    await loulee.page.goto(list(park.id));
    await expect(loulee.page.locator('.bgl-title')).toContainText(`${tag} park`);
    await loulee.page.goto(list(priv.id));
    await expect(loulee.page.locator('.bgl-error')).toHaveText('Battle game not found.');
    await carter.page.goto(list(park.id));
    await expect(carter.page.locator('.bgl-error')).toHaveText('Battle game not found.');

    // Emily_BH is in the same kingdom (Nine Blades): sees the kingdom game, not the park one.
    await emily.page.goto(list(kingdom.id));
    await expect(emily.page.locator('.bgl-title')).toContainText(`${tag} kingdom`);
    await emily.page.goto(list(park.id));
    await expect(emily.page.locator('.bgl-error')).toHaveText('Battle game not found.');
  });

  test('a share link opens signed out with the shared-link note, and stops working when turned off', async ({ browser }) => {
    const g = await makeGame(dex.page, completeDoc(`E2E Link ${STAMP}`));
    const on = await api(dex.page, 'share_link', { id: String(g.id), mode: 'on' });
    expect(on.status).toBe(0);
    expect(on.share_url).toBeTruthy();

    const anon = await browser.newContext();
    const ap = await anon.newPage();
    await ap.goto(on.share_url);
    await expect(ap.locator('.bgl-title')).toContainText(`E2E Link ${STAMP}`);
    await expect(ap.locator('.bgl-linknote')).toContainText('shared link');

    const off = await api(dex.page, 'share_link', { id: String(g.id), mode: 'off' });
    expect(off.status).toBe(0);
    await ap.goto(on.share_url);
    await expect(ap.locator('.bgl-error')).toBeVisible();
    await anon.close();
  });

  test('"Include games that don\'t say" appears with a count when a constraint is on', async () => {
    const p = dex.page;
    await makeGame(p, completeDoc(`E2E Unset ${STAMP}`));
    await p.goto('./index.php?Route=BattleGame/index&scope=mine&no_archery=1');
    await expect(p.locator('.bgl-count a', { hasText: /Include games that don't say \(\d+\)/ })).toBeVisible();
  });

  test('a 390px viewport does not scroll sideways on the library page', async () => {
    const { ctx, page } = await loginAs(browserRef, DEX, { width: 390, height: 844 });
    try {
      await page.goto('./index.php?Route=BattleGame/index');
      await openFilters(page);
      expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(390);
      await page.screenshot({ path: path.join(SHOTS, 'battlegame-library-390.png') });
    } finally {
      await ctx.close();
    }
  });
});

// ------------------------------------------------------------------------------------------------
// Phase 3: copy, save, park and kingdom routes, print. Emily_BH (same kingdom as Dex_FF's park) copies and
// saves a kingdom-shared game of Dex_FF. Copies made by Emily_BH are deleted through the endpoint.
// ------------------------------------------------------------------------------------------------

test.describe('phase 3: copy and save', () => {
  const emilyMade: number[] = [];

  test.afterAll(async () => {
    // Emily_BH's copies are hers to delete; her page holds a token on any battle game page.
    if (emilyMade.length && emily) {
      await emily.page.goto('./index.php?Route=BattleGame/create');
      for (const id of emilyMade) {
        await api(emily.page, 'delete', { id: String(id) });
      }
    }
  });

  test('copy lands in the editor as a private game with a "Copied from" line', async () => {
    const title = `E2E Copy ${STAMP}`;
    const src = await makeGame(dex.page, completeDoc(title), 'kingdom');
    const p = emily.page;
    await p.goto(`./index.php?Route=BattleGame/game/${src.id}`);
    await p.click('#bgl-copy');
    await expect(p).toHaveURL(/BattleGame\/edit\/\d+/, { timeout: 20_000 });
    const id = parseInt(p.url().match(/BattleGame\/edit\/(\d+)/)![1], 10);
    emilyMade.push(id);
    await p.goto(`./index.php?Route=BattleGame/game/${id}`);
    await expect(p.locator('.bgl-lineage')).toContainText(`Copied from “${title}”`);
    await expect(p.locator('input[name="bgl-visibility"][value="private"]')).toBeChecked();
  });

  test('saving puts a game in the Saved tab, and it drops out when the owner makes it private', async () => {
    const title = `E2E Save ${STAMP}`;
    const src = await makeGame(dex.page, completeDoc(title), 'kingdom');
    const p = emily.page;
    await p.goto(`./index.php?Route=BattleGame/game/${src.id}`);
    await p.click('#bgl-save');
    await expect(p.locator('#bgl-save')).toHaveAttribute('aria-pressed', 'true');
    await p.goto('./index.php?Route=BattleGame/index&scope=saved&q=' + encodeURIComponent(title));
    await expect(p.locator('.bgl-card', { hasText: title })).toBeVisible();

    const v = await api(dex.page, 'set_visibility', { id: String(src.id), visibility: 'private' });
    expect(v.status).toBe(0);
    await p.reload();
    await expect(p.locator('.bgl-card', { hasText: title })).toHaveCount(0);
  });

  test('the park page Reports tab links to the park\'s battle games', async () => {
    const p = dex.page;
    await p.goto('./index.php?Route=BattleGame/index');
    const profile = await p.locator('.nav-dropdown-menu a', { hasText: 'View Profile' }).first().getAttribute('href');
    await p.goto(profile!);
    await p.locator('a[href*="Park/profile/"]').first().click();
    await p.locator('li[data-pktab="reports"]').click();
    const link = p.locator('#pk-tab-reports a', { hasText: 'Battle games of this park' });
    await expect(link).toBeVisible();
    await link.click();
    await expect(p).toHaveURL(/BattleGame\/index\/Park\/\d+/);
    await expect(p.locator('.bgl-title')).toContainText('Battle games of');
  });

  test('a scope route lists the park\'s games under its own heading', async () => {
    const title = `E2E Park Route ${STAMP}`;
    await makeGame(dex.page, completeDoc(title), 'park');
    const p = dex.page;
    await p.goto('./index.php?Route=BattleGame/index&q=' + encodeURIComponent(title));
    const href = await p.locator('.bgl-card', { hasText: title }).locator('a').first().getAttribute('href');
    expect(href).toContain('BattleGame/game/');
    await p.goto('./index.php?Route=BattleGame/index/Park/99999999');
    await expect(p.locator('.bgl-error')).toHaveText('Park not found.');
    await p.goto('./index.php?Route=BattleGame/index/Bogus/1');
    await expect(p.locator('.bgl-error')).toHaveText('Page not found.');
  });

  test('print emulation hides the action bar', async () => {
    const g = await makeGame(dex.page, completeDoc(`E2E Print ${STAMP}`), 'public');
    const p = dex.page;
    await p.goto(`./index.php?Route=BattleGame/game/${g.id}`);
    // The action row; More holds its own .bgl-actions, and Print sits there.
    const actions = p.locator('.bgl-toolcard > .bgl-actions');
    await expect(actions).toBeVisible();
    await p.emulateMedia({ media: 'print' });
    await expect(actions).toBeHidden();
    await expect(p.locator('#bgl-more-actions')).toBeHidden();
    await expect(p.locator('.bgl-title')).toBeVisible();
    await p.emulateMedia({ media: 'screen' });
  });
});

// ------------------------------------------------------------------------------------------------
// Phase 4: moderation. loulee is a park officer of Felfrost (Dex_FF's park). Never sign in as an
// admin in a browser; the admin paths are covered by the integration tests.
// ------------------------------------------------------------------------------------------------

test.describe('phase 4: moderation', () => {
  let loulee: { ctx: BrowserContext; page: Page };

  test.beforeAll(async ({ browser }) => {
    loulee = await loginAs(browser, LOULEE);
  });

  test.afterAll(async () => {
    await loulee?.ctx.close();
  });

  test('a park officer unshares with a reason, the owner sees the banner, the officer releases, the owner shares again', async () => {
    const title = `E2E Hold ${STAMP}`;
    const g = await makeGame(dex.page, completeDoc(title), 'park');
    const url = `./index.php?Route=BattleGame/game/${g.id}`;

    await loulee.page.goto(url);
    await openMore(loulee.page);
    await loulee.page.click('#bgl-unshare');
    // A reason is required.
    await loulee.page.click('.bgl-modal .bgl-btn-primary');
    await expect(loulee.page.locator('.bgl-modal [role="alert"]')).toHaveText('Please give a reason.');
    await loulee.page.fill('#bgl-modal-reason', 'Not suitable for a park day');
    await loulee.page.click('.bgl-modal .bgl-btn-primary');
    await expect(loulee.page.locator('.bgl-hold')).toContainText('unshared this game');
    await expect(loulee.page.locator('#bgl-release')).toBeVisible();

    await dex.page.goto(url);
    await expect(dex.page.locator('.bgl-hold')).toContainText('Not suitable for a park day');
    await expect(dex.page.locator('.bgl-hold')).toContainText('It stays private until they release it.');
    await expect(dex.page.locator('input[name="bgl-visibility"][value="park"]')).toBeDisabled();

    await loulee.page.click('#bgl-release');
    await loulee.page.getByRole('button', { name: 'Release' }).last().click();
    await expect(loulee.page.locator('.bgl-hold')).toHaveCount(0);

    await dex.page.reload();
    await expect(dex.page.locator('.bgl-hold')).toHaveCount(0);
    const v = await api(dex.page, 'set_visibility', { id: String(g.id), visibility: 'park' });
    expect(v.status).toBe(0);
  });
});

// Phase 6: maps on the game page, the form and the library. NOT RUN in the build container (needs the docker stack);
// the maps section, the form section and "Match my field" were driven in headless Chrome against stubbed endpoints.
test.describe('phase 6: maps in the library', () => {
  let emily: { ctx: BrowserContext; page: Page };
  let fieldId = 0, gameId = 0, slug = '';

  test.beforeAll(async ({ browser }) => {
    emily = await loginAs(browser, EMILY);
  });
  test.afterAll(async () => {
    await emily?.ctx.close();
  });

  test('set up: a game, one of Emily\'s fields with a no-projectiles rule, and a map on it', async () => {
    const page = emily.page;
    await page.goto('./index.php?Route=BattleGame/fields');
    const list = await api(page, 'field_list', { scope: 'mine' });
    test.skip(!list.rows.length, 'needs one field owned by Emily');
    fieldId = list.rows[0].id;
    expect((await api(page, 'field_rules', { id: String(fieldId), rules: JSON.stringify([{ rule: 'no_projectiles' }]) })).status).toBe(0);
    gameId = (await makeGame(page, completeDoc('E2E Layout ' + STAMP))).id;
    const l = await api(page, 'layout_create', { game_id: String(gameId), name: 'Main', kind: 'site', base_field_id: String(fieldId) });
    expect(l.status).toBe(0);
    const link = await api(page, 'share_link', { id: String(gameId), mode: 'on' });
    expect(link.status).toBe(0);
    slug = String(link.share_url).split('/').pop() as string;
  });

  test('a signed-out visitor opens the share link and sees the map and legend but not the private field\'s name', async ({ browser }) => {
    test.skip(!slug, 'needs the set-up test');
    const visitor = await browser.newPage();
    await visitor.goto('./index.php?Route=BattleGame/s/' + slug);
    await expect(visitor.locator('.bgl-layout-svg')).toBeVisible({ timeout: 15_000 });
    await expect(visitor.locator('.bgl-layout-legend')).toBeVisible();
    await expect(visitor.locator('.bgl-layout-head')).toContainText('Drawn for a no-archery site');
    await expect(visitor.locator('.bgl-layout-head')).not.toContainText(/on [A-Z]/);
    await visitor.close();
  });

  test('the form shows Maps and "Add a map" creates a map with no field', async () => {
    test.skip(!gameId, 'needs the set-up test');
    const page = emily.page;
    await page.goto('./index.php?Route=BattleGame/edit/' + gameId);
    await expect(page.locator('#bgl-sec-layouts')).toBeVisible();
    await page.locator('#bgl-sec-layouts').getByRole('button', { name: 'Add a map' }).click();
    await page.fill('.bgl-layout-add input[type="text"]', 'Free map');
    await page.click('.bgl-layout-add .bgl-btn-primary');
    await expect(page).toHaveURL(/BattleGame\/layout\/\d+/);
  });

  test('the library card shows the site badge and "Match my field" switches on "Works without archery"', async () => {
    test.skip(!gameId, 'needs the set-up test');
    const page = emily.page;
    await page.goto('./index.php?Route=BattleGame/index&scope=mine&site_rule=no_projectiles&q=E2E+Layout+' + STAMP);
    await expect(page.locator('.bgl-site-badges')).toContainText('Has a map for a no-archery site');
    await page.goto('./index.php?Route=BattleGame/index&scope=mine');
    await openFilters(page);
    await page.selectOption('#bgl-match-select', String(fieldId));
    await expect(page.locator('#bgl-match-note')).toContainText('No archery or thrown weapons');
  });
});

// Phase 11: games kept by a park or kingdom. Written against the local docker mirror but NOT run in the build session
// (no docker there); it needs an account that is an officer of at least one park. Every case skips itself when the
// signed-in account has no org to keep games for.
test.describe('phase 11: games kept by a park or kingdom', () => {
  let orgGame = 0;

  test.afterAll(async () => {
    if (orgGame && dex) {
      await dex.page.goto('./index.php?Route=BattleGame/create');
      await api(dex.page, 'delete', { id: String(orgGame) });
    }
  });

  test('the form offers the parks and kingdoms the account keeps games for, and the game shows its badge', async () => {
    const p = dex.page;
    await p.goto('./index.php?Route=BattleGame/create/full');
    const picker = p.locator('#bgl-owner-select');
    test.skip((await picker.count()) === 0, 'the account is no officer of a park or kingdom');
    const orgKey = await picker.locator('option:not([value="player:0"])').first().getAttribute('value');
    await picker.selectOption(orgKey!);
    await p.fill('#bgl-f-title', `E2E Org ${STAMP}`);
    orgGame = await save(p);
    await p.goto(`./index.php?Route=BattleGame/game/${orgGame}`);
    await expect(p.locator('.bgl-owner-badge').first()).toBeVisible();
    await expect(p.locator('#bgl-transfer')).toBeVisible();
  });

  test('Our games lists it, and a 390px viewport does not scroll sideways', async () => {
    test.skip(!orgGame, 'needs the case above');
    const p = dex.page;
    await p.setViewportSize({ width: 390, height: 800 });
    await p.goto('./index.php?Route=BattleGame/index&scope=ours');
    await expect(p.locator('.bgl-card-title')).toContainText(`E2E Org ${STAMP}`);
    const wide = await p.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1);
    expect(wide).toBe(false);
    await p.setViewportSize({ width: 1280, height: 900 });
  });

  // Review 11, I-1: "Me (a personal game)" posts owner_id 0; it must move the game to the officer, not fail.
  test('Move to "Me (a personal game)" takes the game over', async () => {
    test.skip(!orgGame, 'needs the case above');
    const p = dex.page;
    await p.goto(`./index.php?Route=BattleGame/game/${orgGame}`);
    await p.selectOption('#bgl-transfer-to', 'player:0');
    await p.click('#bgl-transfer-go');
    await p.click('.ork-dialog-ok');   // "Move it"
    await p.waitForURL(/BattleGame\/game\/\d+/);
    await p.waitForLoadState('load');
    await expect(p.locator('.bgl-owner-badge')).toHaveCount(0);
    await expect(p.locator('.bgl-error')).toHaveCount(0);
  });

  test('another player sees "Battle game not found." for it', async () => {
    test.skip(!orgGame, 'needs the case above');
    const p = emily.page;
    await p.goto(`./index.php?Route=BattleGame/game/${orgGame}`);
    await expect(p.locator('.bgl-error')).toContainText('Battle game not found.');
  });
});

}); // as local players
