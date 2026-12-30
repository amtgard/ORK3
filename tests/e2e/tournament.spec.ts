/**
 * Tournament module, end to end (local docker only: http://127.0.0.1:19080).
 *
 *  1. Single elimination through the UI: create a tournament from the park page, add a
 *     bracket, paste in four fighters, generate the draw, record every result from the Run
 *     tab, then read the champion and the Standings table.
 *  2. Ironman keypad: tap tiles and type fighter numbers as fast as a scorer would, with
 *     saves still in flight; every fight lands once and in order; Undo last fight; the
 *     Standings key and order (wins, then best streak).
 *  3. Phone (375px): the Standings table scrolls sideways and its last column can be reached.
 *  4. Phone (375px): the Points grid shows every score button of a round without hunting.
 *  5. Dialogs and keyboard: Enter does not confirm a destructive dialog, two dialogs queue,
 *     a player is picked with the arrow keys, a cancelled Track Fights result is not saved.
 *  6. Phone (375px): the Add Bracket steps set a Points bracket's rounds and scale.
 *  7. Phone (320px): only the Undo button undoes a result, a best of 5 fits the Record Result
 *     dialog, and a lost session says so and offers to sign in.
 *  8. After a reply is lost the page catches up by itself; a fighter just added can be
 *     dragged; removing one updates the card; the Register checklist lists today's brackets.
 *  9. A forfeited Grand Final asks about the rematch; Escape in a question asked over a
 *     phone sheet closes only the question.
 *
 * Set ORK3_E2E_TN_USERNAME / ORK3_E2E_TN_PASSWORD to a dedicated test account that can run
 * tournaments in park ORK3_E2E_TN_PARK (e.g. trassess_td, park 917 on the local mirror).
 * The tests skip without them; ORK3_E2E_REQUIRE=1 turns that skip into a failure. They
 * refuse the admin / heraldsbridge accounts and any base URL other than 127.0.0.1:19080.
 *
 * Clean-up by identity: every tournament is named "TRA-T7 E2E <run stamp> ..." and is
 * deleted through the app's own delete (the Edit dialog's "Delete tournament…" panel in
 * test 1, the same deletetournament endpoint for the others and in afterAll).
 */
import { test, expect, type Browser, type BrowserContext, type Page, type TestInfo } from '@playwright/test';

const USER = process.env.ORK3_E2E_TN_USERNAME ?? '';
const PASS = process.env.ORK3_E2E_TN_PASSWORD ?? '';
const PARK = parseInt(process.env.ORK3_E2E_TN_PARK ?? '0', 10);
const REQUIRE = process.env.ORK3_E2E_REQUIRE === '1';
const STAMP = new Date().toISOString().slice(5, 19).replace(/[-T:]/g, '');
const PREFIX = `TRA-T7 E2E ${STAMP}`;
const created = new Set<number>();

test.describe.configure({ mode: 'serial' });
test.setTimeout(120_000);

function needSetup(testInfo: TestInfo) {
  const base = String(testInfo.project.use.baseURL ?? '');
  if (!/^http:\/\/127\.0\.0\.1:19080\//.test(base)) {
    throw new Error(`tournament e2e runs only against http://127.0.0.1:19080 (got ${base})`);
  }
  if (['admin', 'heraldsbridge'].includes(USER.toLowerCase())) {
    throw new Error('tournament e2e must not sign in as the admin or heraldsbridge account');
  }
  const ok = !!(USER && PASS && PARK > 0);
  if (ok) return;
  if (REQUIRE) throw new Error('ORK3_E2E_TN_USERNAME, ORK3_E2E_TN_PASSWORD and ORK3_E2E_TN_PARK are not all set, and ORK3_E2E_REQUIRE=1 is set');
  testInfo.skip(true, 'ORK3_E2E_TN_USERNAME, ORK3_E2E_TN_PASSWORD and ORK3_E2E_TN_PARK are not all set');
}

// ---- Session ----

async function signIn(browser: Browser, opts: { width: number; height: number; touch?: boolean }): Promise<{ ctx: BrowserContext; page: Page }> {
  const ctx = await browser.newContext({ viewport: { width: opts.width, height: opts.height }, hasTouch: !!opts.touch });
  // The recovery-email prompt has its own "Skip for now" (sessionStorage); take it up front.
  await ctx.addInitScript(() => { try { sessionStorage.setItem('emp_skipped', '1'); } catch (e) { /* ignore */ } });
  const page = await ctx.newPage();
  await page.goto('index.php?Route=Login');
  await page.fill('input[name="username"]', USER);
  await page.fill('input[name="password"]', PASS);
  await Promise.all([page.waitForURL(/Player\/profile\/\d+/, { timeout: 20_000 }), page.click('#lg-submit-btn')]);
  await dismissWhatsNew(page);
  return { ctx, page };
}

/** "What's New" sits over every page until the account dismisses the current release. */
async function dismissWhatsNew(page: Page) {
  const overlay = page.locator('#wn-overlay.wn-open');
  if (await overlay.count()) {
    await page.evaluate(() => { const w = window as any; if (typeof w.wnDismiss === 'function') w.wnDismiss(); });
    await expect(overlay).toHaveCount(0);
  }
}

