// Cancel an LG with a double click on Confirm. Without the guard (page as before): two requests reach
// the server and the server lock refuses the second. With the guard: one request reaches the server.
import { open, login, BASE, sql, one, shot, doubleClick, countRequests, withoutGuard, check } from './kit.mjs';

const rowsOf = (id) => Object.fromEntries(['current_account_bank_statements', 'letter_of_guarantee_cash_cover_statements', 'letter_of_guarantee_statements']
  .map((t) => [t, Number(one(`select count(*) from ${t} where letter_of_guarantee_issuance_id=${id}`))]));

async function cancelTwice(lgId, company, tag, { guard }) {
  const { browser, page } = await open();
  if (!guard) await withoutGuard(page);
  await login(page);
  const before = rowsOf(lgId);
  const sent = countRequests(page, `/letter-of-guarantee-issuance/cancel/${lgId}/`);
  await page.goto(`${BASE}/ar/${company}/letter-of-guarantee-issuance`);
  const lgType = one(`select lg_type from letter_of_guarantee_issuances where id=${lgId}`);
  await page.locator(`a[href*="active=${lgType}"], a[data-toggle="tab"][href="#${lgType}"]`).first().click().catch(() => {});
  await page.locator(`a[data-target="#cancel-deposit-modal-${lgId}"]`).click();
  const confirm = page.locator(`#cancel-deposit-modal-${lgId} button[type=submit]`);
  await confirm.waitFor({ state: 'visible' });
  await shot(page, `${tag}-1-modal`);
  await doubleClick(page, confirm);
  await page.waitForLoadState('networkidle');
  await page.waitForTimeout(1500);
  await shot(page, `${tag}-2-after`);
  const after = rowsOf(lgId);
  const toast = (await page.locator('.toast-message').allInnerTexts()).join(' | ');
  await browser.close();
  return { sent: sent.n, before, after, status: one(`select status from letter_of_guarantee_issuances where id=${lgId}`), toast };
}

const red = await cancelTwice(142, 92, 'lg-cancel-noguard', { guard: false });
console.log('without guard', JSON.stringify(red));
check('without guard: the double click sends 2 requests', red.sent === 2, `sent=${red.sent}`);
check('without guard: the LG is cancelled', red.status === 'cancelled');

const green = await cancelTwice(143, 92, 'lg-cancel-guard', { guard: true });
console.log('with guard', JSON.stringify(green));
check('with guard: the double click sends 1 request', green.sent === 1, `sent=${green.sent}`);
check('with guard: the LG is cancelled', green.status === 'cancelled');

const delta = (r) => Object.fromEntries(Object.keys(r.before).map((k) => [k, r.after[k] - r.before[k]]));
check('both LGs got the same rows from one cancel (no double refund)', JSON.stringify(delta(red)) === JSON.stringify(delta(green)), JSON.stringify({ red: delta(red), green: delta(green) }));
