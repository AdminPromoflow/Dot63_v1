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
    const rows = page.locator('#orders-rows > details');
    const order = page.locator('[data-order="12"]');
    const jobs = page.locator('#order-detail .proof-job > summary');
    const delivery = page.locator('#order-detail .proof-content > .proof-delivery:last-child > summary');
    const selectStage = async (stage, count) => {
      await page.getByRole('tab', {name:stage, exact:true}).click();
      await page.getByText(count + (count === 1 ? ' order' : ' orders'), {exact:true}).waitFor();
      assert.equal(await rows.count(), count);
    };
    await order.waitFor();
    assert.equal(await page.getByRole('tab').count(),5);
    assert.equal(await rows.count(),5);
    assert.equal(await page.locator('[aria-pressed="true"] .stat-num').textContent(),'5');
    assert.equal(await page.locator('.ds-orders select').count(),0);
    assert.match(await rows.first().innerText(), /£35\.00/);
    await fits('.ds-orders');
    await shot('orders-list');
    for (const [stage,count] of [['In Production',3],['Shipped',2],['Delivered',1],['Returns',1],['Pending Proof',5]]) {
      await selectStage(stage,count);
      await rows.first().locator('summary').first().click();
      await delivery.waitFor();
      await delivery.click();
      await page.locator('.delivery-job').first().waitFor();
      assert.match(await page.locator('.delivery-info').innerText(), /12 Test Road/);
      assert.doesNotMatch(await page.locator('#order-detail').innerText(), /Private item/);
    }
    await page.locator('[data-filter="all"]').click();
    await page.getByText('12 orders', {exact:true}).waitFor();
    assert.equal(await rows.count(),10);
    await page.locator('#orders-next').click();
    await page.locator('[data-order="1"]').waitFor();
    assert.equal(await rows.count(), 2);
    await page.locator('#orders-previous').click();
    await order.waitFor();
    await page.locator('#orders-search').fill('BAND-02');
    await page.getByText('1 order', {exact: true}).waitFor();
    assert.equal(await rows.count(), 1);
    assert.match(await rows.first().innerText(), /Woven wristband/);
    await order.click();
    await delivery.waitFor();
    assert.equal(await jobs.count(),2);
    await jobs.first().click();
    await page.locator('input[data-job="12"]:checked').waitFor();
    assert.match(await page.locator('.proof-body').innerText(),/15 mm · Navy/);
    assert(await page.locator('#order-save').isDisabled());
    await page.locator('[data-job="12"][value="shipped"] + span').click();
    await jobs.last().click();
    await page.getByText('No artwork supplied').first().waitFor();
    await page.locator('[data-job="20"][value="delivered"] + span').click();
    await page.locator('#order-detail').scrollIntoViewIfNeeded();
    await shot('orders-detail');
    await page.locator('#order-save').click();
    await page.locator('#orders-feedback').waitFor();
    const summaryStatus = rows.first().locator('.ds-order-status');
    await summaryStatus.getByText('Shipped', {exact:true}).waitFor();
    await summaryStatus.getByText('Delivered', {exact:true}).waitFor();
    await page.reload();
    await order.click();
    await jobs.first().click();
    assert.equal(await page.locator('input[data-job="12"]:checked').inputValue(), 'shipped');
    await page.keyboard.press('Escape');
    await selectStage('Pending Proof',4);
    await page.locator('[data-filter="unpaid"]').click();
    await page.locator('[data-order="11"]').click();
    await page.locator('.ds-notice').waitFor();
    await jobs.first().click();
    await page.locator('.proof-body').waitFor();
    assert.equal(await page.locator('#order-detail input, #order-detail a, .proof-artwork, .proof-delivery').count(), 0);
    assert(await page.locator('#order-save').isHidden());
    await page.keyboard.press('Escape');
    await page.locator('#orders-search').fill('missing');
    await page.getByText('No matching orders').waitFor();
    await page.getByText('Clear filters').click();
    await order.waitFor();
    for (const width of [1130, 780, 390, 320]) {
      await page.setViewportSize({width, height: 844});
      await fits('.ds-orders');
      await fits('body');
      if (width === 390) {
        await page.locator('.ds-grid').evaluate(el => el.scrollIntoView({block:'center'}));
        await shot('orders-mobile');
      }
      await order.click();
      await jobs.last().click();
      await page.locator('input[data-job="20"]:checked').waitFor();
      await delivery.click();
      await page.locator('.delivery-job').first().waitFor();
      await fits('#order-detail');
      await fits('.proof-body');
      await fits('.delivery-info');
      if (width === 390) await shot('orders-mobile-detail');
      await order.click();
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
