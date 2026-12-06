/**
 * Acting-key lifecycle end to end (H-11): an admin requests an acting key for a player, the
 * player is notified, confirms on Route=ApiKeyOwner with their password, sees the key once,
 * then revokes it. A wrong password leaves the request pending. Throwaway accounts only.
 *
 *   ORK3_E2E_BASE_URL=http://127.0.0.1:19082/orkui/ playwright test tests/e2e/api-owner-keys.spec.ts --workers=1
 */
import { test, expect, type Page } from '@playwright/test';
import {
  assertKeysAbsent, cleanupAccounts, createAccount, dismissWhatsNew, leftovers, login, sql, trackThirdParty, type TestAccount,
} from './lib/api-fixtures';
import { keyRow, openKeysPage, requestActingKey } from './lib/api-ui';

test.describe.configure({ mode: 'serial' });

let admin: TestAccount;
let owner: TestAccount;
let stranger: TestAccount;
let adminPage: Page;
let ownerPage: Page;
const issuedKeys: string[] = [];
const tag = Date.now().toString(36);
const keyName = `e2e-own-${tag}`;
const declineName = `e2e-decline-${tag}`;

const OWNER = './index.php?Route=ApiKeyOwner';
const status = (name: string) => sql(`SELECT status FROM ork_api_key WHERE name='${name}'`);

/** The page removes its boot JSON from the DOM, so fetch the HTML again and read the CSRF token from it. */
async function csrfFor(p: Page): Promise<string> {
  const html = await (await p.request.get(OWNER)).text();
  const m = html.match(/<script type="application\/json" id="ako-boot">(.*?)<\/script>/s);
  return m ? (JSON.parse(m[1]).csrf as string) : '';
}

test.beforeAll(async ({ browser }) => {
  admin = createAccount('adm2', { admin: true });
  owner = createAccount('own2');
  stranger = createAccount('str2');
  adminPage = await (await browser.newContext()).newPage();
  ownerPage = await (await browser.newContext()).newPage();
  await login(adminPage, admin);
  await login(ownerPage, owner);
});

test.afterAll(async () => {
  const ids = [admin?.id, owner?.id, stranger?.id].filter(Boolean) as number[];
  try {
    assertKeysAbsent(issuedKeys);
  } finally {
    await adminPage?.context().close();
    await ownerPage?.context().close();
    cleanupAccounts();
  }
  expect(leftovers(ids)).toBe(0);
});

test('logged out: the owner page and its ajax send you to log in', async ({ browser }) => {
  const ctx = await browser.newContext();
  const p = await ctx.newPage();
  await p.goto(OWNER);
  await expect(p.locator('#lg-form')).toBeVisible();
  const r = await p.request.get('./index.php?Route=ApiKeyOwner/ajax/list');
  expect((await r.json()).status).toBe(5);
  await ctx.close();
});

test('admin requests acting keys for the player and sees no key material', async () => {
  await openKeysPage(adminPage);
  await requestActingKey(adminPage, owner, keyName, ['players:read'], admin.password);
  await adminPage.click('#ak-form-cancel');
  await expect(keyRow(adminPage, keyName)).toContainText('Pending owner confirmation');
  await openKeysPage(adminPage);
  await requestActingKey(adminPage, owner, declineName, ['players:read'], admin.password);
  await adminPage.click('#ak-form-cancel');
  expect(await adminPage.content()).not.toMatch(/ork_sk_[A-Za-z0-9_]{20,}/);
  expect(status(keyName)).toBe('pending');
  // Pending rows carry no usable secret.
  expect(sql(`SELECT COUNT(*) FROM ork_api_key WHERE name='${keyName}' AND secret_hash<>'' AND status='pending' AND last_used_at IS NOT NULL`)).toBe('0');
});

test('the player is notified and finds the request on the owner page', async () => {
  expect(Number(sql(`SELECT COUNT(*) FROM ork_notification WHERE mundane_id=${owner.id} AND message LIKE '%API key that acts as you%' AND link LIKE '%ApiKeyOwner%'`))).toBe(2);
  // The notification card on the player's own profile carries the message and links to the owner page.
  await ownerPage.goto(`./index.php?Route=Player/profile/${owner.id}`);
  await dismissWhatsNew(ownerPage);
  const note = ownerPage.locator('.pna-notif-list', { hasText: 'API key that acts as you' });
  await expect(note.first()).toBeVisible();
  await expect(note.locator('a[href*="ApiKeyOwner"]').first()).toBeVisible();
  await ownerPage.goto(OWNER);
  await expect(ownerPage.locator('#ako-pending tbody tr', { hasText: keyName })).toBeVisible();
  await expect(ownerPage.locator('#ako-pending tbody tr', { hasText: declineName })).toBeVisible();
});