// ---- The app's own endpoints (set-up and clean-up for tests 2-4) ----

async function post(page: Page, route: string, form: Record<string, string | number>): Promise<any> {
  return page.evaluate(async ({ route, form }) => {
    const fd = new FormData();
    Object.entries(form).forEach(([k, v]) => fd.append(k, String(v)));
    const r = await fetch('./index.php?Route=' + route, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } });
    return r.json();
  }, { route, form });
}

async function get(page: Page, route: string): Promise<any> {
  return page.evaluate(async (route) => {
    const r = await fetch('./index.php?Route=' + route, { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } });
    return r.json();
  }, route);
}

function ok(r: any, what: string) {
  if (!r || r.status !== 0) throw new Error(`${what}: ${JSON.stringify(r)}`);
  return r;
}

async function apiTournament(page: Page, name: string): Promise<number> {
  await page.goto(`index.php?Route=Park/profile/${PARK}`);
  const kingdom = await page.evaluate(() => (window as any).PkConfig?.kingdomId ?? 0);
  const r = ok(await post(page, `ParkAjax/park/${PARK}/createtournament`, { Name: name, When: '2026-12-20', KingdomId: kingdom }), 'createtournament');
  const tid = parseInt(r.tournamentId, 10);
  created.add(tid);
  return tid;
}

async function apiBracket(page: Page, tid: number, settings: Record<string, string | number>, fighters: string[], draw = true): Promise<number> {
  const b = ok(await post(page, `TournamentAjax/tournament/${tid}/addbracket`, { Style: 'Single Sword', Seeding: 'manual', Participants: 'individual', ...settings }), 'addbracket');
  const bid = parseInt(b.bracketId, 10);
  for (const alias of fighters) {
    ok(await post(page, `TournamentAjax/bracket/${bid}/addparticipant`, { Alias: alias, TournamentId: tid }), 'addparticipant');
  }
  if (draw) ok(await post(page, `TournamentAjax/tournament/${tid}/generate`, { BracketId: bid }), 'generate');
  return bid;
}

async function deleteTournament(page: Page, tid: number) {
  const r = await post(page, `TournamentAjax/tournament/${tid}/deletetournament`, { Confirm: tid });
  if (r && r.status === 0) created.delete(tid);
  return r;
}

async function openTournament(page: Page, tid: number, tab: 'brackets' | 'bracketviz' | 'standings') {
  await page.goto(`index.php?Route=Tournament/profile/${tid}`);
  await dismissWhatsNew(page);
  await page.click(`#tn-tabhdr-${tab}`);
}

/** The Standings tab's table for one bracket (its pill selected); the first bracket when no id is given. */
async function standingsTable(page: Page, bid?: number) {
  const pill = bid
    ? page.locator(`#tn-standings-pills .tn-bk-pill[data-bid="${bid}"]`)
    : page.locator('#tn-standings-pills .tn-bk-pill:not([data-bid="leaderboard"])').first();
  await pill.click();
  const id = bid ?? parseInt((await pill.getAttribute('data-bid')) ?? '0', 10);
  const table = page.locator(`#tn-standings-table-${id}`);
  await expect(table).toBeVisible();
  return table;
}

/** Place shown in each row ("1", "T-3rd" style cells read as numbers), by fighter name. */
async function placesIn(table: ReturnType<Page['locator']>, names: string[]): Promise<number[]> {
  const rows = await table.locator('tbody tr').evaluateAll((trs) => trs.map((tr) => (tr as HTMLElement).innerText.replace(/\s+/g, ' ').trim()));
  return names.map((who) => {
    const row = rows.find((r) => r.includes(who));
    const m = row ? row.match(/^\D*(\d+)/) : null;
    return m ? parseInt(m[1], 10) : NaN;
  });
}

test.afterAll(async ({ browser }) => {
  if (!created.size || !USER) return;
  const { ctx, page } = await signIn(browser, { width: 1280, height: 900 });
  await page.goto(`index.php?Route=Park/profile/${PARK}`);
  for (const tid of [...created]) await deleteTournament(page, tid);
  await ctx.close();
});

// ---- 1. Single elimination through the UI ----

