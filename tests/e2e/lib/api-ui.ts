/** UI helpers shared by the API key specs (H-11): the admin keys page and its modals. */
import { expect, type Page } from '@playwright/test';
import { dismissWhatsNew, type TestAccount } from './api-fixtures';

export const KEYS_ROUTE = './index.php?Route=AdminApi/keys';

export async function openKeysPage(page: Page): Promise<void> {
  await page.goto(KEYS_ROUTE);
  await dismissWhatsNew(page);
  await expect(page.locator('#ak-table')).toBeVisible();
  await expect(page.locator('#ak-table tbody tr').first()).toBeVisible();
}

export function keyRow(page: Page, name: string) {
  return page.locator('#ak-table tbody tr', { hasText: name });
}

/** Answers the password step-up dialog when it opens. The first sensitive action of a session asks. */
export async function answerStepUp(page: Page, password: string, wait = 4000): Promise<boolean> {
  const dlg = page.locator('#ak-stepup-overlay.ak-open');
  try {
    await dlg.waitFor({ state: 'visible', timeout: wait });
  } catch {
    return false;
  }
  await page.fill('#ak-stepup-pw', password);
  await page.click('#ak-stepup-ok');
  await expect(dlg).toHaveCount(0);
  return true;
}

/** Reads the one-time key from the reveal dialog, ticks "stored", closes it, and proves it left the DOM. */
export async function takeRevealedKey(page: Page): Promise<string> {
  const overlay = page.locator('#ak-reveal-overlay');
  await expect(overlay).toBeVisible();
  const key = ((await page.locator('#ak-reveal-key').textContent()) ?? '').trim();
  expect(key).toMatch(/^ork_(sk|pk)_[A-Za-z0-9_]+$/);
  await expect(page.locator('#ak-reveal-close')).toBeDisabled();
  await page.check('#ak-reveal-stored');
  await expect(page.locator('#ak-reveal-close')).toBeEnabled();
  await page.click('#ak-reveal-close');
  await expect(overlay).toBeHidden();
  expect(await page.content()).not.toContain(key);
  return key;
}

export async function pickOwner(page: Page, owner: TestAccount): Promise<void> {
  await page.fill('#ak-owner-q', owner.persona);
  const hit = page.locator('#ak-owner-results .ak-ac-item', { hasText: owner.persona });
  await expect(hit).toBeVisible();
  await hit.dispatchEvent('mousedown');
  await expect(page.locator('#ak-owner-chosen')).toContainText(owner.persona);
}

export async function setScopes(page: Page, scopes: string[]): Promise<void> {
  await page.locator('#ak-scopes [data-ak-tree="expand"]').click();
  const boxes = page.locator('#ak-scopes input.ak-leaf');
  const n = await boxes.count();
  for (let i = 0; i < n; i++) {
    const box = boxes.nth(i);
    const v = await box.getAttribute('value');
    if ((await box.isDisabled()) || !(await box.isVisible())) continue;
    const want = scopes.includes(v!);
    if ((await box.isChecked()) !== want) await box.setChecked(want);
  }
}

/** Issue an ordinary (non-acting) key and return its one-time text. */
export async function issueKey(page: Page, owner: TestAccount, name: string, scopes: string[], adminPassword: string): Promise<string> {
  await page.click('#ak-new');
  await expect(page.locator('#ak-form-overlay.ak-open')).toBeVisible();
  await pickOwner(page, owner);
  await page.fill('#ak-name', name);
  await page.fill('#ak-desc', 'H-11 browser test key');
  await setScopes(page, scopes);
  await page.click('#ak-form-save');
  await answerStepUp(page, adminPassword);
  return takeRevealedKey(page);
}

/** Request an acting key for `owner` through the admin form. Nothing is revealed to the admin. */
export async function requestActingKey(page: Page, owner: TestAccount, name: string, scopes: string[], adminPassword: string): Promise<void> {
  await page.click('#ak-new');
  await expect(page.locator('#ak-form-overlay.ak-open')).toBeVisible();
  await pickOwner(page, owner);
  await page.fill('#ak-name', name);
  await page.check('#ak-acts');
  await page.fill('#ak-ips', '203.0.113.0/24');
  await page.evaluate(() => {
    const el = document.getElementById('ak-expires') as any;
    el._flatpickr.setDate(new Date(Date.now() + 30 * 86400000), true);
  });
  await setScopes(page, scopes);
  await page.click('#ak-form-save');
  await answerStepUp(page, adminPassword);
  await expect(page.locator('#ak-form-sent')).toBeVisible();
}
