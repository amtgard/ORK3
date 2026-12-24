/**
 * OGRE: write a page, reorder it, publish it, and change it without the change
 * going live early; then the menu, which is saved in one go.
 *
 * Works on one site and leaves the site as it found it (its test page goes to
 * the Trash). Needs a login that may publish there:
 *   ORK3_E2E_USERNAME, ORK3_E2E_PASSWORD
 *   ORK3_E2E_OGRE_SCOPE  e.g. k:5 (a kingdom id)
 *   ORK3_E2E_OGRE_SITE   that site's address name, e.g. my-kingdom
 */
import { test, expect, Page } from '@playwright/test';

const user = process.env.ORK3_E2E_USERNAME;
const pass = process.env.ORK3_E2E_PASSWORD;
const scope = process.env.ORK3_E2E_OGRE_SCOPE;
const site = process.env.ORK3_E2E_OGRE_SITE;

const ogre = (page: Page, route: string) => page.goto(`./index.php?Route=Cms/${route}&scope=${scope}`);
const visit = async (page: Page, route: string) => (await page.request.get(`./index.php?Route=Site/${route}`)).text();

test.beforeEach(async ({ page }) => {
  test.skip(!user || !pass || !scope || !site, 'Set ORK3_E2E_USERNAME, _PASSWORD, _OGRE_SCOPE and _OGRE_SITE');
  // The "What's new" window would cover the page on a first visit.
  await page.addInitScript(() => document.addEventListener('DOMContentLoaded', () => {
    document.head.insertAdjacentHTML('beforeend', '<style>#wn-overlay{display:none!important}</style>');
  }));
  await page.goto('./index.php?Route=Login/login');
  await page.fill('input[name="username"]', user!);
  await page.fill('input[name="password"]', pass!);
  await Promise.all([page.waitForURL((u) => !u.href.includes('Login/login')), page.press('input[name="password"]', 'Enter')]);
});

test('a page is created, reordered, published, and changed without going live early', async ({ page }) => {
  const title = `Browser test ${Date.now()}`;
  await ogre(page, 'edit/new');
  await page.fill('#cmsTitle', title);

  for (const words of ['Alpha', 'Beta']) {
    await page.locator('#cmsAddBlockBtn, #cmsAddBlockBtnEmpty').locator('visible=true').first().click();
    await page.locator('.cms-typecard', { hasText: 'A standalone section heading' }).click();
    await page.locator('.cms-block-card').last().getByLabel('Heading text').fill(words);
  }
  const cards = page.locator('.cms-block-card');
  await cards.last().getByRole('button', { name: /move .*up/i }).click();
  await page.click('#cmsPubBtn');
  await expect(page.locator('#cmsStatusBadge')).toContainText(/published/i);

  const slug = await page.inputValue('#cmsSlug');
  const live = await visit(page, `page/${site}/${slug}`);
  expect(live).toContain('Alpha');
  expect(live.indexOf('Beta')).toBeLessThan(live.indexOf('Alpha'));

  await page.fill('#cmsTitle', `${title} changed`);
  const saved = page.waitForResponse(/CmsAjax\/save/);
  await page.click('#cmsSaveBtn');
  await saved;
  expect(await visit(page, `page/${site}/${slug}`)).not.toContain(`${title} changed`);

  const published = page.waitForResponse(/CmsAjax\/publish/);
  await page.click('#cmsPubBtn');
  await published;
  expect(await visit(page, `page/${site}/${slug}`)).toContain(`${title} changed`);

  await page.click('#cmsEditBar [data-overflow-toggle]');
  await page.click('#cmsDeleteBtn');
  await page.click('#cmsConfirmOk');
  await expect(page).toHaveURL(/Cms\/index/);
});

test('menu changes go live together, when they are saved', async ({ page }) => {
  const label = `Test ${Date.now()}`;
  await ogre(page, 'nav');
  await page.click('#cmsNavAddBtn');
  await page.selectOption('#cmsNavFieldType', 'url');
  await page.fill('#cmsNavFieldLabel', label);
  await page.fill('#cmsNavFieldUrl', 'https://example.org/');
  await page.click('#cmsNavSave');
  expect(await visit(page, `view/${site}`)).not.toContain(label);

  await Promise.all([page.waitForEvent('load'), page.click('#cmsNavApply')]);
  expect(await visit(page, `view/${site}`)).toContain(label);

  await page.locator(`.cms-nav-item[data-label="${label}"] [data-act="delete"]`).click();
  await Promise.all([page.waitForEvent('load'), page.click('#cmsNavApply')]);
  expect(await visit(page, `view/${site}`)).not.toContain(label);
});
