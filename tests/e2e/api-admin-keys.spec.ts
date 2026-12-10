/**
 * API v2 key management (admin) end to end (H-11).
 *
 * Throwaway accounts only (see lib/api-fixtures.ts). Run serially against the worktree proxy:
 *   ORK3_E2E_BASE_URL=http://127.0.0.1:19082/orkui/ playwright test tests/e2e/api-admin-keys.spec.ts --workers=1
 */
import { test, expect, type Page } from '@playwright/test';
import {
  assertKeysAbsent, cleanupAccounts, createAccount, leftovers, login, setTheme, sql, trackThirdParty, type TestAccount,
} from './lib/api-fixtures';
import { answerStepUp, issueKey, keyRow, openKeysPage, requestActingKey, takeRevealedKey } from './lib/api-ui';

test.describe.configure({ mode: 'serial' });

let admin: TestAccount;
let plain: TestAccount;
let owner: TestAccount;
let page: Page;
const issuedKeys: string[] = [];
const tag = Date.now().toString(36);
const keyName = `e2e-key-${tag}`;
const actingName = `e2e-acting-${tag}`;

test.beforeAll(async ({ browser }) => {
  admin = createAccount('adm', { admin: true });
  plain = createAccount('plain');
  owner = createAccount('own');
  page = await (await browser.newContext()).newPage();
});

test.afterAll(async () => {
  const ids = [admin?.id, plain?.id, owner?.id].filter(Boolean) as number[];
  try {
    assertKeysAbsent(issuedKeys);
  } finally {
    await page?.context().close();
    cleanupAccounts();
  }
  expect(leftovers(ids)).toBe(0);
});

test('logged out: the keys page and its ajax send you to log in', async ({ browser }) => {
  const ctx = await browser.newContext();
  const p = await ctx.newPage();
  await p.goto('./index.php?Route=AdminApi/keys');
  await expect(p.locator('#lg-form')).toBeVisible();
  const r = await p.request.get('./index.php?Route=AdminApi/keysajax/list', { maxRedirects: 0 });
  expect(r.status()).toBeLessThan(400 + 1);
  expect((await r.text()).includes('ork_sk_')).toBe(false);
  await ctx.close();
});

test('a non-admin is refused the keys page and its ajax', async () => {
  await login(page, plain);
  await page.goto('./index.php?Route=AdminApi/keys');
  await expect(page.locator('.ak-banner-danger')).toContainText('Only ORK admins');
  await expect(page.locator('#ak-new')).toHaveCount(0);
  await expect(page.locator('#ak-table')).toHaveCount(0);
  const r = await page.request.get('./index.php?Route=AdminApi/keysajax/list');
  expect((await r.json()).status).toBe(5);
  const u = await page.request.get('./index.php?Route=AdminApi/usageajax/overview');
  const ut = await u.text();
  expect(ut.slice(0, 300) + ' / ' + u.status()).toContain('"status":5');
  await page.context().clearCookies();
});

test('admin issues a key and sees it exactly once', async () => {
  await login(page, admin);
  await openKeysPage(page).catch(async () => {
    // an empty grid has one "No keys yet." row, which openKeysPage treats as a row
    await expect(page.locator('#ak-table')).toBeVisible();
  });
  const key = await issueKey(page, owner, keyName, ['players:read', 'reports:read'], admin.password);
  issuedKeys.push(key);
  await expect(keyRow(page, keyName)).toBeVisible();
  const row = keyRow(page, keyName);
  await expect(row).toContainText(key.split('_')[3]);
  await expect(row).toContainText('Active');
  // Only the hash is stored: the full key never comes back from the list or the detail history.
  const list = await (await page.request.get('./index.php?Route=AdminApi/keysajax/list')).text();
  expect(list.includes(key)).toBe(false);
  await page.reload();
  expect(await page.content()).not.toContain(key);
  expect(sql(`SELECT COUNT(*) FROM ork_api_key WHERE name='${keyName}'`)).toBe('1');
});

