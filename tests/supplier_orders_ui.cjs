// Run via php tests/supplier_orders_integration.php --browser.
const assert = require('node:assert/strict');
const { chromium } = require('playwright');
const [, , origin, session, emptySession] = process.argv;

(async () => {
  assert.match(origin, /^http:\/\/127\.0\.0\.1:\d+$/);
  const browser = await chromium.launch({
    executablePath: process.env.CHROME_PATH || (process.platform === 'darwin' ? '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome' : undefined),
    headless: true
  });
  try {
    const page = await browser.newPage({ viewport: {width: 1360, height: 960}, reducedMotion: 'reduce' });
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    page.setDefaultTimeout(5000);
    await page.route('**/*', route => new URL(route.request().url()).origin === origin ? route.continue() : route.abort());
    const dashboard = origin + '/view/dashboard_supplier/index.php';
    const show = async value => {
      await page.context().addCookies([{name: 'PHPSESSID', value, url: origin}]);
      await page.goto(dashboard);
    };
    const shot = async name => {
      if (process.env.ORDER_SCREENSHOTS) await page.screenshot({path: process.env.ORDER_SCREENSHOTS + '/' + name + '.png'});
    };
    const fits = async selector => {
      assert(await page.locator(selector).evaluate(el => el.scrollWidth <= el.clientWidth + 1), selector + ' overflows');
    };

    await show(session);
    const rows = page.locator('#orders-rows tr');
    const manage = page.getByRole('button', {name: 'Manage order #12', exact: true});
    await manage.waitFor();
    assert.equal(await rows.count(), 10);
    assert.match(await rows.first().innerText(), /£35\.00/);
    assert.equal(await page.locator('[data-filter="all"] .stat-num').textContent(), '12');
    await fits('.ds-orders');
    await shot('orders-list');
    await page.locator('#orders-next').click();
    await page.locator('[data-order="1"]').waitFor();
    assert.equal(await rows.count(), 2);
    await page.locator('#orders-previous').click();
    await manage.waitFor();
    await page.locator('#orders-search').fill('BAND-02');
    await page.getByText('1 order', {exact: true}).waitFor();
    assert.equal(await rows.count(), 1);
    assert.match(await rows.first().innerText(), /Woven wristband/);
    await manage.click();
    await page.locator('select[data-job="12"]').waitFor();
    assert.equal(await page.locator('.ds-job').count(), 2);
    assert.match(await page.locator('#order-dialog').innerText(), /12 Test Road/);
    assert.equal(await page.getByText('Download artwork PDF').getAttribute('href'), '../../controller/uploads/job-artworks/12/design.pdf');
    assert(await page.locator('#order-save').isDisabled());
    await shot('orders-detail');
    await page.locator('[data-job="12"]').selectOption('shipped');
    await page.locator('[data-job="20"]').selectOption('delivered');
    await page.locator('#order-save').click();
    await page.locator('#orders-feedback').waitFor();
    await rows.first().getByText('Shipped').waitFor();
    await rows.first().getByText('Delivered').waitFor();
    await page.reload();
    await manage.click();
    assert.equal(await page.locator('select[data-job="12"]').inputValue(), 'shipped');
    await page.keyboard.press('Escape');
    await page.locator('[data-filter="pending_proof"]').click();
    await page.getByText('2 orders', {exact: true}).waitFor();
    assert.equal(await rows.count(), 2);
    await page.locator('#orders-filter').selectOption('unpaid');
    await page.locator('[data-order="11"]').click();
    await page.locator('.ds-notice').waitFor();
    assert.equal(await page.locator('#order-detail select, #order-detail a').count(), 0);
    assert(await page.locator('#order-save').isHidden());
    await page.keyboard.press('Escape');
    await page.locator('#orders-search').fill('missing');
    await page.getByText('No matching orders').waitFor();
    await page.getByText('Clear filters').click();
    await manage.waitFor();
    for (const width of [1130, 780, 390, 320]) {
      await page.setViewportSize({width, height: 844});
      await fits('.ds-orders');
      await fits('body');
      if (width === 390) {
        await page.locator('.ds-orders').evaluate(el => el.scrollIntoView());
        await shot('orders-mobile');
      }
      await manage.click();
      await page.locator('select[data-job="12"]').waitFor();
      await fits('#order-detail');
      await fits('#order-dialog');
      if (width === 390) await shot('orders-mobile-detail');
      await page.keyboard.press('Escape');
    }
    await page.setViewportSize({width: 1360, height: 900});
    await show(emptySession);
    await page.getByText('No orders yet').waitFor();
    await shot('orders-empty');
    await page.route('**/order/supplier.php', route => route.fulfill({status: 503, json: {success:false, error:'Unavailable'}}), {times:1});
    await page.locator('#orders-refresh').click();
    await page.getByText('Try again').click();
    await page.getByText('No orders yet').waitFor();
    assert.deepEqual(errors, []);
    console.log('PASS desktop, mobile, pagination, filters, order details, saved statuses, unpaid, empty and retry states.');
  } finally {
    await browser.close();
  }
})().catch(error => {console.error(error); process.exitCode = 1;});
