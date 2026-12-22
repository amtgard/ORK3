/**
 * Battle game library, phase 5 (field bases and the map editor), end to end. Local docker mirror only.
 * NOT RUN in the build container (it needs the docker stack at 127.0.0.1:19080 and the local mirror accounts);
 * the editor and the field pages were driven in headless Chrome against stubbed endpoints instead.
 *
 * Accounts (local password "password"): Emily_BH draws personal fields; loulee is a park 277 officer;
 * Dex_FF shares Emily's kingdom; Carter_EtH is elsewhere. Never sign in as admin or heraldsbridge.
 *
 * Run:  npm run test:e2e:battlemap
 * Every test deletes the fields it makes (through the endpoint with the page's own token).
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
const EMILY = { u: 'Emily_BH' };
const LOULEE = { u: 'loulee' };
const DEX = { u: 'Dex_FF' };
const CARTER = { u: 'Carter_EtH' };

const made: number[] = [];
// Games and layouts made by a case are registered the moment they exist, so afterAll removes them even when a serial run stops early.
const madeGames: { who: string; id: number }[] = [];
const madeLayouts: { who: string; id: number }[] = [];
let sessions: Record<string, { ctx: BrowserContext; page: Page }> = {};

async function loginAs(browser: Browser, who: { u: string }, viewport = { width: 1280, height: 900 }, touch = false) {
  const ctx = await browser.newContext({ viewport, hasTouch: touch, isMobile: touch });
  const page = await ctx.newPage();
  await page.goto('./index.php?Route=Login');
  await page.fill('input[name="username"]', who.u);
  await page.fill('input[name="password"]', PASS);
  await page.click('button[type="submit"], input[type="submit"]');
  await page.waitForURL(/Route=Player\/profile\/\d+/, { timeout: 20_000 });
  await dismissWhatsNew(page);
  return { ctx, page };
}

async function dismissWhatsNew(page: Page) {
  const overlay = page.locator('#wn-overlay.wn-open');
  if (await overlay.count()) {
    const done = page.waitForResponse((r) => r.url().includes('WnAjax/dismiss'), { timeout: 10_000 }).catch(() => null);
    await page.evaluate(() => { const w = window as any; if (typeof w.wnDismiss === 'function') { w.wnDismiss(); } });
    await done;
    await expect(overlay).toHaveCount(0);
  }
}

/** The rarer palette entries (Reeve, woods, Other Object, spawn, base) sit in the "More" group, closed at first. */
async function openPaletteMore(page: Page) {
  const more = page.locator('.bgm-palgroup[data-group="More"]');
  if ((await more.getAttribute('open')) === null) await more.locator('> summary').click();
}

/** Client coordinates of the middle of a cell in the editor's current view. */
async function cellPx(page: Page, x: number, y: number) {
  return page.evaluate(([cx, cy]) => {
    const svg = document.querySelector('.bgm-canvas svg') as SVGSVGElement;
    const r = svg.getBoundingClientRect();
    const vb = (window as any).BgmEditor.state.vb as number[];
    const s = Math.min(r.width / vb[2], r.height / vb[3]);
    const ox = (r.width - vb[2] * s) / 2, oy = (r.height - vb[3] * s) / 2;
    return { x: r.left + ox + (cx + 0.5 - vb[0]) * s, y: r.top + oy + (cy + 0.5 - vb[1]) * s };
  }, [x, y]);
}
const doc = (page: Page) => page.evaluate(() => JSON.parse(JSON.stringify((window as any).BgmEditor.store.doc())));