test('admin edits the scopes of the key', async () => {
  await openKeysPage(page);
  const row = keyRow(page, keyName);
  await expect(row.locator('.ak-col-scopes')).toHaveText('2');
  await row.locator('button[data-act=edit]').click();
  await expect(page.locator('#ak-form-overlay.ak-open')).toBeVisible();
  await expect(page.locator('#ak-form-title')).toContainText(keyName);
  await page.locator('#ak-scopes [data-ak-tree="expand"]').click();
  await page.locator('#ak-scopes input[value="reports:read"]').uncheck();
  await page.locator('#ak-scopes input[value="attendance:read"]').check();
  await page.locator('#ak-scopes input[value="events:write"]').check();
  await page.click('#ak-form-save');
  await answerStepUp(page, admin.password, 1500); // adding scopes widens the key: step-up unless still fresh
  await expect(page.locator('#ak-notice')).toContainText('Saved');
  await expect(keyRow(page, keyName).locator('.ak-col-scopes')).toHaveText('3');
  const scopes = sql(`SELECT scopes FROM ork_api_key WHERE name='${keyName}'`);
  expect(scopes).toContain('attendance:read');
  expect(scopes).toContain('events:write');
  expect(scopes).not.toContain('reports:read');
});

test('admin rotates the key and sees the new one once', async () => {
  await openKeysPage(page);
  await keyRow(page, keyName).locator('button[data-act=rotate]').click();
  await expect(page.locator('#ak-action-overlay.ak-open')).toBeVisible();
  await page.fill('#ak-action-grace', '3');
  await page.click('#ak-action-ok');
  await answerStepUp(page, admin.password, 1500);
  const next = await takeRevealedKey(page);
  expect(issuedKeys).not.toContain(next);
  issuedKeys.push(next);
  // The old key stays (grace) and a successor exists.
  expect(Number(sql(`SELECT COUNT(*) FROM ork_api_key WHERE name='${keyName}'`))).toBeGreaterThanOrEqual(2);
});

test('admin suspends, resumes, suspends again and revokes the key', async () => {
  await openKeysPage(page);
  const id = sql(`SELECT MAX(api_key_id) FROM ork_api_key WHERE name='${keyName}' AND status='active'`);
  const row = page.locator(`#ak-table tbody tr:has(button[data-act=suspend][data-id="${id}"])`);
  await row.locator('button[data-act=suspend]').click();
  await page.fill('#ak-action-reason', 'e2e suspend');
  await page.click('#ak-action-ok');
  await expect(page.locator('#ak-notice')).toContainText('suspended');
  const srow = page.locator(`#ak-table tbody tr:has(button[data-act=resume][data-id="${id}"])`);
  await expect(srow).toContainText('Suspended');
  expect(sql(`SELECT status FROM ork_api_key WHERE api_key_id=${id}`)).toBe('suspended');
  // Resume goes through the in-page confirm dialog, never a native one.
  await srow.locator('button[data-act=resume]').click();
  await page.locator('[data-ork-ok]').click();
  await expect(page.locator('#ak-notice')).toContainText('resumed');
  expect(sql(`SELECT status FROM ork_api_key WHERE api_key_id=${id}`)).toBe('active');
  await page.locator(`#ak-table tbody tr:has(button[data-act=suspend][data-id="${id}"]) button[data-act=suspend]`).click();
  await page.fill('#ak-action-reason', 'e2e suspend again');
  await page.click('#ak-action-ok');
  await expect(page.locator('#ak-notice')).toContainText('suspended');
  // Revoke needs a reason.
  await page.locator(`#ak-table tbody tr:has(button[data-act=revoke][data-id="${id}"]) button[data-act=revoke]`).click();
  await page.click('#ak-action-ok');
  await expect(page.locator('#ak-action-err')).toContainText('reason is required');
  await page.fill('#ak-action-reason', 'e2e revoke');
  await page.click('#ak-action-ok');
  await expect(page.locator('#ak-notice')).toContainText('revoked');
  expect(sql(`SELECT status FROM ork_api_key WHERE api_key_id=${id}`)).toBe('revoked');
  await expect(page.locator(`#ak-table tbody tr:has(td .ak-prefix) >> text=Revoked`).first()).toBeVisible();
  // The detail dialog shows the history for the key.
  await page.locator(`#ak-table tbody tr:has(button[data-act=detail][data-id="${id}"]) button[data-act=detail]`).click();
  await expect(page.locator('#ak-detail-body')).toContainText('History');
  await page.keyboard.press('Escape');
});

