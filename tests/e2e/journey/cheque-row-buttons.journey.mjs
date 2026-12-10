// The row buttons that were GET links and are now small POST forms: "Send In Safe" (under collection)
// and "Under Collection" (collected). A double click sends one request and the cheque moves once.
import { open, login, BASE, one, shot, doubleClick, countRequests, check } from './kit.mjs';

async function rowButton({ company, tab, route, mrId, tag }) {
  const { browser, page } = await open();
  await login(page);
  await page.goto(`${BASE}/ar/${company}/money-received?active=${tab}`);
  await page.locator(`a[href="#${tab}"]`).first().click().catch(() => {});
  const form = page.locator(`form[action$="/${route}/${mrId}"]`);
  if (await form.count() === 0) {
    const listed = await page.locator(`form[action*="/${route}/"]`).evaluateAll((fs) => fs.map((f) => f.action.split('/').pop()));
    await browser.close();
    return { missing: true, listed };
  }
  const button = form.locator('button[type=submit]');
  await button.scrollIntoViewIfNeeded();
  await button.locator('xpath=ancestor::td').screenshot({ path: `${(await import('./kit.mjs')).SHOTS}/${tag}-1-row-buttons.png` });
  const sent = countRequests(page, `/${route}/${mrId}`);
  await doubleClick(page, button);
  await page.waitForLoadState('networkidle');
  await page.waitForTimeout(1000);
  await shot(page, `${tag}-2-after`);
  const swal = await page.locator('.swal2-popup').count() ? (await page.locator('.swal2-popup').innerText()).replace(/\s+/g, ' ') : '';
  await browser.close();
  return { sent: sent.n, status: one(`select status from cheques where money_received_id=${mrId}`), swal };
}

// 0. Send an in-safe cheque to collection from its row (ajax modal), with a double click on Confirm.
const toCollect = 455;
{
  const { browser, page } = await open();
  await login(page);
  await page.goto(`${BASE}/ar/92/money-received?active=cheque`);
  await page.locator('a[href="#cheque"]').first().click().catch(() => {});
  await page.locator(`a.js-can-trigger-cheque-under-collection-modal[data-money-type="cheque"][data-id="${toCollect}"]`).click();
  const modal = page.locator('#send-to-under-collection-modalcheque');
  await modal.locator('button[type=submit]').waitFor({ state: 'visible' });
  await modal.locator('select[name=drawl_bank_id]').selectOption('17');
  await modal.locator('select[name=drawl_bank_id]').dispatchEvent('change');
  await modal.locator('select[name=account_type]').selectOption('27');
  await modal.locator('select[name=account_type]').dispatchEvent('change');
  await modal.locator('select[name=account_number] option[value="1930001000006119"]').waitFor({ state: 'attached', timeout: 15000 });
  await modal.locator('select[name=account_number]').selectOption('1930001000006119');
  await modal.locator('input[name=clearance_days]').fill('2');
  await shot(page, 'send-to-collection-1-modal');
  const sent = countRequests(page, '/send-cheques-to-collection');
  await doubleClick(page, modal.locator('button[type=submit]'));
  await page.locator('.swal2-popup').waitFor({ state: 'visible' });
  const text = (await page.locator('.swal2-popup').innerText()).replace(/\s+/g, ' ');
  await shot(page, 'send-to-collection-2-after');
  await page.waitForTimeout(2500);
  await browser.close();
  check('Send to collection double click: 1 request', sent.n === 1, `sent=${sent.n}`);
  check('Send to collection: the user sees Done', /Done/.test(text), text);
  check('Send to collection: cheque under collection', one(`select status from cheques where money_received_id=${toCollect}`) === 'under-collection');
}

const mrToSafe = Number(process.env.TO_SAFE ?? toCollect);
const toSafe = await rowButton({ company: 92, tab: 'cheque-under-collection', route: 'send-cheques-to-safe', mrId: mrToSafe, tag: 'row-send-to-safe' });
console.log('send to safe', JSON.stringify(toSafe));
if (!toSafe.missing) {
  check('Send In Safe double click: 1 request', toSafe.sent === 1, `sent=${toSafe.sent}`);
  check('Send In Safe: cheque back in safe', toSafe.status === 'in-safe');
}

if (process.env.SKIP_BACK) process.exit(0);
const back = await rowButton({ company: 136, tab: 'cheque-collected', route: 'send-cheques-to-under-collection-safe', mrId: 269, tag: 'row-back-under-collection' });
console.log('back to under collection', JSON.stringify(back));
if (!back.missing) {
  check('Under Collection double click: 1 request', back.sent === 1, `sent=${back.sent}`);
  check('Under Collection: cheque under collection again', back.status === 'under-collection');
  const bankTables = ['current_account_bank_statements', 'clean_overdraft_bank_statements', 'fully_secured_overdraft_bank_statements', 'overdraft_against_assignment_of_contract_bank_statements', 'overdraft_against_commercial_paper_bank_statements'];
  const rows = bankTables.reduce((s, t) => s + Number(one(`select count(*) from ${t} where money_received_id=269`)), 0);
  check('Under Collection: the deposit row is gone', rows === 0, `rows=${rows}`);
}