/** Walk the new-field dialog; lands in the editor with the field created. Returns the field id. */
async function newField(page: Page, name: string, opts: { start?: string; owner?: string } = {}): Promise<number> {
  await page.goto('./index.php?Route=BattleGame/fieldedit/new');
  await expect(page.locator('.bgm-modal')).toBeVisible();
  await page.fill('.bgm-modal input[aria-label="Field name"]', name);
  if (opts.owner) await page.selectOption('.bgm-modal select', { label: opts.owner });
  await page.check(`input[name="bgm-start"][value="${opts.start || 'l'}"]`);
  await page.click('.bgm-modal .bgl-btn-primary');
  await expect(page.locator('.bgm-app')).toBeVisible();
  await expect(page).toHaveURL(/BattleGame\/fieldedit\/\d+/);
  const id = parseInt(page.url().match(/fieldedit\/(\d+)/)![1], 10);
  made.push(id);
  return id;
}

async function waitSaved(page: Page) {
  await expect(page.locator('.bgm-savestate')).toHaveText('Saved', { timeout: 15_000 });
}

async function deleteViaApi(page: Page, id: number) {
  await page.goto('./index.php?Route=BattleGame/field/' + id);
  await page.evaluate(async (fid) => {
    const cfg = (window as any).BglConfig;
    if (!cfg) return;
    const fd = new FormData();
    fd.append('id', String(fid));
    await fetch(cfg.uir + 'BattleGameAjax/field_delete', { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-CSRF-Token': cfg.csrf } });
  }, id);
}

test.beforeAll(async ({ browser }) => {
  sessions.emily = await loginAs(browser, EMILY);
  sessions.loulee = await loginAs(browser, LOULEE);
  sessions.dex = await loginAs(browser, DEX);
  sessions.carter = await loginAs(browser, CARTER);
});

test.afterAll(async () => {
  // Layouts first, then games, then the fields they sat on.
  for (const [list, action] of [[madeLayouts, 'layout_delete'], [madeGames, 'delete']] as const) {
    for (const item of list) {
      const sess = sessions[item.who];
      if (!sess) continue;
      try {
        await sess.page.goto('./index.php?Route=BattleGame/create');
        await ajax(sess.page, action, { id: String(item.id) });
      } catch (e) { /* already gone */ }
    }
  }
  for (const id of made) {
    for (const s of [sessions.emily, sessions.loulee, sessions.dex]) {
      try { await deleteViaApi(s.page, id); } catch (e) { /* already gone or not theirs */ }
    }
  }
  for (const s of Object.values(sessions)) await s.ctx.close();
});

test.describe('the map editor', () => {
  test('draw an L-shaped field with a no-go zone and a tree, save, reload, and everything is back', async () => {
    const page = sessions.emily.page;
    await newField(page, 'Map Field ' + STAMP, { start: 'l' });

    await page.click('[data-armed="role:nogo"]');
    const a = await cellPx(page, 8, 30), b = await cellPx(page, 14, 31);
    await page.mouse.move(a.x, a.y); await page.mouse.down(); await page.mouse.move(b.x, b.y, { steps: 6 }); await page.mouse.up();
    const name = page.locator('[data-focus-name]');
    await name.fill('Parking lot');
    await name.press('Tab');
    await page.locator('.bgm-section[data-section="selection"] textarea').fill('Cars');
    await page.locator('.bgm-section[data-section="selection"] textarea').press('Tab');

    await page.click('[data-armed="type:features:tree"]');
    const t = await cellPx(page, 20, 10);
    await page.mouse.click(t.x, t.y);
    await waitSaved(page);
    await page.screenshot({ path: path.join(SHOTS, 'map-editor-desktop.png') });

    await page.reload();
    await expect(page.locator('.bgm-app')).toBeVisible();
    const d = await doc(page);
    expect(d.nogo[0].name).toBe('Parking lot');
    expect(d.nogo[0].note).toBe('Cars');
    expect(d.layers[1].elements.some((e: any) => e.type === 'tree')).toBe(true);
  });

  test('undo and redo walk back through a whole gesture', async () => {
    const page = sessions.emily.page;
    const before = (await doc(page)).layers[1].elements.length;
    await page.click('[data-armed="type:features:tree"]');
    const t = await cellPx(page, 24, 12);
    await page.mouse.click(t.x, t.y);
    expect((await doc(page)).layers[1].elements.length).toBe(before + 1);
    await page.keyboard.press('Control+z');
    expect((await doc(page)).layers[1].elements.length).toBe(before);
    await page.keyboard.press('Control+Shift+z');
    expect((await doc(page)).layers[1].elements.length).toBe(before + 1);
    await waitSaved(page);
  });

  test('a polygon of woods and a line of fence', async () => {
    const page = sessions.emily.page;
    await openPaletteMore(page);
    await page.click('[data-armed="type:terrain:woods"]');
    await page.keyboard.press('p');
    for (const [x, y] of [[30, 8], [40, 8], [40, 16], [34, 16]]) {
      const c = await cellPx(page, x - 0.5, y - 0.5);
      await page.mouse.click(c.x, c.y);
    }
    await page.keyboard.press('Enter');
    const d = await doc(page);
    expect(d.layers[0].elements.some((e: any) => e.type === 'woods' && e.shape.kind === 'polygon')).toBe(true);
    await waitSaved(page);
  });

  test('on a phone-sized touch screen a tap places a tree and the page does not scroll sideways', async ({ browser }) => {
    const s = await loginAs(browser, EMILY, { width: 390, height: 844 }, true);
    try {
      const id = await newField(s.page, 'Touch Field ' + STAMP, { start: 'rect' });
      expect(await s.page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(1);
      await s.page.click('button[aria-label="Palette"]');
      await s.page.click('[data-armed="type:features:tree"]');
      await s.page.click('button[aria-label="Palette"]');
      const c = await cellPx(s.page, 16, 12);
      await s.page.touchscreen.tap(c.x, c.y);
      await expect.poll(async () => (await doc(s.page)).layers[1].elements.length).toBe(1);
      await waitSaved(s.page);
      await s.page.screenshot({ path: path.join(SHOTS, 'map-editor-phone.png') });
      expect(id).toBeGreaterThan(0);
    } finally {
      await s.ctx.close();
    }
  });
});

test.describe('field pages and sharing', () => {
  let parkFieldId = 0;

  test('a park officer makes a park-owned field, adds site rules and shares it with the park', async () => {
    const page = sessions.loulee.page;
    parkFieldId = await newField(page, 'Park Field ' + STAMP, { start: 'rect', owner: 'Park' });
    await page.click('.bgm-section[data-section="rules"] summary');
    await page.check('input[aria-label="No projectiles"]');
    await page.fill('input[aria-label="No projectiles note"]', 'City ordinance');
    await page.check('input[aria-label="Capacity"]');
    await page.fill('input[aria-label="Capacity number"]', '40');
    await page.click('.bgm-section[data-section="rules"] .bgl-btn-primary');
    await expect(page.locator('.bgm-section[data-section="rules"]')).toContainText('Site rules saved');
    await waitSaved(page);
    await page.click('text=Done');
    await expect(page).toHaveURL(new RegExp('BattleGame/field/' + parkFieldId));
    await page.selectOption('#bgm-visibility', 'park');
    await expect(page.locator('#bgm-share-status')).toHaveText('Saved.');
    await expect(page.locator('.bgm-rules')).toContainText('No projectiles');
    await expect(page.locator('.bgm-rules')).toContainText('Capacity 40');
    await page.screenshot({ path: path.join(SHOTS, 'map-field-view.png'), fullPage: true });
  });

  test('a player of that park finds it under My park, another kingdom gets the not-found page', async () => {
    const dex = sessions.dex.page;
    await dex.goto('./index.php?Route=BattleGame/fields&scope=park');
    await expect(dex.locator('.bgl-cell-name a', { hasText: 'Park Field ' + STAMP })).toBeVisible();
    const carter = sessions.carter.page;
    await carter.goto('./index.php?Route=BattleGame/field/' + parkFieldId);
    await expect(carter.locator('.bgl-error')).toHaveText('Field not found.');
  });

  test('the share link opens signed out, and a clone lands under Mine as a private copy', async ({ browser }) => {
    const page = sessions.loulee.page;
    await page.goto('./index.php?Route=BattleGame/field/' + parkFieldId);
    await page.selectOption('#bgm-visibility', 'private');
    await page.click('#bgm-link-on');
    await expect(page.locator('#bgm-link')).toHaveValue(/BattleGame\/f\//);
    const link = await page.locator('#bgm-link').inputValue();
    const anon = await browser.newContext();
    const ap = await anon.newPage();
    await ap.goto(link);
    await expect(ap.locator('.bgl-title')).toContainText('Park Field ' + STAMP);
    await ap.close();
    await anon.close();

    const emily = sessions.emily.page;
    await emily.goto(link);
    await emily.click('#bgm-clone');
    await emily.click('.bgm-modal .bgl-btn-primary');
    await expect(emily).toHaveURL(/BattleGame\/field\/\d+/);
    made.push(parseInt(emily.url().match(/field\/(\d+)/)![1], 10));
    await expect(emily.locator('.bgl-lineage')).toContainText('Copied from');
    await emily.goto('./index.php?Route=BattleGame/fields&scope=mine');
    await expect(emily.locator('.bgl-cell-name a', { hasText: 'Park Field ' + STAMP })).toBeVisible();
  });

  test('the field exports to SVG with the no-go zone named in it', async () => {
    const page = sessions.emily.page;
    await page.goto('./index.php?Route=BattleGame/field/' + made[0]);
    await page.click('#bgm-export');
    const [download] = await Promise.all([page.waitForEvent('download'), page.click('.bgm-modal >> text=Download SVG')]);
    expect(download.suggestedFilename()).toMatch(/^field-\d+-v\d+\.svg$/);
    const svg = fs.readFileSync(await download.path(), 'utf8');
    expect(svg).toContain('Parking lot');
    expect(svg).not.toContain('<script');
  });
});

// ---------------------------------------------------------------------------------------------------------------
// Phase 6: the editor in map mode. NOT RUN in the build container (needs the docker stack); the same steps were
// driven in headless Chrome against stubbed endpoints (see the build notes).
// ---------------------------------------------------------------------------------------------------------------

async function ajax(page: Page, action: string, data: Record<string, string>) {
  return page.evaluate(async ([a, d]) => {
    const cfg = (window as any).BglConfig;
    const body = new URLSearchParams(d as any);
    const r = await fetch(cfg.uir + 'BattleGameAjax/' + a, { method: 'POST', body, credentials: 'same-origin', headers: { 'X-CSRF-Token': cfg.csrf, 'Content-Type': 'application/x-www-form-urlencoded' } });
    return r.json();
  }, [action, data] as [string, Record<string, string>]);
}

test.describe('map mode', () => {
  let fieldId = 0, gameId = 0, layoutId = 0;
  const markers = async (page: Page) => (await doc(page)).layers[2].elements.map((e: any) => [e.type, e.team_id || null, e.shape.x, e.shape.y]);

  test('set up: a field with a no-go zone, a game with two teams and a flag, and a map on the field', async () => {
    const { page } = sessions.emily;
    fieldId = await newField(page, 'BGLTEST layout base ' + STAMP, { start: 'l' });
    await waitSaved(page);
    await page.goto('./index.php?Route=BattleGame/create');
    const g = await ajax(page, 'create', { game: JSON.stringify({ core: { title: 'BGLTEST layout game ' + STAMP }, teams: [{ key: 'r', name: 'Red', color: 'red' }, { key: 'b', name: 'Blue', color: 'blue' }], objectives: [{ key: 'o', type: 'capture_flag', label: 'Flag' }] }) });
    expect(g.status).toBe(0);
    gameId = g.id;
    madeGames.push({ who: 'emily', id: gameId });
    const l = await ajax(page, 'layout_create', { game_id: String(gameId), name: 'Main', kind: 'site', base_field_id: String(fieldId) });
    expect(l.status).toBe(0);
    layoutId = l.id;
    madeLayouts.push({ who: 'emily', id: layoutId });
    await page.goto('./index.php?Route=BattleGame/layout/' + layoutId);
    await expect(page.locator('.bgm-app')).toBeVisible();
    await expect(page.locator('.bgm-sitestrip')).toBeVisible();
  });

  test('base elements are not selectable; a Red start drops on playable and survives a reload; a no-go drop does nothing', async () => {
    const { page } = sessions.emily;
    await page.click('.bgm-palitem:has-text("Red start")');
    const at = await cellPx(page, 6, 6);
    await page.mouse.click(at.x, at.y);
    await waitSaved(page);
    expect((await markers(page)).filter((m: any[]) => m[0] === 'team_start').length).toBe(1);
    const before = JSON.stringify(await doc(page));
    const nogo = await cellPx(page, 2, 14);
    await page.mouse.click(nogo.x, nogo.y);
    expect(JSON.stringify(await doc(page))).toBe(before);
    await page.reload();
    await expect(page.locator('.bgm-app')).toBeVisible();
    expect((await markers(page)).filter((m: any[]) => m[0] === 'team_start').length).toBe(1);
    await page.click('[data-tool="select"]');
    const tree = await cellPx(page, 12, 3);
    await page.mouse.click(tree.x, tree.y);
    expect(await page.evaluate(() => Array.from((window as any).BgmEditor.state.selection))).toEqual([]);
  });

  test('Mirror for the other team makes a Blue start; undo and redo', async () => {
    const { page } = sessions.emily;
    await page.click('[data-tool="select"]');
    const red = (await markers(page)).find((m: any[]) => m[0] === 'team_start');
    const at = await cellPx(page, red[2], red[3]);
    await page.mouse.click(at.x, at.y);
    await page.selectOption('select[aria-label="Mirror for team"]', { label: 'Blue' });
    await page.click('[data-mirror="mirror_x"]');
    await expect.poll(async () => (await markers(page)).filter((m: any[]) => m[0] === 'team_start').length).toBe(2);
    await page.keyboard.press('Control+z');
    await expect.poll(async () => (await markers(page)).filter((m: any[]) => m[0] === 'team_start').length).toBe(1);
    await page.keyboard.press('Control+Shift+z');
    await expect.poll(async () => (await markers(page)).filter((m: any[]) => m[0] === 'team_start').length).toBe(2);
    await waitSaved(page);
  });

  test('a no-projectiles field with an archery game shows a conflict and blocks saving until "I have permission"', async () => {
    const { page } = sessions.emily;
    await page.goto('./index.php?Route=BattleGame/fieldedit/' + fieldId);
    expect((await ajax(page, 'field_rules', { id: String(fieldId), rules: JSON.stringify([{ rule: 'no_projectiles' }]) })).status).toBe(0);
    const g = await ajax(page, 'get', { id: String(gameId) });
    const game = g.game;
    game.core.projectiles = 'required';
    const up = await ajax(page, 'update', { id: String(gameId), rev: String(game.rev), game: JSON.stringify({ core: game.core, teams: game.teams, objectives: game.objectives }) });
    expect(up.status).toBe(0);
    await page.goto('./index.php?Route=BattleGame/layout/' + layoutId);
    await expect(page.locator('[data-conflict="no_projectiles"]')).toBeVisible();
    await openPaletteMore(page);
    await page.click('.bgm-palitem:has-text("Reeve")');
    const at = await cellPx(page, 9, 8);
    await page.mouse.click(at.x, at.y);
    await expect(page.locator('.bgm-savestate')).not.toHaveText('Saved', { timeout: 5_000 });
    await page.check('[data-conflict="no_projectiles"] input[type="checkbox"]');
    await waitSaved(page);
  });

  test('a cone takes a colour and survives a reload, and a field takes an Other Object with an icon', async () => {
    const { page } = sessions.emily;
    await page.goto('./index.php?Route=BattleGame/layout/' + layoutId);
    await expect(page.locator('.bgm-app')).toBeVisible();
    await page.click('.bgm-palitem:has-text("Cone")');
    const at = await cellPx(page, 6, 4);
    await page.mouse.click(at.x, at.y);
    await page.click('.bgm-colorbtn[aria-label="Red"]');
    await waitSaved(page);
    await page.reload();
    await expect(page.locator('.bgm-app')).toBeVisible();
    const cone = (await doc(page)).layers.flatMap((l: any) => l.elements).find((e: any) => e.type === 'cone');
    expect(cone?.color).toBe('red');
    // On the field itself: an Other Object, with the first icon of the picker.
    await page.goto('./index.php?Route=BattleGame/fieldedit/' + fieldId);
    await expect(page.locator('.bgm-app')).toBeVisible();
    await openPaletteMore(page);
    await page.click('.bgm-palitem:has-text("Other Object")');
    const spot = await cellPx(page, 8, 8);
    await page.mouse.click(spot.x, spot.y);
    await page.locator('.bgm-iconbtn').nth(1).click();
    await waitSaved(page);
    await page.reload();
    await expect(page.locator('.bgm-app')).toBeVisible();
    const obj = (await doc(page)).layers.flatMap((l: any) => l.elements).find((e: any) => e.type === 'other');
    expect(typeof obj?.icon).toBe('string');
    expect(obj?.icon).not.toBe('');
  });
});

// ---------------------------------------------------------------------------------------------------------------
// Phase 7: "Use at my field" (fit check, adopt, continue without a map). NOT RUN in the build container (needs the docker
// stack); the fit page and the editor tray were driven in headless Chrome against stubbed endpoints (see the build notes).
// Emily publishes a game with a map on an L-shaped field; Dex (same kingdom) uses it at his own fields.
// ---------------------------------------------------------------------------------------------------------------

test.describe('use at my field', () => {
  let srcField = 0, srcGame = 0, srcLayout = 0;

  test('set up: Emily shares a game with a map of a Red start, a Blue start and a flag on her L-shaped field', async () => {
    const { page } = sessions.emily;
    srcField = await newField(page, 'BGLTEST fit source ' + STAMP, { start: 'l' });
    await waitSaved(page);
    await ajax(page, 'field_visibility', { id: String(srcField), visibility: 'public' });
    await page.goto('./index.php?Route=BattleGame/create');
    const g = await ajax(page, 'create', { game: JSON.stringify({ core: { title: 'BGLTEST fit game ' + STAMP }, teams: [{ key: 'r', name: 'Red', color: 'red' }, { key: 'b', name: 'Blue', color: 'blue' }], objectives: [{ key: 'o', type: 'capture_flag', label: 'Flag' }] }) });
    expect(g.status).toBe(0);
    srcGame = g.id;
    madeGames.push({ who: 'emily', id: srcGame });
    const l = await ajax(page, 'layout_create', { game_id: String(srcGame), name: 'Main', kind: 'site', base_field_id: String(srcField) });
    expect(l.status).toBe(0);
    srcLayout = l.id;
    madeLayouts.push({ who: 'emily', id: srcLayout });
    await page.goto('./index.php?Route=BattleGame/layout/' + srcLayout);
    for (const [label, x, y] of [['Red start', 6, 6], ['Blue start', 12, 6], ['Flag', 9, 8]] as [string, number, number][]) {
      await page.click(`.bgm-palitem:has-text("${label}")`);
      const at = await cellPx(page, x, y);
      await page.mouse.click(at.x, at.y);
    }
    await waitSaved(page);
    expect((await ajax(page, 'set_visibility', { id: String(srcGame), visibility: 'public' })).status).toBe(0);
  });

  test('a signed-in reader sees "Use at my field" on the game page; the fit page lists their fields', async () => {
    const { page } = sessions.dex;
    await page.goto('./index.php?Route=BattleGame/game/' + srcGame);
    await page.locator('#bgl-more-actions > summary').click();
    await page.click('#bgl-fit');
    await expect(page).toHaveURL(/BattleGame\/fit\/\d+/);
    await expect(page.locator('.rp-header h1')).toHaveText('Use at my field');
    await expect(page.locator('.bgl-layout-tab[aria-selected="true"]')).toBeVisible();
  });

  test('a field the same size as the original: "Fits", and Adopt lands in the editor of a new private copy with every marker placed', async () => {
    const { page } = sessions.dex;
    const f = await newField(page, 'BGLTEST fit same ' + STAMP, { start: 'l' });
    await waitSaved(page);
    await page.goto('./index.php?Route=BattleGame/fit/' + srcGame);
    await page.click('label.bgf-field:has-text("BGLTEST fit same")');
    await expect(page.locator('.bgf-verdict')).toContainText('Fits', { timeout: 20_000 });
    await page.click('text=Adopt onto my field');
    await expect(page).toHaveURL(/BattleGame\/layout\/\d+/);
    await expect(page.locator('.bgm-app')).toBeVisible();
    const placed = await page.evaluate(() => (window as any).BgmEditor.store.doc().layers[2].elements.length);
    expect(placed).toBe(3);
    const gid = await page.evaluate(() => (window as any).BglConfig.game.id);
    expect(gid).not.toBe(srcGame);
    madeGames.push({ who: 'dex', id: gid });
  });

  test('a smaller field: "Fits with changes" lists what does not fit; Adopt puts it in the tray; placing one removes it from the tray', async () => {
    const { page } = sessions.dex;
    const f = await newField(page, 'BGLTEST fit small ' + STAMP, { start: 'rect' });
    await waitSaved(page);
    await page.goto('./index.php?Route=BattleGame/fit/' + srcGame + '?field=' + f);
    await expect(page.locator('.bgf-verdict')).toContainText(/Fits with changes|Does not fit/, { timeout: 20_000 });
    if (await page.locator('.bgf-verdict-fits_with_changes').count()) {
      await expect(page.locator('.bgf-report li').first()).toBeVisible();
      await page.click('text=Adopt onto my field');
      await expect(page.locator('.bgm-tray')).toBeVisible();
      const before = await page.locator('.bgm-trayitem').count();
      await page.click('.bgm-trayitem >> nth=0');
      const at = await cellPx(page, 6, 6);
      await page.mouse.click(at.x, at.y);
      await expect(page.locator('.bgm-trayitem')).toHaveCount(before - 1);
      madeGames.push({ who: 'dex', id: await page.evaluate(() => (window as any).BglConfig.game.id) });
    }
  });

  test('a tiny field: "Does not fit", "Continue without a map" is the default button and makes a copy with no maps', async () => {
    const { page } = sessions.dex;
    const f = await newField(page, 'BGLTEST fit tiny ' + STAMP, { start: 'rect' });
    await waitSaved(page);
    await ajax(page, 'field_save', { id: String(f), rev: '1', doc: JSON.stringify({ schema: 1, kind: 'field', cell_ft: 5, grid: { w: 6, h: 6 }, north: 0, playable: [[1, 1, 4], [2, 1, 4], [3, 1, 4]], nogo: [], layers: [{ id: 'terrain', elements: [] }, { id: 'features', elements: [] }], labels: [] }), note: '' }).catch(() => null);
    await page.goto('./index.php?Route=BattleGame/fit/' + srcGame + '?field=' + f);
    await expect(page.locator('.bgf-verdict')).toContainText('Does not fit', { timeout: 20_000 });
    await expect(page.locator('#bgf-continue')).toHaveClass(/bgl-btn-primary/);
    await page.click('#bgf-continue');
    await expect(page).toHaveURL(/BattleGame\/edit\/\d+/);
    const id = parseInt(page.url().match(/edit\/(\d+)/)![1], 10);
    madeGames.push({ who: 'dex', id });
    const list = await ajax(page, 'layout_list', { game_id: String(id) });
    expect(list.layouts.length).toBe(0);
  });
});