test('admin requests an acting key and sees no key material', async () => {
  await openKeysPage(page);
  const responses: string[] = [];
  page.on('response', async (res) => {
    if (res.url().includes('keysajax/request')) responses.push(await res.text().catch(() => ''));
  });
  await requestActingKey(page, owner, actingName, ['players:read'], admin.password);
  expect(responses.length).toBeGreaterThan(0);
  for (const body of responses) {
    expect(body).not.toMatch(/"key"\s*:/);
    expect(body).not.toMatch(/ork_sk_/);
  }
  await expect(page.locator('#ak-reveal-overlay')).toBeHidden();
  await page.click('#ak-form-cancel');
  const row = keyRow(page, actingName);
  await expect(row).toContainText('Pending owner confirmation');
  expect(await page.content()).not.toMatch(/ork_sk_[A-Za-z0-9_]{20,}/);
  // The request is addressed to the owner, and the secret is not set yet.
  expect(sql(`SELECT status FROM ork_api_key WHERE name='${actingName}'`)).toBe('pending');
  expect(Number(sql(`SELECT COUNT(*) FROM ork_notification WHERE mundane_id=${owner.id} AND message LIKE '%API key that acts as you%'`))).toBe(1);
  // The admin cancels the request.
  await row.locator('button[data-act=revoke]').click();
  await page.fill('#ak-action-reason', 'e2e cancel');
  await page.click('#ak-action-ok');
  await expect(page.locator('#ak-notice')).toContainText('revoked');
});

test('scope tree: select all, per-group and leaf cascade with partial state', async () => {
  await page.goto('./index.php?Route=AdminApi/keys');
  await page.click('#ak-new');
  await expect(page.locator('#ak-form-overlay.ak-open')).toBeVisible();
  const tree = page.locator('#ak-scopes');
  const leaves = tree.locator('input.ak-leaf');
  const total = await leaves.count();
  expect(total).toBeGreaterThan(20);
  await expect(tree.locator('.ak-scope-group.ak-open')).toHaveCount(0);      // starts collapsed
  await tree.locator('.ak-scope-group').first().locator('.ak-group-toggle').click();
  await expect(tree.locator('.ak-scope-group.ak-open')).toHaveCount(1);
  await tree.locator('#ak-all').check();
  await expect(tree.locator('input.ak-leaf:checked')).toHaveCount(total);
  const grp = tree.locator('.ak-scope-group').nth(5);
  await grp.locator('.ak-grp').uncheck();
  await expect(grp.locator('input.ak-leaf:checked')).toHaveCount(0);
  expect(await tree.locator('#ak-all').evaluate((e: HTMLInputElement) => e.indeterminate)).toBe(true);
  await grp.locator('.ak-group-toggle').click();
  await grp.locator('input.ak-leaf').first().check();
  expect(await grp.locator('.ak-grp').evaluate((e: HTMLInputElement) => e.indeterminate)).toBe(true);
  await tree.locator('#ak-all').check();                                       // a partial box selects everything
  await expect(tree.locator('input.ak-leaf:checked')).toHaveCount(total);
  await tree.locator('#ak-all').uncheck();
  await expect(tree.locator('input.ak-leaf:checked')).toHaveCount(0);
});

for (const theme of ['light', 'dark'] as const) {
  test(`usage dashboards render (${theme})`, async () => {
    await page.goto('./index.php?Route=AdminApi/usage');
    await setTheme(page, theme);
    await expect(page.locator('#ua-tiles')).toBeVisible();
    await expect(page.locator('#ua-attn-card')).toBeVisible();
    await expect(page.locator('#ua-keys')).toBeVisible();
    await expect(page.locator('#ua-error')).not.toHaveClass(/ua-show/);
    await page.goto('./index.php?Route=AdminApi/v1');
    await expect(page.locator('h1.rp-header-title')).toContainText('v1 Readiness');
    await expect(page.locator('#vd-tiles')).toBeVisible();
    await page.goto('./index.php?Route=AdminApi/keys');
    await expect(page.locator('#ak-table')).toBeVisible();
  });
}

test('no third-party script or data request on the key and usage pages', async () => {
  const tab = await page.context().newPage();
  const third = trackThirdParty(tab);
  for (const route of ['AdminApi/keys', 'AdminApi/usage', 'AdminApi/v1']) {
    await tab.goto('./index.php?Route=' + route);
    await tab.waitForLoadState('networkidle');
  }
  await tab.close();
  expect(third.external, third.external.join('\n')).toEqual([]);
});