test('single elimination: create, register, start, record results, champion and standings', async ({ browser }, testInfo) => {
  needSetup(testInfo);
  const { ctx, page } = await signIn(browser, { width: 1280, height: 900 });
  const name = `${PREFIX} single`;

  // Create the tournament from the park page.
  await page.goto(`index.php?Route=Park/profile/${PARK}`);
  await dismissWhatsNew(page);
  await page.click('li[data-pktab="events"]');
  await page.click('button[onclick="pkOpenAddTournamentModal()"]');
  await page.fill('#pk-addtournament-name', name);
  await page.evaluate(() => (document.getElementById('pk-addtournament-when') as any)._flatpickr.setDate('2026-12-20', true));
  await Promise.all([page.waitForURL(/Tournament\/profile\/\d+/, { timeout: 20_000 }), page.click('#pk-addtournament-submit')]);
  const tid = parseInt(page.url().match(/profile\/(\d+)/)![1], 10);
  created.add(tid);
  await dismissWhatsNew(page);
  await expect(page).toHaveTitle(new RegExp(name.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')));

  // A single elimination bracket, hand-seeded.
  await page.locator('button[onclick="tnOpenAddBracketModal()"]').first().click();
  await page.selectOption('#tn-addbracket-method', 'single');
  await page.selectOption('#tn-addbracket-seeding', 'manual');
  await page.click('#tn-addbracket-submit');
  await expect(page.locator('button:has-text("Paste list")')).toBeVisible();

  // Register four fighters (seeds 1-4 in this order).
  await page.locator('button:has-text("Paste list")').first().click();
  await page.fill('#tn-bulkadd-text', 'Ash\nBirch\nCedar\nDogwood');
  await page.click('#tn-bulkadd-submit');
  await expect(page.locator('#tn-bulkadd-overlay.tn-open')).toHaveCount(0, { timeout: 15_000 });
  await expect(page.locator('#tn-tabhdr-participants .tn-tab-count')).toHaveText('(4)');

  // Start: generate the draw (in-page confirm).
  await page.locator('button:has-text("Generate draw")').first().click();
  await page.locator('#tn-confirm-overlay.tn-open #tn-confirm-ok').click();
  await expect(page.locator('button', { hasText: /^\s*Generate draw\s*$/ })).toHaveCount(0, { timeout: 15_000 });

  // Record every result from the Run tab: the better seed wins each time.
  await page.click('#tn-tabhdr-bracketviz');
  const expected = [['Ash', 'Dogwood'], ['Birch', 'Cedar'], ['Ash', 'Birch']];
  for (const [winner, loser] of expected) {
    const now = page.locator('#tn-nextup .tn-nu-card').first();
    await expect(now).toContainText(winner);
    await expect(now).toContainText(loser);
    await now.locator('button.tn-nu-btn', { hasText: `${winner} wins` }).click();
    await expect(page.locator('#tn-nextup .tn-nu-card').filter({ hasText: loser }).filter({ hasText: winner })).toHaveCount(0, { timeout: 15_000 });
  }
  await expect(page.locator('#tn-nextup .tn-nu-card')).toHaveCount(0);

  // Champion.
  await expect(page.locator('#tn-tab-bracketviz')).toContainText(/CHAMPION\s*Ash/i);

  // Standings: Ash 1st, Birch 2nd, Cedar and Dogwood share 3rd.
  await page.click('#tn-tabhdr-standings');
  const table = await standingsTable(page);
  expect(await placesIn(table, ['Ash', 'Birch', 'Cedar', 'Dogwood'])).toEqual([1, 2, 3, 3]);

  // Clean up through the Edit dialog: type the name, then Delete forever.
  await page.locator('button[onclick="tnOpenEditTournamentModal()"]').first().click();
  await page.click('#tn-et-delete-open');
  await expect(page.locator('#tn-et-delete-go')).toBeDisabled();
  await page.fill('#tn-et-delete-name', name);
  await expect(page.locator('#tn-et-delete-go')).toBeEnabled();
  await Promise.all([page.waitForURL(/Route=(Park|Kingdom)\/profile/, { timeout: 20_000 }), page.click('#tn-et-delete-go')]);
  created.delete(tid);
  const gone = await get(page, `TournamentAjax/tournament/${tid}/brackets`);
  expect(gone.status === 0 && (gone.brackets || []).length > 0).toBe(false);
  await ctx.close();
});

// ---- 2. Ironman keypad ----

test('ironman keypad: rapid taps and typed numbers all land in order, undo, standings key', async ({ browser }, testInfo) => {
  needSetup(testInfo);
  const { ctx, page } = await signIn(browser, { width: 1280, height: 900 });
  const tid = await apiTournament(page, `${PREFIX} ironman`);
  const bid = await apiBracket(page, tid, { Method: 'ironman', Rings: 1 }, ['Ash', 'Birch', 'Cedar', 'Dogwood']);
  const parts = ok(await get(page, `TournamentAjax/bracket/${bid}/participants`), 'participants').participants as any[];
  const pid: Record<string, number> = {};
  const num: Record<string, number> = {};
  for (const p of parts) { pid[p.Alias] = parseInt(p.ParticipantId, 10); num[p.Alias] = parseInt(p.ParticipantNumber, 10); }

  await openTournament(page, tid, 'bracketviz');
  const tile = (who: string) => page.locator(`.tn-im-card[data-pid="${pid[who]}"]`);
  const box = page.locator('.tn-im-qe-input').first();
  await expect(tile('Ash')).toBeVisible();

  // As fast as a scorer goes: taps and typed numbers back to back, no waiting for saves.
  // (A second tap on the same tile within 300 ms is a finger bounce, so repeat taps on one
  // tile are spaced just past that.)
  const sequence: string[] = [];
  const tap = async (who: string) => { await tile(who).click(); sequence.push(who); };
  const type = async (who: string) => { await box.click(); await box.fill(String(num[who])); await box.press('Enter'); sequence.push(who); };
  await tap('Ash');
  await page.waitForTimeout(320);
  await tap('Ash');
  await tap('Birch');
  await type('Cedar');
  await type('Cedar');
  await tap('Dogwood');
  await type('Ash');
  await page.waitForTimeout(320);
  await tap('Ash');

  // Every fight saved once, in the order entered.
  const winners = async () => {
    const m = ok(await get(page, `TournamentAjax/bracket/${bid}/matches`), 'matches').matches as any[];
    const byId = Object.fromEntries(Object.entries(pid).map(([a, p]) => [p, a]));
    return m.filter((x) => parseInt(x.Participant1Id, 10) > 0 && !parseInt(x.Voided, 10))
      .sort((a, b) => parseInt(a.Order, 10) - parseInt(b.Order, 10))
      .map((x) => byId[parseInt(x.Participant1Id, 10)]);
  };
  await expect.poll(winners, { timeout: 20_000 }).toEqual(sequence);
  await expect(page.locator('.tn-im-history-row').first()).toContainText('Ash');

  // Undo last fight (in-page confirm): the last Ash win goes.
  // The fight history repaints a moment after the last save (debounced); undo from it once
  // it shows the latest fight (an older Undo is refused as stale, never takes back the wrong one).
  await expect(page.locator('.tn-im-undo-btn').first()).toHaveAttribute('data-tip', new RegExp(`fight #${sequence.length} \\(Ash won\\)`), { timeout: 10_000 });
  await page.locator('.tn-im-undo-btn').first().click();
  await expect(page.locator('#tn-confirm-title')).toHaveText(`Undo fight #${sequence.length}?`);
  await page.locator('#tn-confirm-overlay.tn-open #tn-confirm-ok').click();
  sequence.pop();
  await expect.poll(winners, { timeout: 15_000 }).toEqual(sequence);

  // Ash 3 wins (best streak 2), Cedar 2 (2), Birch 1, Dogwood 1: places 1, 2, 3, 3.
  await page.click('#tn-tabhdr-standings');
  const table = await standingsTable(page, bid);
  const key = page.locator('#tn-tab-standings .tn-std-key', { hasText: 'Max Streak' }).first();
  await expect(key).toContainText('Ranked by Wins, then Max Streak');
  await expect(key).toContainText('Fighters level on both share the place');
  expect(await placesIn(table, ['Ash', 'Cedar', 'Birch', 'Dogwood'])).toEqual([1, 2, 3, 3]);
  expect(await table.locator('thead').innerText()).not.toMatch(/\bL(oss(es)?)?\b/);

  ok(await deleteTournament(page, tid), 'delete');
  await ctx.close();
});

// ---- 3. Standings scroll sideways on a phone ----

test('phone 375px: the Standings table scrolls sideways and its last column is reachable', async ({ browser }, testInfo) => {
  needSetup(testInfo);
  const { ctx: setup, page: sp } = await signIn(browser, { width: 1280, height: 900 });
  const tid = await apiTournament(sp, `${PREFIX} phone standings`);
  const bid = await apiBracket(sp, tid, { Method: 'round-robin' }, ['Ash', 'Birch', 'Cedar', 'Dogwood']);
  const matches = ok(await get(sp, `TournamentAjax/bracket/${bid}/matches`), 'matches').matches as any[];
  for (const m of matches.filter((x) => parseInt(x.Participant1Id, 10) > 0 && parseInt(x.Participant2Id, 10) > 0)) {
    ok(await post(sp, `TournamentAjax/match/${m.MatchId}/${tid}`, { Result: '1-wins', Participant1Id: m.Participant1Id, Participant2Id: m.Participant2Id }), 'result');
  }
  await setup.close();

  const { ctx, page } = await signIn(browser, { width: 375, height: 812, touch: true });
  await openTournament(page, tid, 'standings');
  const table = await standingsTable(page, bid);
  const m = await table.evaluate((t) => {
    let sc: HTMLElement | null = t.parentElement;
    while (sc && sc !== document.body) {
      const ox = getComputedStyle(sc).overflowX;
      if (ox === 'auto' || ox === 'scroll') break;
      sc = sc.parentElement;
    }
    if (!sc || sc === document.body) return null;
    const head = (t as HTMLTableElement).tHead!.rows[0].cells;
    const last = head[head.length - 1];
    const before = { sw: sc.scrollWidth, cw: sc.clientWidth };
    sc.scrollLeft = sc.scrollWidth;
    const r = last.getBoundingClientRect();
    const s = sc.getBoundingClientRect();
    const out = { ...before, scrolled: sc.scrollLeft, lastLeft: r.left, lastRight: r.right, boxLeft: s.left, boxRight: s.right, lastText: last.textContent!.trim(), docW: document.documentElement.scrollWidth, vw: document.documentElement.clientWidth };
    sc.scrollLeft = 0;
    return out;
  });
  expect(m, 'the table sits in a horizontal scroller').not.toBeNull();
  expect(m!.sw, 'wider than the phone').toBeGreaterThan(m!.cw);
  expect(m!.scrolled).toBeGreaterThan(0);
  expect(m!.lastRight, `last column (${m!.lastText}) reachable`).toBeLessThanOrEqual(m!.boxRight + 1);
  expect(m!.lastLeft).toBeGreaterThanOrEqual(m!.boxLeft - 1);
  expect(m!.docW, 'the page itself does not scroll sideways').toBeLessThanOrEqual(m!.vw);
  await ctx.close();

  const { ctx: c2, page: p2 } = await signIn(browser, { width: 1280, height: 900 });
  await p2.goto(`index.php?Route=Park/profile/${PARK}`);
  ok(await deleteTournament(p2, tid), 'delete');
  await c2.close();
});

// ---- 4. Points grid on a phone ----

test('phone 375px: the Points grid shows every score button of a round', async ({ browser }, testInfo) => {
  needSetup(testInfo);
  const scale = '10,9,8,7,6,5,4,3,2,1,0';
  const { ctx: setup, page: sp } = await signIn(browser, { width: 1280, height: 900 });
  const tid = await apiTournament(sp, `${PREFIX} phone points`);
  const bid = await apiBracket(sp, tid, { Method: 'points', PointRounds: 3, PointMode: 'fixed', PointScale: scale }, ['Ash', 'Birch', 'Cedar']);
  await setup.close();

  const { ctx, page } = await signIn(browser, { width: 375, height: 812, touch: true });
  await openTournament(page, tid, 'bracketviz');
  const grid = page.locator('#tn-bv-container .tn-points-grid-scroll').first();
  await expect(grid).toBeVisible();
  const m = await grid.evaluate((sc) => {
    const s = sc.getBoundingClientRect();
    const row = sc.querySelector('tbody tr');
    const cell = row && (row.querySelector('[data-round="1"]') || row.querySelector('td .tn-pip')?.closest('td'));
    const pips = cell ? [...cell.querySelectorAll('.tn-pip')] : [];
    const inside = pips.filter((p) => { const r = p.getBoundingClientRect(); return r.left >= s.left - 1 && r.right <= s.right + 1 && r.width >= 32 && r.height >= 32; });
    const head = [...sc.querySelectorAll('thead th')].map((th) => th.textContent!.trim());
    return { total: pips.length, inside: inside.map((p) => p.textContent!.trim()), head };
  });
  expect(m.total, 'round 1 offers every value of the scale').toBe(scale.split(',').length);
  expect(m.inside, 'all of round 1’s buttons are on screen, at least 32px').toEqual(scale.split(','));
  expect(m.head.join(' ')).toMatch(/R(ound)?\s*1/);

  // A tap on a button scores it.
  const ash = page.locator('#tn-bv-container .tn-points-grid-scroll tbody tr', { hasText: 'Ash' }).first();
  await ash.locator('[data-round="1"] .tn-pip[data-val="9"], .tn-pip[data-val="9"]').first().click();
  await expect.poll(async () => {
    const st = ok(await get(page, `TournamentAjax/bracket/${bid}/pointstandings`), 'pointstandings').standings as any[];
    return st.find((r) => r.Alias === 'Ash')?.Total;
  }, { timeout: 15_000 }).toBe('9.00');
  await ctx.close();

  const { ctx: c2, page: p2 } = await signIn(browser, { width: 1280, height: 900 });
  await p2.goto(`index.php?Route=Park/profile/${PARK}`);
  ok(await deleteTournament(p2, tid), 'delete');
  await c2.close();
});

// ---- 5. Dialogs and keyboard ----

test('dialogs and keyboard: safe confirms, arrow-key player pick, cancelled result', async ({ browser }, testInfo) => {
  needSetup(testInfo);
  const { ctx, page } = await signIn(browser, { width: 1280, height: 900 });
  const tid = await apiTournament(page, `${PREFIX} dialogs`);
  const bid = await apiBracket(page, tid, { Method: 'single', BestOf: 3 }, ['Ash', 'Birch', 'Cedar', 'Dale']);
  await openTournament(page, tid, 'bracketviz');

  // Enter on a destructive dialog cancels; two dialogs at once are asked one after the other.
  await page.evaluate(() => {
    const w = window as any; w.__log = [];
    w.tnConfirm({ title: 'Delete it?', danger: true, onConfirm: () => w.__log.push('deleted') });
    w.tnConfirm({ title: 'Second?', onConfirm: () => w.__log.push('second') });
  });
  await expect(page.locator('#tn-confirm-cancel')).toBeFocused();
  await page.keyboard.press('Enter');
  await expect(page.locator('#tn-confirm-overlay')).toContainText('Second?');
  await page.locator('#tn-confirm-ok').click();
  expect(await page.evaluate(() => (window as any).__log)).toEqual(['second']);

  // Track Fights: taking the deciding fight back stops the save it had started.
  await page.locator('.tn-nu-toggle-btn[data-mode="track"]').click();
  const pips = page.locator('.tn-nu-card-track').first().locator('.tn-nu-track-pips[data-side="1"] .tn-bout-pip');
  await pips.nth(0).click();
  await pips.nth(1).click();
  await expect(page.locator('.tn-toast', { hasText: 'Recording' })).toBeVisible();
  await pips.nth(1).click();
  await expect(page.locator('.tn-toast', { hasText: 'Recording' })).toHaveCount(0);
  await page.waitForTimeout(3000);
  const ms = ok(await get(page, `TournamentAjax/bracket/${bid}/matches`), 'matches').matches as any[];
  expect(ms.filter((m) => m.Result).length).toBe(0);

  // A player is found and picked without the mouse.
  await page.evaluate(() => { const w = window as any; w.tnActivateTab('participants'); w.tnOpenRegisterModal(); });
  await page.locator('#tn-register-player-text').fill(USER.split('_')[0]);
  await expect(page.locator('#tn-register-player-results .kn-ac-item').first()).toBeVisible({ timeout: 10_000 });
  await page.keyboard.press('ArrowDown');
  await page.keyboard.press('Enter');
  await expect(page.locator('#tn-register-player-id')).not.toHaveValue(/^0?$/);

  ok(await deleteTournament(page, tid), 'delete');
  await ctx.close();
});

// ---- 6. Points bracket from the phone steps ----

test('phone 375px: the Add Bracket steps set up a Points bracket', async ({ browser }, testInfo) => {
  needSetup(testInfo);
  const { ctx, page } = await signIn(browser, { width: 375, height: 812, touch: true });
  const tid = await apiTournament(page, `${PREFIX} phone wizard`);
  await openTournament(page, tid, 'brackets');
  await page.evaluate(() => (window as any).tnOpenAddBracketModal());
  const dlg = page.locator('#tn-addbracket-overlay');
  const step = dlg.locator('.tn-wiz-step--active');
  const next = dlg.locator('.tn-wiz-next');
  // Retired seedings are in the form (for old brackets) but never on offer: the server refuses them.
  expect(await dlg.locator('.tn-wiz-opt[hidden]').evaluateAll((e) => e.map((x) => getComputedStyle(x).display))).toEqual(['none', 'none']);
  await step.locator('.tn-wiz-opt').first().click();
  await next.click();
  await step.locator('.tn-wiz-opt[data-val="points"]').click();
  await next.click();
  await next.click();
  await expect(step).toContainText('Rounds and scoring');
  await step.locator('.tn-wiz-stepper-btn').last().click();
  await step.locator('input').fill('5,5');
  await next.click();
  await expect(step.locator('.tn-wiz-pts-err')).toContainText('Duplicate');
  await step.locator('input').fill('4,2,0');
  await next.click();
  await expect(step).toContainText('4 rounds');
  await next.click();
  await expect.poll(async () => {
    const b = await page.evaluate(() => Object.values((window as any).TnConfig?.bracketData ?? {})[0] as any).catch(() => null);
    return b ? [b.Bracket.Method, Number(b.Bracket.PointRounds), String(b.Bracket.PointScale)] : null;
  }, { timeout: 15_000 }).toEqual(['points', 4, '4,2,0']);
  ok(await deleteTournament(page, tid), 'delete');
  await ctx.close();
});

// ---- 7. Phone: recording results ----

test('phone 320px: Undo is a button of its own, best of 5 fits, a lost session offers to sign in', async ({ browser }, testInfo) => {
  needSetup(testInfo);
  const { ctx, page } = await signIn(browser, { width: 320, height: 568, touch: true });
  const tid = await apiTournament(page, `${PREFIX} phone results`);
  const bid = await apiBracket(page, tid, { Method: 'single', BestOf: 5 }, ['Ash', 'Birch', 'Cedar', 'Dale']);
  const recorded = async () => (ok(await get(page, `TournamentAjax/bracket/${bid}/matches`), 'matches').matches as any[]).filter((m) => m.Result).length;
  await openTournament(page, tid, 'bracketviz');

  await page.locator('.tn-nu-btn[data-mid][data-r="1-wins"]').first().tap();
  const notice = page.locator('.tn-toast-has-btn');
  await expect(notice).toContainText(' beat ');
  // A tap on the notice itself goes through to the page; only its button takes the result back.
  expect(await notice.evaluate((n) => getComputedStyle(n).pointerEvents)).toBe('none');
  await notice.locator('.tn-toast-btn').tap();
  await expect.poll(recorded).toBe(0);

  // The bout pips of both fighters are inside the dialog.
  await page.locator('.tn-nu-btn-more').first().tap();
  await expect(page.locator('#tn-recordresult-overlay')).toHaveClass(/tn-open/);
  const outside = await page.evaluate(() => {
    const box = document.querySelector('.tn-rr-box')!.getBoundingClientRect();
    return [...document.querySelectorAll('.tn-rr-box .tn-bout-pip')].map((e) => e.getBoundingClientRect())
      .filter((r) => r.width > 0 && (r.right > box.right || r.left < box.left)).length;
  });
  expect(outside).toBe(0);

  // The session ends while the dialog is open: the result is not saved, and the page says why.
  await ctx.clearCookies();
  await page.locator('#tn-recordresult-overlay .tn-win[data-val="1-wins"]').tap();
  await page.locator('#tn-recordresult-submit').tap();
  await expect(page.locator('#tn-confirm-overlay')).toContainText('You have been signed out');
  await Promise.all([page.waitForURL(/Route=Login/), page.locator('#tn-confirm-ok').tap()]);
  await page.fill('input[name="username"]', USER);
  await page.fill('input[name="password"]', PASS);
  await Promise.all([page.waitForURL(new RegExp(`Tournament/profile/${tid}`), { timeout: 20_000 }), page.click('#lg-submit-btn')]);
  await dismissWhatsNew(page);
  expect(await recorded()).toBe(0);
  ok(await deleteTournament(page, tid), 'delete');
  await ctx.close();
});

test('Run tab: slim header, and a heading naming the weapon style of the open bracket', async ({ browser }, testInfo) => {
  needSetup(testInfo);
  const { ctx, page } = await signIn(browser, { width: 1280, height: 900 });
  const tid = await apiTournament(page, `${PREFIX} heading`);
  await apiBracket(page, tid, { Style: 'Florentine', Method: 'single' }, ['Ash', 'Birch', 'Cedar', 'Dogwood']);
  await apiBracket(page, tid, { Style: 'Great Weapon', Method: 'round-robin' }, ['Ash', 'Birch', 'Cedar']);
  await openTournament(page, tid, 'brackets');
  const hero = page.locator('.tn-hero');
  const height = async () => (await hero.boundingBox())!.height;
  let tall = 0;   // once the header has settled
  await expect.poll(async () => { const h = await height(); const still = h === tall; tall = h; return still; }).toBe(true);

  await page.click('#tn-tabhdr-bracketviz');
  await expect.poll(height).toBeLessThan(tall / 1.5);
  const title = page.locator('.tn-run-title:visible');
  await expect(title).toHaveText(/Florentine\s+Single Elimination/);
  await page.locator('#tn-tab-bracketviz .tn-bk-pill', { hasText: 'Great Weapon' }).click();
  await expect(title).toHaveText(/Great Weapon\s+Round Robin/);

  // Back and forth faster than the animation still ends at full height.
  for (const tab of ['about', 'bracketviz', 'about']) await page.click(`#tn-tabhdr-${tab}`);
  await expect.poll(height).toBe(tall);

  await deleteTournament(page, tid);
  await ctx.close();
});

test('Quick Bracket: names typed without waiting all get a seat; a long name stays in its matrix column', async ({ browser }, testInfo) => {
  needSetup(testInfo);
  const { ctx, page } = await signIn(browser, { width: 1280, height: 900 });
  const tid = await apiTournament(page, `${PREFIX} quick seats`);
  const quick = async (size: number) => (ok(await post(page, `TournamentAjax/tournament/${tid}/quickbracket`, { Method: 'single', DrawSize: size, Style: 'Open Weapons' }), 'quickbracket')).bracketId as number;
  const seated = async (bid: number) => (ok(await get(page, `TournamentAjax/bracket/${bid}/participants`), 'participants').participants as any[])
    .sort((a, b) => a.DraftSeat - b.DraftSeat).map((p) => p.Alias);
  const bid = await quick(8);
  // Every save and every refetch is slow, so refetches land while later names are being saved.
  await page.route(/TournamentAjax/, async (r) => { await new Promise((z) => setTimeout(z, 300)); await r.continue().catch(() => {}); });
  await openTournament(page, tid, 'bracketviz');
  if (!(await page.locator('.tn-qb-input').count())) await page.locator('.tn-qb-empty').first().click();
  await expect(page.locator('.tn-qb-input')).toBeFocused();
  const names = ['Qx Ash', 'Qx Birch', 'Qx Cedar', 'Qx Dale', 'Qx Elm', 'Qx Fir'];
  for (const n of names) {
    await page.keyboard.type(n, { delay: 15 });
    await page.keyboard.press('Enter');
  }
  await expect.poll(() => seated(bid), { timeout: 20_000 }).toEqual(names);
  await page.unroute(/TournamentAjax/);

  const long = 'Viscount Sir Wrenfield Oakenshade Archmage of the Western Marches';
  const rr = await apiBracket(page, tid, { Method: 'round-robin' }, [long, 'Birch', 'Cedar', 'Dale']);
  await page.goto(page.url().split('#')[0]);
  await dismissWhatsNew(page);
  await page.evaluate((b) => (window as any).tnGoToBracket(b), rr);
  await page.getByRole('button', { name: 'Matrix' }).click();
  const cell = page.locator('.tn-rr-mx-player-col', { hasText: long });
  expect(await cell.evaluate((e) => e.scrollWidth - e.clientWidth)).toBeLessThanOrEqual(1);
  await expect(cell.locator('.tn-rr-mx-avatar')).toHaveText('VM');
  ok(await deleteTournament(page, tid), 'delete');
  await ctx.close();
});

test('Brackets tab: a lost reply is caught up; added and removed fighters show at once', async ({ browser }, testInfo) => {
  needSetup(testInfo);
  const { ctx, page } = await signIn(browser, { width: 1280, height: 900 });
  const tid = await apiTournament(page, `${PREFIX} catch-up`);
  const bid = await apiBracket(page, tid, { Method: 'single', Seeding: 'manual' }, ['Ash', 'Birch', 'Cedar'], false);
  // No live sync (as when its poll fails too), so what shows is the page's own doing.
  await page.route(/TournamentAjax\/tournament\/\d+\/(changes|seq)/, (r) => r.abort());
  await openTournament(page, tid, 'brackets');
  const card = page.locator(`#tn-bracket-${bid}`);
  const rows = card.locator('li[data-pid]');
  await expect(rows).toHaveCount(3);

  // The server saves the fighter, but its reply never arrives.
  await page.route(/addparticipant/, async (r) => { await r.fetch(); await r.abort(); }, { times: 1 });
  await page.evaluate(([b, t]) => (window as any).tnOpenAddParticipantModal(b, t), [bid, tid]);
  await page.fill('#tn-addparticipant-alias', 'Dale');
  await page.click('#tn-addparticipant-submit');
  await expect(page.locator('#tn-addparticipant-feedback')).toContainText('No reply from the server');
  await expect.soft(rows).toHaveCount(4, { timeout: 8_000 });

  // A fighter added normally is part of the order saved by a drag straight after.
  await page.fill('#tn-addparticipant-alias', 'Elm');
  await page.click('#tn-addparticipant-submit');
  await expect(page.locator('#tn-addparticipant-feedback')).toContainText('Added!');
  await page.keyboard.press('Escape');
  await expect.soft(rows).toHaveCount(5);
  const [saved] = await Promise.all([page.waitForRequest(/reorder/), rows.nth(0).dragTo(rows.nth(2))]);
  expect.soft(JSON.parse(/name="Order"\r\n\r\n(.*?)\r\n/.exec(saved.postData() ?? '')![1])).toHaveLength(5);

  await rows.first().locator('.tn-remove-participant').click();
  await page.click('#tn-confirm-ok');
  await expect.soft(card.locator('[data-tip="Individual Participants"]')).toHaveText('4');

  // Once the draw is made the bracket is no longer offered when registering someone.
  const listed = page.locator(`#tn-regbrackets input[value="${bid}"]`);
  await page.evaluate(() => (window as any).tnOpenRegisterModal());
  await expect(listed).toHaveCount(1);
  await page.keyboard.press('Escape');
  await page.evaluate((b) => { (window as any).TnConfig.bracketData[b].Bracket.Status = 'active'; (window as any).tnOpenRegisterModal(); }, bid);
  await expect.soft(listed).toHaveCount(0);
  ok(await deleteTournament(page, tid), 'delete');
  await ctx.close();
});

test('phone 375px: a forfeited Grand Final asks about the rematch; Escape closes one dialog', async ({ browser }, testInfo) => {
  needSetup(testInfo);
  const { ctx, page } = await signIn(browser, { width: 375, height: 740, touch: true });
  const tid = await apiTournament(page, `${PREFIX} rematch`);
  const bid = await apiBracket(page, tid, { Method: 'double' }, ['Ash', 'Birch', 'Cedar']);
  for (let i = 0; i < 9; i++) {
    const open = (ok(await get(page, `TournamentAjax/bracket/${bid}/matches`), 'matches').matches as any[])
      .find((m) => !m.Result && !+m.Voided && +m.Participant1Id && +m.Participant2Id);
    const last = open.BracketSide === 'grand-final';
    ok(await post(page, `TournamentAjax/match/${open.MatchId}/${tid}`, { Result: last ? '1-forfeits' : '1-wins', Bouts: '[]', Participant1Id: open.Participant1Id, Participant2Id: open.Participant2Id }), 'result');
    if (last) break;
  }
  await openTournament(page, tid, 'bracketviz');
  await expect.soft(page.locator('.tn-gf-confirm-banner')).toContainText('waive the rematch');

  await page.evaluate(() => { const w = window as any; w.tnOpenRegisterModal(); w.tnConfirm({ title: 'Sure?' }); });
  await expect(page.locator('#tn-confirm-overlay')).toHaveClass(/tn-open/);
  await page.keyboard.press('Escape');
  await expect(page.locator('#tn-confirm-overlay')).not.toHaveClass(/tn-open/);
  await expect.soft(page.locator('#tn-register-overlay')).toHaveClass(/tn-open/);
  await page.keyboard.press('Escape');
  await expect(page.locator('#tn-register-overlay')).not.toHaveClass(/tn-open/);
  ok(await deleteTournament(page, tid), 'delete');
  await ctx.close();
});