test('a wrong password leaves the request pending and shows no key', async () => {
  await ownerPage.goto(OWNER);
  const row = ownerPage.locator('#ako-pending tbody tr', { hasText: keyName });
  await row.locator('button[data-act=confirm]').click();
  await expect(ownerPage.locator('#ako-ask.ako-open')).toBeVisible();
  await ownerPage.fill('#ako-pw', 'definitely-not-the-password');
  await ownerPage.click('#ako-ask-ok');
  await expect(ownerPage.locator('#ako-ask-err')).toContainText('not right');
  await expect(ownerPage.locator('#ako-reveal.ako-open')).toHaveCount(0);
  expect(status(keyName)).toBe('pending');
  expect(await ownerPage.content()).not.toMatch(/ork_sk_[A-Za-z0-9_]{20,}/);
  await ownerPage.click('#ako-ask-cancel');
});

test('another player cannot see or act on the request', async ({ browser }) => {
  const ctx = await browser.newContext();
  const p = await ctx.newPage();
  await login(p, stranger);
  await p.goto(OWNER);
  await expect(p.locator('#ako-pending tbody tr', { hasText: keyName })).toHaveCount(0);
  const id = sql(`SELECT api_key_id FROM ork_api_key WHERE name='${keyName}'`);
  const token = await csrfFor(p);
  const res = await p.request.post(`./index.php?Route=ApiKeyOwner/ajax/confirm/${id}`, {
    headers: { 'X-CSRF-Token': token, 'Content-Type': 'application/json' },
    data: { password: stranger.password },
  });
  expect(res.status()).not.toBe(200);
  expect(status(keyName)).toBe('pending');
  await ctx.close();
});

test('the player confirms with their password, sees the key once, then revokes it', async () => {
  await ownerPage.goto(OWNER);
  const row = ownerPage.locator('#ako-pending tbody tr', { hasText: keyName });
  await row.locator('button[data-act=confirm]').click();
  await ownerPage.fill('#ako-pw', owner.password);
  await ownerPage.click('#ako-ask-ok');
  const reveal = ownerPage.locator('#ako-reveal.ako-open');
  await expect(reveal).toBeVisible();
  const key = ((await ownerPage.locator('#ako-key').textContent()) ?? '').trim();
  expect(key).toMatch(/^ork_sk_(live|test)_[0-9A-Za-z]{12}_[0-9A-Za-z]{32}$/);
  issuedKeys.push(key);
  await ownerPage.click('#ako-stored');
  await expect(reveal).toHaveCount(0);
  expect(await ownerPage.content()).not.toContain(key);
  expect(status(keyName)).toBe('active');
  // After a reload the key is gone for good: only the prefix is shown.
  await ownerPage.reload();
  expect(await ownerPage.content()).not.toContain(key);
  const active = ownerPage.locator('#ako-active tbody tr', { hasText: keyName });
  await expect(active).toBeVisible();
  await expect(active).toContainText(key.split('_')[3]);
  // The admin sees it active, with no key material anywhere on the page.
  await openKeysPage(adminPage);
  await expect(keyRow(adminPage, keyName)).toContainText('Active');
  expect(await adminPage.content()).not.toContain(key);
  // Revoke through the in-page confirm dialog.
  await active.locator('button[data-act=revoke]').click();
  await ownerPage.locator('[data-ork-ok]').click();
  await expect(ownerPage.locator('#ako-banner')).toContainText('revoked');
  expect(status(keyName)).toBe('revoked');
  await expect(ownerPage.locator('#ako-active tbody tr', { hasText: keyName })).toHaveCount(0);
  await openKeysPage(adminPage);
  await expect(keyRow(adminPage, keyName)).toContainText('Revoked');
});

test('the player declines the other request', async () => {
  await ownerPage.goto(OWNER);
  const row = ownerPage.locator('#ako-pending tbody tr', { hasText: declineName });
  await row.locator('button[data-act=decline]').click();
  await ownerPage.fill('#ako-reason', 'e2e decline');
  await ownerPage.click('#ako-ask-ok');
  await expect(ownerPage.locator('#ako-banner')).toContainText('declined');
  expect(status(declineName)).toBe('revoked');
  // A declined request can never be confirmed afterwards.
  const id = sql(`SELECT api_key_id FROM ork_api_key WHERE name='${declineName}'`);
  const token = await csrfFor(ownerPage);
  const res = await ownerPage.request.post(`./index.php?Route=ApiKeyOwner/ajax/confirm/${id}`, {
    headers: { 'X-CSRF-Token': token, 'Content-Type': 'application/json' },
    data: { password: owner.password },
  });
  expect((await res.text()).includes('ork_sk_')).toBe(false);
  expect(status(declineName)).toBe('revoked');
});

test('no third-party script or data request on the owner page', async () => {
  const tab = await ownerPage.context().newPage();
  const third = trackThirdParty(tab);
  await tab.goto(OWNER);
  await tab.waitForLoadState('networkidle');
  await tab.close();
  expect(third.external, third.external.join('\n')).toEqual([]);
});
