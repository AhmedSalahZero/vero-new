// Shared steps for browser journeys on the old system. See README.md.
import { chromium } from '/home/salah/projects/cashvero.evoqas.com/node_modules/playwright/index.mjs';
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';

export const BASE = process.env.E2E_BASE ?? 'http://127.0.0.1:8795';
export const DB = 'veroanalysis_e2e';
export const SHOTS = path.join(path.dirname(new URL(import.meta.url).pathname), 'screenshots');
fs.mkdirSync(SHOTS, { recursive: true });

// Reads the copy only. Password from E2E_DB_PASSWORD.
export function sql(query) {
  const out = execFileSync('mysql', ['-uroot', '-N', '-B', DB, '-e', query], { env: { ...process.env, MYSQL_PWD: process.env.E2E_DB_PASSWORD ?? '' } }).toString().trim();
  return out === '' ? [] : out.split('\n').map((line) => line.split('\t'));
}
export const one = (query) => (sql(query)[0] ?? [])[0];

export async function open({ width = 1366, height = 900, locale = 'ar' } = {}) {
  const browser = await chromium.launch({ channel: 'chrome' });
  const context = await browser.newContext({ viewport: { width, height }, locale });
  const page = await context.newPage();
  page.on('pageerror', (e) => console.log('  [pageerror]', e.message));
  return { browser, context, page };
}

export async function login(page, email = 'mahmoud.youssef@squadbcc.com', password = 'e2e-pass-123') {
  await page.goto(BASE + '/login');
  await page.fill('input[name=email]', email);
  await page.fill('input[name=password]', password);
  await Promise.all([page.waitForNavigation(), page.locator('form button[type=submit], form input[type=submit]').first().click()]);
}

// The page as it was before the guard: cuts the guard script out of every HTML answer.
export async function withoutGuard(page) {
  await page.route('**/*', async (route) => {
    if (route.request().resourceType() !== 'document') return route.continue();
    let res;
    try { res = await route.fetch(); } catch { return; } // the page closed while the answer was on its way
    let body = await res.text();
    body = body.replace(/<script>\s*\/\/ The same save, once at a time\.[\s\S]*?<\/script>/, '<script></script>');
    return route.fulfill({ response: res, body }).catch(() => {});
  });
}

// Counts every request the browser sends to a path, to prove what reached the server.
export function countRequests(page, part) {
  const seen = { n: 0 };
  page.on('request', (r) => { if (r.method() !== 'GET' && r.url().includes(part)) seen.n++; });
  return seen;
}

export async function shot(page, name) {
  const file = path.join(SHOTS, name + '.png');
  await page.screenshot({ path: file, fullPage: false });
  return file;
}

// Two real mouse clicks 150ms apart, like a double click on a slow page.
export async function doubleClick(page, locator, gap = 150) {
  const box = await locator.boundingBox();
  if (!box) throw new Error('button not visible');
  const x = box.x + box.width / 2, y = box.y + box.height / 2;
  await page.mouse.click(x, y);
  await page.waitForTimeout(gap);
  await page.mouse.click(x, y);
}

export const results = [];
export function check(name, ok, extra = '') {
  const line = `${ok ? 'PASS' : 'FAIL'} ${name}${extra ? ' ' + extra : ''}`;
  results.push(line);
  console.log(line);
}
