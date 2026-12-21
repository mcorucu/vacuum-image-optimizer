'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require(process.env.PLAYWRIGHT_MODULE || 'playwright');

const baseUrl = process.env.VIO_S05_BASE_URL;
const username = process.env.VIO_S05_USER;
const password = process.env.VIO_S05_PASSWORD;
const evidenceDir = process.env.VIO_S05_EVIDENCE;
if (!baseUrl || !username || !password) {
  throw new Error('VIO_S05_BASE_URL, VIO_S05_USER, and VIO_S05_PASSWORD are required.');
}

const results = { navigation: {}, focus: {}, queue: {}, migration: {}, keyboard: [] };

(async () => {
  const browser = await chromium.launch({ headless: true });
  const page = await browser.newPage({ viewport: { width: 1280, height: 900 } });
  await page.goto(baseUrl + '/wp-login.php', { waitUntil: 'domcontentloaded' });
  await page.locator('#user_login').fill(username);
  await page.locator('#user_pass').fill(password);
  await page.locator('#wp-submit').click();
  await page.waitForURL('**/wp-admin/**', { timeout: 15000 });

  await page.goto(baseUrl + '/wp-admin/upload.php?page=vacuum-image-optimizer&tab=dashboard', { waitUntil: 'domcontentloaded' });
  const nav = page.locator('nav.vacimg-tabs');
  results.navigation = await nav.evaluate((element) => {
    const links = [...element.querySelectorAll('a')];
    return {
      role: element.getAttribute('role'),
      ariaLabel: element.getAttribute('aria-label'),
      links: links.map((link) => ({
        text: link.innerText.trim(),
        role: link.getAttribute('role'),
        selected: link.getAttribute('aria-selected'),
        current: link.getAttribute('aria-current'),
        href: link.getAttribute('href')
      })),
      currentCount: links.filter((link) => link.getAttribute('aria-current') === 'page').length
    };
  });
  assert.equal(results.navigation.role, null, 'Page navigation must use the native nav semantics.');
  assert.equal(results.navigation.currentCount, 1, 'Exactly one section link must identify the current page.');
  assert.equal(results.navigation.links.some((link) => link.role === 'tab' || link.selected !== null), false, 'Page links must not expose incomplete tab semantics.');

  let firstNavIndex = -1;
  for (let i = 0; i < 100; i += 1) {
    await page.keyboard.press('Tab');
    const isFirstNav = await page.evaluate(() => document.activeElement?.matches('.vacimg-tabs a:first-child') || false);
    results.keyboard.push(await page.evaluate(() => {
      const element = document.activeElement;
      return { tag: element.tagName, text: (element.innerText || element.value || '').trim().slice(0, 80), href: element.getAttribute('href') };
    }));
    if (isFirstNav) { firstNavIndex = i; break; }
  }
  assert.notEqual(firstNavIndex, -1, 'Keyboard Tab must reach the plugin section navigation.');
  results.focus = await page.evaluate(() => {
    const element = document.activeElement;
    const style = getComputedStyle(element);
    return { text: element.innerText.trim(), outline: style.outline, outlineColor: style.outlineColor, outlineWidth: style.outlineWidth };
  });
  assert.notEqual(results.focus.outlineColor, 'rgba(0, 0, 0, 0)', 'Keyboard focus on plugin navigation must be visible.');
  assert.ok(parseFloat(results.focus.outlineWidth) >= 2, 'Plugin navigation focus outline must be at least 2 CSS pixels.');
  if (evidenceDir) {
    const screenshot = path.join(evidenceDir, 'raw', 'screenshots', 's05-focused-section-link.png');
    fs.mkdirSync(path.dirname(screenshot), { recursive: true });
    await page.screenshot({ path: screenshot });
  }
  await page.keyboard.press('Tab');
  assert.equal(await page.evaluate(() => document.activeElement?.innerText?.trim()), 'Bulk Optimize', 'Tab must move between native section links in order.');
  await page.keyboard.press('Shift+Tab');
  assert.equal(await page.evaluate(() => document.activeElement?.innerText?.trim()), 'Dashboard', 'Shift+Tab must reverse the section-link order.');
  await page.keyboard.press('Tab');
  await page.keyboard.press('Enter');
  await page.waitForURL('**tab=bulk-optimize**', { timeout: 10000 });

  const route = await page.route('**/wp-admin/admin-ajax.php', async (route) => {
    const body = route.request().postData() || '';
    const response = (data, success = true) => route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ success, data }) });
    if (body.includes('vacimg_queue_status')) {
      return response({ stats: { state: 'idle', total: 0, pending: 0, processing: 0, completed: 0, failed: 0, remaining: 0, scanned: 0 }, failed: [] });
    }
    if (body.includes('vacimg_start_queue')) {
      await new Promise((resolve) => setTimeout(resolve, 75));
      return response({ stats: { state: 'running', total: 1, pending: 1, processing: 0, completed: 0, failed: 0, remaining: 1, scanned: 1 }, failed: [], message: 'Synthetic queue start announced.' });
    }
    if (body.includes('vacimg_process_batch')) {
      return response({ stats: { state: 'running', total: 1, pending: 0, processing: 0, completed: 0, failed: 0, remaining: 1, scanned: 1 }, failed: [], batch: { state: 'running', finished: true } });
    }
    if (body.includes('vacimg_migration_status')) {
      return response({ state: 'idle', summary: { scanned: 0, ready: 0, partial: 0, missing: 0, stale: 0, estimated_operations: 0 } });
    }
    if (body.includes('vacimg_migration_start')) {
      return response({ message: 'Synthetic migration error.' }, false);
    }
    return route.continue();
  });
  await page.waitForTimeout(150);
  results.queue = await page.evaluate(() => {
    const notice = document.querySelector('[data-vacimg-queue-notice]');
    const state = document.querySelector('[data-vacimg-queue-state]');
    return { noticeRole: notice?.getAttribute('role'), noticeLive: notice?.getAttribute('aria-live'), noticeAtomic: notice?.getAttribute('aria-atomic'), stateRole: state?.getAttribute('role'), stateLive: state?.getAttribute('aria-live'), stateAtomic: state?.getAttribute('aria-atomic') };
  });
  assert.equal(results.queue.noticeRole, 'status');
  assert.equal(results.queue.noticeLive, 'polite');
  assert.equal(results.queue.noticeAtomic, 'true');
  assert.equal(results.queue.stateRole, 'status');
  assert.equal(results.queue.stateLive, 'polite');
  assert.equal(results.queue.stateAtomic, 'true');
  await page.locator('[data-vacimg-queue-action="start"]').click();
  await page.getByText('Synthetic queue start announced.', { exact: true }).waitFor();
  assert.equal(await page.locator('[data-vacimg-queue-state]').innerText(), 'RUNNING');

  results.migration = await page.locator('[data-vacimg-migration-notice]').evaluate((element) => ({ role: element.getAttribute('role'), live: element.getAttribute('aria-live'), atomic: element.getAttribute('aria-atomic') }));
  assert.deepEqual(results.migration, { role: 'status', live: 'polite', atomic: 'true' });
  await page.locator('[data-vacimg-migration-action="start"]').click();
  await page.getByText('Synthetic migration error.', { exact: true }).waitFor();

  if (evidenceDir) {
    fs.writeFileSync(path.join(evidenceDir, 'raw', 'keyboard-a11y-regression.json'), JSON.stringify(results, null, 2));
  }
  console.log(JSON.stringify({ status: 'PASS', navigation: results.navigation, focus: results.focus, queue: results.queue, migration: results.migration, keyboardTabSteps: firstNavIndex + 1 }));
  await browser.close();
})().catch((error) => {
  console.error(error.stack || error);
  process.exit(1);
});
