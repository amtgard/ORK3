/**
 * Fixtures for the API v2 key / docs browser specs (H-11).
 *
 * Creates throwaway ORK accounts directly in the local docker dev DB (`ork`) and removes
 * every row they and their keys leave behind. Never touches an existing account.
 * Local docker only: it shells out to `docker exec ork3-php8-db mariadb`.
 *
 * The specs run against the worktree proxy (ORK3_E2E_BASE_URL, e.g. http://127.0.0.1:19082/orkui/).
 */
import { execFileSync } from 'node:child_process';
import { expect, type Page } from '@playwright/test';

const DB_CONTAINER = process.env.ORK3_E2E_DB_CONTAINER ?? 'ork3-php8-db';
const APP_CONTAINER = process.env.ORK3_E2E_APP_CONTAINER ?? 'ork3-php8-app';
const DB_NAME = process.env.ORK3_E2E_DB_NAME ?? 'ork';
const TEMPLATE_PLAYER = Number(process.env.ORK3_E2E_TEMPLATE_PLAYER ?? '194473'); // row copied for NOT NULL defaults

export function sql(query: string): string {
  return execFileSync(
    'docker',
    ['exec', '-i', DB_CONTAINER, 'mariadb', '-uroot', '-proot', DB_NAME, '-N', '-B', '-e', query],
    { encoding: 'utf8', maxBuffer: 64 * 1024 * 1024 },
  ).trim();
}

function credentialKey(username: string, password: string, salt: string): string {
  const php =
    '$s=$argv[1];$fs="\\$6\\$rounds=5000\\$".$s."\\$";echo substr(crypt($fs.$s.strtoupper($argv[2]).$argv[3],$fs),strlen($fs));';
  return execFileSync('php', ['-r', php, salt, username, password], { encoding: 'utf8' }).trim();
}

export interface TestAccount {
  id: number;
  username: string;
  persona: string;
  password: string;
  admin: boolean;
}

const created: TestAccount[] = [];

export function uniqueTag(): string {
  return `${Date.now().toString(36)}${Math.floor(Math.random() * 1296).toString(36)}`;
}

/** Create a throwaway player (optionally an ORK admin) with a known password. */
export function createAccount(prefix: string, opts: { admin?: boolean } = {}): TestAccount {
  const tag = uniqueTag();
  const username = `e2e_${prefix}_${tag}`.slice(0, 60);
  const persona = `E2E ${prefix} ${tag}`.slice(0, 90);
  const password = `Pw-${tag}-${Math.floor(Math.random() * 1e6)}`;
  const salt = Array.from({ length: 16 }, () => Math.floor(Math.random() * 16).toString(16)).join('');
  const key = credentialKey(username, password, salt);
  sql(
    `CREATE TEMPORARY TABLE e2e_t SELECT * FROM ork_mundane WHERE mundane_id=${TEMPLATE_PLAYER};` +
      `UPDATE e2e_t SET mundane_id=NULL, username='${username}', persona='${persona}', given_name='E2E', other_name='${prefix}', ` +
      `email='${username}@example.invalid', token='', xtoken='', password_salt='${salt}', ` +
      `password_expires='2030-01-01 00:00:00', token_expires='2030-01-01 00:00:00', company_id=0, ` +
      `park_id=0, kingdom_id=0, suspended=0, penalty_box=0, active=1, is_legend=0;` +
      `INSERT INTO ork_mundane SELECT * FROM e2e_t;` +
      `INSERT INTO ork_credential (\`key\`, expiration, resetrequest) VALUES ('${key}', '2030-01-01 00:00:00', 0);`,
  );
  const id = Number(sql(`SELECT mundane_id FROM ork_mundane WHERE username='${username}'`));
  if (!id) throw new Error('could not create test account ' + username);
  if (opts.admin) {
    sql(`INSERT INTO ork_authorization (mundane_id, park_id, kingdom_id, event_id, unit_id, role) VALUES (${id}, 0, 0, 0, 0, 'admin')`);
  }
  const acct = { id, username, persona, password, admin: !!opts.admin };
  created.push(acct);
  return acct;
}

/** Remove the accounts this process created and every key, audit, usage and notification row tied to them. */
export function cleanupAccounts(): void {
  if (!created.length) return;
  const ids = created.map((a) => a.id).join(',');
  const keyIds = sql(
    `SELECT api_key_id FROM ork_api_key WHERE owner_mundane_id IN (${ids}) OR created_by IN (${ids}) OR revoked_by IN (${ids})`,
  )
    .split('\n')
    .filter(Boolean)
    .join(',');
  if (keyIds) {
    sql(`DELETE FROM ork_api_usage WHERE api_key_id IN (${keyIds})`);
    sql(`DELETE FROM ork_api_idempotency WHERE api_key_id IN (${keyIds})`);
  }
  sql(`DELETE FROM ork_api_audit WHERE actor_mundane_id IN (${ids})` + (keyIds ? ` OR api_key_id IN (${keyIds})` : ''));
  if (keyIds) sql(`DELETE FROM ork_api_key WHERE api_key_id IN (${keyIds})`);
  sql(`DELETE FROM ork_notification WHERE mundane_id IN (${ids})`);
  sql(`DELETE FROM ork_session WHERE mundane_id IN (${ids})`);
  sql(`DELETE FROM ork_authorization WHERE mundane_id IN (${ids})`);
  for (const a of created) {
    const salt = sql(`SELECT password_salt FROM ork_mundane WHERE mundane_id=${a.id}`);
    if (salt) sql(`DELETE FROM ork_credential WHERE \`key\`='${credentialKey(a.username, a.password, salt)}'`);
  }
  sql(`DELETE FROM ork_mundane WHERE mundane_id IN (${ids})`);
  created.length = 0;
}

