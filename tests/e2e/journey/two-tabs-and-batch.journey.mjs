// Two tabs on the same LG or cheque (the second tab still shows the old status), and a double click
// on "Mark as paid". Picks rows from the local copy (company 92 and 136).
import { open, login, BASE, one, shot, doubleClick, countRequests, withoutGuard, check } from './kit.mjs';

const swalText = async (page) => {
  const box = page.locator('.swal2-popup');
  await box.waitFor({ state: 'visible', timeout: 15000 });
  return (await box.innerText()).replace(/\s+/g, ' ').trim();
};

// A. Cancel the same LG from two tabs.
if (!process.env.SKIP_A) {
  const lgId = 199, company = 92;
  const lgType = one(`select lg_type from letter_of_guarantee_issuances where id=${lgId}`);
  const refunds = () => Number(one(`select count(*) from letter_of_guarantee_cash_cover_statements where letter_of_guarantee_issuance_id=${lgId}`));
  const before = refunds();
  const { browser, context, page: a } = await open();
  await login(a);
  const b = await context.newPage();
  for (const p of [a, b]) {
    await p.goto(`${BASE}/ar/${company}/letter-of-guarantee-issuance?active=${lgType}`);
    await p.locator(`a[href*="active=${lgType}"]`).first().click().catch(() => {});
    await p.locator(`a[data-target="#cancel-deposit-modal-${lgId}"]`).click();
    await p.locator(`#cancel-deposit-modal-${lgId} button[type=submit]`).waitFor({ state: 'visible' });
  }
  await Promise.all([a.waitForNavigation(), a.locator(`#cancel-deposit-modal-${lgId} button[type=submit]`).click()]);
  const aText = await swalText(a);
  await shot(a, 'lg-two-tabs-1-tab-a');
  await Promise.all([b.waitForNavigation(), b.locator(`#cancel-deposit-modal-${lgId} button[type=submit]`).click()]);
  const bText = await swalText(b);
  await shot(b, 'lg-two-tabs-2-tab-b-refused');
  check('LG two tabs: tab A cancels', aText.includes('Success') || aText.includes('نجاح') || !aText.includes('بالفعل'), aText);
  check('LG two tabs: tab B is refused with the message', bText.includes('تم إلغاء خطاب الضمان هذا بالفعل'), bText);
  check('LG two tabs: one cash cover refund', refunds() - before === 1, `refunds +${refunds() - before}`);
  await browser.close();
}

// B. "Apply collection" on the same cheque from two tabs (ajax, .submit-form-btn).
if (!process.env.SKIP_B) {
  const mrId = 269, company = 136;
  // The deposit goes to the statement of the account the cheque was sent to (current account or an overdraft).
  const bankTables = ['current_account_bank_statements', 'clean_overdraft_bank_statements', 'fully_secured_overdraft_bank_statements', 'overdraft_against_assignment_of_contract_bank_statements', 'overdraft_against_commercial_paper_bank_statements'];
  const rows = () => bankTables.reduce((sum, t) => sum + Number(one(`select count(*) from ${t} where money_received_id=${mrId}`)), 0);
  const before = rows();
  const { browser, context, page: a } = await open();
  await login(a);
  const b = await context.newPage();
  for (const p of [a, b]) {
    await p.goto(`${BASE}/ar/${company}/money-received?active=cheque-under-collection`);
    await p.locator(`a[href="#cheque-under-collection"]`).first().click().catch(() => {});
    await p.locator(`a[data-target="#apply-collection-modal-${mrId}"]`).click();
    const modal = p.locator(`#apply-collection-modal-${mrId}`);
    await modal.locator('button[type=submit]').waitFor({ state: 'visible' });
    await modal.locator('input[name=actual_collection_date]').evaluate((el) => { el.value = '12/10/2026'; });
  }
  await shot(a, 'collect-two-tabs-0-modal');
  await doubleClick(a, a.locator(`#apply-collection-modal-${mrId} button[type=submit]`));
  await a.waitForLoadState('networkidle');
  await a.waitForTimeout(1500);
  await shot(a, 'collect-two-tabs-1-tab-a');
  await b.locator(`#apply-collection-modal-${mrId} button[type=submit]`).click();
  const bText = await swalText(b);
  await shot(b, 'collect-two-tabs-2-tab-b-refused');
  check('collect two tabs: tab B sees the refusal', bText.includes('تم تغيير حالة هذا الشيك بالفعل'), bText);
  check('collect two tabs: the bank got one deposit row', rows() - before === 1, `rows +${rows() - before}`);
  check('collect two tabs: cheque is collected', one(`select status from cheques where money_received_id=${mrId}`) === 'collected');
  check('collect two tabs: tab B button is usable again', await b.locator(`#apply-collection-modal-${mrId} button[type=submit]`).isEnabled());
  await browser.close();
}

// C. Double click on "Mark as paid" (one payable cheque), without the guard then with it.
async function markPaidTwice(mpId, tag, { guard }) {
  const company = 92;
  const { browser, page } = await open();
  if (!guard) await withoutGuard(page);
  await login(page);
  const sent = countRequests(page, '/mark-payable-cheques-as-paid');
  await page.goto(`${BASE}/ar/${company}/money-payment?active=payable_cheque`);
  await page.locator(`a[href="#payable_cheque"]`).first().click().catch(() => {});
  await page.locator(`a.js-can-trigger-cheque-under-collection-modal[data-id="${mpId}"]`).click();
  const confirm = page.locator('#send-to-under-collection-modalpayable_cheque button[type=submit]');
  await confirm.waitFor({ state: 'visible' });
  await shot(page, `${tag}-1-modal`);
  await doubleClick(page, confirm);
  const text = await swalText(page);
  await shot(page, `${tag}-2-after`);
  await page.waitForTimeout(2500);
  await browser.close();
  return { sent: sent.n, text, status: one(`select status from payable_cheques where money_payment_id=${mpId}`) };
}
const red = await markPaidTwice(1157, 'markpaid-noguard', { guard: false });
console.log('without guard', JSON.stringify(red));
check('mark paid without guard: 2 requests reach the server', red.sent === 2, `sent=${red.sent}`);
check('mark paid without guard: the cheque is paid', red.status === 'paid');
const green = await markPaidTwice(1158, 'markpaid-guard', { guard: true });
console.log('with guard', JSON.stringify(green));
check('mark paid with guard: 1 request reaches the server', green.sent === 1, `sent=${green.sent}`);
check('mark paid with guard: the cheque is paid', green.status === 'paid');
check('mark paid with guard: the user sees Done, no error', /Done/.test(green.text), green.text);
