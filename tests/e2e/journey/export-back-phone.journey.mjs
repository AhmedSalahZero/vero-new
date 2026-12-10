// Export twice from the same page, a POST lookup sent twice, Back then save again, and phone screenshots.
import { open, login, BASE, one, shot, countRequests, check } from './kit.mjs';

// 1. "Export table" sends a form that answers with a file: the page stays, the second export must still go.
{
  const { browser, page } = await open();
  await login(page);
  await page.goto(`${BASE}/ar/136/fieldsToBeExported/SalesGathering/sales_gathering`);
  await page.locator('input[type=checkbox][name="fields[]"]:not([disabled])').evaluateAll((els) => els.slice(0, 3).forEach((e) => { e.checked = true; }));
  const submit = page.locator('form[action*="fieldsToBeExportedSave"] button[type=submit], form[action*="fieldsToBeExportedSave"] input[type=submit]').first();
  const files = [];
  for (let i = 0; i < 2; i++) {
    const [download] = await Promise.all([page.waitForEvent('download', { timeout: 30000 }).catch(() => null), submit.click()]);
    files.push(download ? download.suggestedFilename() : null);
    await page.waitForTimeout(1000);
  }
  await shot(page, 'export-twice');
  check('export twice: two files', files.every(Boolean), JSON.stringify(files));
  await browser.close();
}

// 2. A lookup sent with POST twice at the same time (zones search) reaches the server twice.
{
  const { browser, page } = await open();
  await login(page);
  await page.goto(`${BASE}/ar/136/letter-of-guarantee-issuance`);
  const seen = countRequests(page, '/get/ZoneZonesData/');
  await page.evaluate(async () => {
    const url = window.location.pathname.replace(/letter-of-guarantee-issuance.*/, 'get/ZoneZonesData/');
    const call = () => $.ajax({ url, type: 'POST', data: { main_data: ['x'], type: 'zone' } }).catch(() => null);
    await Promise.all([call(), call()]);
  });
  check('zones lookup twice: both sent', seen.n === 2, `sent=${seen.n}`);
  await browser.close();
}

// 3. Cancel one LG, press Back, cancel another LG from the page Back showed.
{
  const company = 92, first = 126, second = 127;
  const lgType = one(`select lg_type from letter_of_guarantee_issuances where id=${first}`);
  const { browser, page } = await open();
  await login(page);
  const list = `${BASE}/ar/${company}/letter-of-guarantee-issuance`;
  const cancel = async (id) => {
    await page.locator(`a[href="#${lgType}"]`).first().click().catch(() => {});
    await page.locator(`a[data-target="#cancel-deposit-modal-${id}"]`).click();
    const confirm = page.locator(`#cancel-deposit-modal-${id} button[type=submit]`);
    await confirm.waitFor({ state: 'visible' });
    await Promise.all([page.waitForNavigation(), confirm.click()]);
  };
  await page.goto(list);
  await cancel(first);
  await page.goBack();
  const seen = countRequests(page, `/cancel/${second}/`);
  await cancel(second);
  check('Back then cancel another LG: the request is sent', seen.n === 1, `sent=${seen.n}`);
  check('Back then cancel another LG: both cancelled', one(`select count(*) from letter_of_guarantee_issuances where id in (${first},${second}) and status='cancelled'`) === '2');
  await browser.close();
}

// 4. Phone: the cancel modal and the refusal message on a 390px screen.
{
  const company = 92, lgId = 131;
  const lgType = one(`select lg_type from letter_of_guarantee_issuances where id=${lgId}`);
  const { browser, context, page: a } = await open({ width: 390, height: 844 });
  await login(a);
  const b = await context.newPage();
  for (const p of [a, b]) {
    await p.goto(`${BASE}/ar/${company}/letter-of-guarantee-issuance`);
    await p.locator(`a[href="#${lgType}"]`).first().click().catch(() => {});
    await p.locator(`a[data-target="#cancel-deposit-modal-${lgId}"]`).click();
    await p.locator(`#cancel-deposit-modal-${lgId} button[type=submit]`).waitFor({ state: 'visible' });
  }
  await shot(a, 'phone-1-cancel-modal');
  await Promise.all([a.waitForNavigation(), a.locator(`#cancel-deposit-modal-${lgId} button[type=submit]`).click()]);
  await Promise.all([b.waitForNavigation(), b.locator(`#cancel-deposit-modal-${lgId} button[type=submit]`).click()]);
  await b.locator('.swal2-popup').waitFor({ state: 'visible' });
  await shot(b, 'phone-2-refused');
  check('phone: tab B refused', (await b.locator('.swal2-popup').innerText()).includes('تم إلغاء خطاب الضمان هذا بالفعل'));
  await browser.close();
}