/** Row counts that must be zero after cleanup. */
export function leftovers(ids: number[]): number {
  if (!ids.length) return 0;
  const list = ids.join(',');
  return Number(
    sql(
      `SELECT (SELECT COUNT(*) FROM ork_mundane WHERE mundane_id IN (${list})) + ` +
        `(SELECT COUNT(*) FROM ork_api_key WHERE owner_mundane_id IN (${list}) OR created_by IN (${list})) + ` +
        `(SELECT COUNT(*) FROM ork_notification WHERE mundane_id IN (${list}))`,
    ),
  );
}

/**
 * Fail if any full key text appears in the API tables, notifications, sessions or the app and
 * web-server logs. Matches the secret part and the whole key.
 */
export function assertKeysAbsent(keys: string[]): void {
  const uniq = [...new Set(keys.filter((k) => k && k.length > 16))];
  if (!uniq.length) return;
  const dump = execFileSync(
    'docker',
    ['exec', DB_CONTAINER, 'mariadb-dump', '-uroot', '-proot', DB_NAME, 'ork_api_audit', 'ork_api_usage', 'ork_api_tally', 'ork_api_key', 'ork_api_idempotency', 'ork_notification', 'ork_session'],
    { encoding: 'utf8', maxBuffer: 256 * 1024 * 1024 },
  );
  const logs = [
    execFileSync('docker', ['exec', APP_CONTAINER, 'sh', '-c', 'cat /var/log/nginx/access.log /var/log/nginx/error.log /var/log/php8.1-fpm.log 2>/dev/null; tail -c 5000000 /var/log/php*.log 2>/dev/null; true'], { encoding: 'utf8', maxBuffer: 512 * 1024 * 1024 }),
    execFileSync('docker', ['logs', '--tail', '20000', APP_CONTAINER], { encoding: 'utf8', maxBuffer: 256 * 1024 * 1024, stdio: ['ignore', 'pipe', 'pipe'] }),
  ].join('\n');
  // Canaries: the search is only meaningful if it can see the tables and logs at all.
  expect(dump, 'table dump is empty').toContain('ork_api_key');
  expect(logs.length, 'logs are empty').toBeGreaterThan(1000);
  for (const k of uniq) {
    const secret = k.split('_').slice(-1)[0];
    for (const needle of [k, secret]) {
      expect(dump.includes(needle), 'key text found in database tables').toBe(false);
      expect(logs.includes(needle), 'key text found in logs').toBe(false);
    }
  }
}

/** Real login through the form. Leaves the page on the post-login landing page. */
export async function login(page: Page, who: TestAccount): Promise<void> {
  await page.goto('./index.php?Route=Login/login');
  await page.fill('input[name="username"]', who.username);
  await page.fill('input[name="password"]', who.password);
  await Promise.all([page.waitForLoadState('load'), page.click('#lg-submit-btn')]);
  await expect(page.locator('#lg-form')).toHaveCount(0);
  await dismissWhatsNew(page);
}

/** A fresh account gets the What's New modal on its first page; it covers the page until dismissed. */
export async function dismissWhatsNew(page: Page): Promise<void> {
  const overlay = page.locator('#wn-overlay.wn-open');
  await page.waitForLoadState('load');
  if (await overlay.isVisible().catch(() => false)) {
    await page.locator('.wn-dismiss').click();
    await expect(overlay).toHaveCount(0);
    await page.waitForTimeout(300); // let the dismiss POST land before the next navigation
  }
}

export async function logout(page: Page): Promise<void> {
  await page.context().clearCookies();
}

export async function setTheme(page: Page, theme: 'light' | 'dark'): Promise<void> {
  await page.evaluate((t) => {
    localStorage.setItem('ork_theme', t);
    document.documentElement.setAttribute('data-theme', t);
  }, theme);
}

/**
 * Collects every off-host request a page makes, other than stylesheets and fonts (the shell
 * still pulls Google Fonts and FontAwesome CSS; the F-33 flag only drops script and tracker blocks).
 */
export function trackThirdParty(page: Page): { external: string[] } {
  const seen = { external: [] as string[] };
  page.on('request', (req) => {
    const u = new URL(req.url());
    if (['data:', 'blob:', 'about:'].includes(u.protocol)) return;
    if (u.hostname === '127.0.0.1' || u.hostname === 'localhost') return;
    if (['stylesheet', 'font'].includes(req.resourceType())) return;
    seen.external.push(`${req.resourceType()} ${req.url().slice(0, 140)}`);
  });
  return seen;
}
