const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {pathToFileURL} = require('node:url');
const {execFileSync} = require('node:child_process');
const {chromium} = require('playwright');
const root = path.resolve(__dirname, '..');
const origin = 'http://estimate.test';
const output = process.env.ESTIMATE_TEST_OUTPUT || '/private/tmp';
const file = name => path.join(output, `dot63-estimate-${name}`);

(async () => {
  const {getDocument} = await import(pathToFileURL(require.resolve('pdfjs-dist/legacy/build/pdf.mjs')).href);
  const readPdf = async filename => {
    const pdf = await getDocument({data: new Uint8Array(fs.readFileSync(filename)), useSystemFonts: true}).promise;
    const text = [], pageSizes = [], clippedText = [];
    for (let page = 1; page <= pdf.numPages; page++) {
      const pdfPage = await pdf.getPage(page);
      const {width, height} = pdfPage.getViewport({scale: 1});
      pageSizes.push({width, height});
      const {items} = await pdfPage.getTextContent();
      text.push(items.map(item => item.str).join(' '));
      for (const item of items) {
        if (!item.str.trim()) continue;
        const x = item.transform[4], y = item.transform[5];
        if (x < 12 || y < 12 || x + item.width > width - 12 || y + item.height > height - 12) clippedText.push(item.str);
      }
    }
    const result = {pages: pdf.numPages, text: text.join('\n'), pageSizes, clippedText};
    await pdf.destroy();
    return result;
  };
  const php = process.env.PHP_BINARY || '/Applications/XAMPP/xamppfiles/bin/php';
  const html = execFileSync(php, [path.join(root, 'view/preview_product_customers/preview_porduct/preview.php')], {cwd: root, encoding: 'utf8'});
  const browser = await chromium.launch({executablePath: process.env.CHROME_PATH || '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome', headless: true});
  try {
    const page = await browser.newPage({viewport: {width: 1280, height: 900}});
    page.setDefaultTimeout(10000);
    const errors = [], downloads = [], pdfRequests = [];
    let previewRequests = 0, rejectNextCatalog = false, catalogGate = null;
    page.on('pageerror', error => errors.push(error.message));
    page.on('download', download => downloads.push(download));
    const tier = (price_id, price, min_quantity = 10, max_quantity = null) => ({price_id, price, min_quantity, max_quantity});
    const row = (id, name, type, mode, prices = [], children = false) => ({variation: {
      variation_id: id, name, type_id: type, price_display_mode: mode, has_children: children ? 1 : 0
    }, prices, images: [], items: []});
    const rows = {
      1: row(1, 'Internal root', 0, 'prices', [tier(1, 2.5, 10, 99), tier(2, 2, 100)], true),
      2: row(2, 'Dye sublimation', 10, 'prices', [], true),
      3: row(3, 'Screen printing', 10, 'prices', [], true),
      4: row(4, 'Flat', 20, 'variation'),
      5: row(5, 'Rolled', 20, 'variation', [tier(5, 1.25)]),
      6: row(6, 'No eyelets', 30, 'variation'),
      7: row(7, 'Eyelets', 30, 'variation', [tier(7, .5)]),
      8: row(8, 'Découpe spéciale', 20, 'variation', [tier(8, 2, 150)])
    };
    const catalog = {
      variations: Object.values(rows).map(row => ({id: row.variation.variation_id, parentId: ({2: 1, 3: 1, 4: 2, 5: 2, 6: 2, 7: 2, 8: 3})[row.variation.variation_id] || 0, name: row.variation.name, mode: row.variation.price_display_mode,
        options: row.variation.variation_id === 1 ? [{days: 15, type: 'percentage', value: 0}, {days: 5, type: 'percentage', value: 10}] : []})),
      prices: Object.values(rows).flatMap(row => row.prices.map(price => ({id: price.price_id, variationId: row.variation.variation_id,
        min: price.min_quantity, max: price.max_quantity, price: price.price, options: []})))
    };
    let releaseGenerator;
    const generatorGate = new Promise(resolve => { releaseGenerator = resolve; });
    await page.route('**/*', async route => {
      const url = new URL(route.request().url());
      if (url.origin !== origin) return route.abort();
      const reply = data => route.fulfill({contentType: 'application/json', body: JSON.stringify(data)});
      if (url.pathname.endsWith('/preview_product_customers/index.php')) {
        return route.fulfill({contentType: 'text/html', body: `<!doctype html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head><body>${html}</body></html>`});
      }
      if (url.pathname.endsWith('/security/csrf.php')) return reply({token: 'a'.repeat(64)});
      if (url.pathname.endsWith('/order/product.php')) {
        const data = route.request().postDataJSON();
        if (data.action === 'get_customer_preview') {
          previewRequests++;
          if (rejectNextCatalog) {
            rejectNextCatalog = false;
            return route.fulfill({status: 404, contentType: 'application/json', body: JSON.stringify({success: false, error: 'This product is unavailable.'})});
          }
          if (catalogGate) await catalogGate;
          return reply({success: true, root_variation_id: 1, delivery_catalog: catalog,
            product: {sku: 'PDF-TEST', name: 'Bandera de exposición', supplier_name: 'Test supplier'}});
        }
        if (data.action === 'get_customer_variation_children') {
          const children = ({1: [2, 3], 2: [4, 5, 6, 7], 3: [8]})[data.variation_id] || [];
          return reply({success: true, current: rows[data.variation_id], children: children.map(id => rows[id]), types: [
            {type_id: 10, type_name: 'Print method'}, {type_id: 20, type_name: 'Finish'}, {type_id: 30, type_name: 'Accessories'}]});
        }
        throw Error(`Unexpected API request: ${data.action}`);
      }
      if (url.pathname.includes('/vendor/') || /\/(estimate_pdf|cost_catalog)\.js$/.test(url.pathname)) pdfRequests.push(url.pathname);
      if (url.pathname.endsWith('jspdf.umd.min.js')) await generatorGate;
      const asset = path.join(root, url.pathname);
      if (!fs.existsSync(asset)) return route.fulfill({status: 404, body: ''});
      const contentType = asset.endsWith('.css') ? 'text/css' : asset.endsWith('.ttf') ? 'font/ttf' : asset.endsWith('.png') ? 'image/png' : 'text/javascript';
      return route.fulfill({contentType, body: fs.readFileSync(asset)});
    });
    const select = async id => {
      const option = page.locator(`.var-option[data-variation-id="${id}"]`);
      const group = option.locator('xpath=ancestor::section[contains(@class,"wrap-variations")]');
      if (!(await group.getAttribute('class')).includes('is-open')) await group.locator('.var-collapse-header').click();
      await option.click();
    };
    const download = async name => {
      const pending = page.waitForEvent('download');
      await page.locator('#download_estimate_pdf').click();
      const result = await pending;
      assert.equal(result.suggestedFilename(), 'estimate-PDF-TEST.pdf');
      await result.saveAs(file(name));
      await page.waitForFunction(() => !document.getElementById('download_estimate_pdf').disabled);
      return readPdf(file(name));
    };
    await page.goto(`${origin}/view/preview_product_customers/index.php?sku=PDF-TEST`);
    await page.locator('#preview_content').waitFor({state: 'visible'});
    await select(5);
    await select(7);
    await page.locator('#quantity_input').fill('100');
    await page.locator('input[name="delivery_option"][value="5"]').check();
    assert.equal(await page.locator('#bb_total').textContent(), '£412.50');
    assert.deepEqual(pdfRequests, [], 'Changing options must not load the PDF exporter or its assets');
    assert.equal(previewRequests, 1, 'Changing options must not fetch the quantity-price catalog');
    assert.equal(downloads.length, 0, 'Changing options must never generate a download');

    const firstDownload = page.waitForEvent('download');
    await page.locator('#download_estimate_pdf').click();
    await page.waitForFunction(() => !!document.querySelector('script[src*="jspdf.umd"]'));
    assert(await page.locator('#download_estimate_pdf').isDisabled(), 'Repeated downloads must be blocked while generating');
    await select(4); // Change selection while the requested PDF is waiting for its library.
    releaseGenerator();
    const first = await firstDownload;
    await first.saveAs(file('selected.pdf'));
    await page.waitForFunction(() => !document.getElementById('download_estimate_pdf').disabled);
    const original = await readPdf(file('selected.pdf'));
    for (const text of ['Bandera de exposición', 'Dye sublimation', 'Rolled', 'Eyelets', '100 units', '£412.50', '5 working days']) {
      assert(original.text.includes(text), `Missing PDF text: ${text}`);
    }
    assert(!original.text.includes('Flat'), 'An option changed after clicking leaked into the snapshot');
    assert(!original.text.split('Cost summary')[0].includes('Internal root'), 'The internal root is not a customer option');
    await page.locator('input[name="delivery_option"][value="5"]').check();
    const latest = await download('latest.pdf');
    assert(latest.text.includes('Flat'));
    assert(!latest.text.includes('Rolled'));
    assert(latest.text.includes('£200.00') && latest.text.includes('£50.00') && latest.text.includes('£25.00') && latest.text.includes('£275.00'));
    assert.equal(downloads.length, 2);
    console.log('PASS: no automatic PDF work; click-time snapshot; fresh repeated download; options, quantity, extras and delivery totals.');

    await select(3);
    await page.waitForFunction(() => !!document.querySelector('.var-option[data-variation-id="8"].is-selected'));
    await page.locator('#download_estimate_pdf').click();
    await page.waitForFunction(() => document.getElementById('estimate_download_status').dataset.tone === 'error');
    assert.match(await page.locator('#estimate_download_status').innerText(), /no price for this quantity/);
    assert.equal(downloads.length, 2);
    await page.locator('#quantity_input').fill('150');
    await page.locator('input[name="delivery_option"][value="5"]').check();
    const switched = await download('changed-branch.pdf');
    assert(switched.text.includes('Découpe spéciale'));
    assert(!switched.text.includes('Dye sublimation') && !switched.text.includes('Eyelets'));
    assert(switched.text.includes('£660.00'));
    await page.locator('#quantity_input').fill('1');
    await page.locator('#download_estimate_pdf').click();
    assert.match(await page.locator('#estimate_download_status').innerText(), /quantity with an available price/);
    assert.equal(downloads.length, 3);
    console.log('PASS: branch changes discard prior options; unavailable quantities cannot produce misleading estimates.');

    // Exercise multi-page wrapping and font embedding with long customer-facing labels.
    const longPdf = await page.evaluate(async () => {
      const {createEstimatePdf} = await import('/view/preview_product_customers/estimate/estimate_pdf.js');
      const doc = await createEstimatePdf({product: {name: 'Bandera de exposición - configuración detallada', sku: 'LONG-PDF', supplier: 'Proveedor de impresión'},
        quantity: 100, basePrice: 2, baseTotal: 200, extrasPerUnit: 0, extrasTotal: 0, deliveryTotal: 0, total: 200,
        createdAt: new Date().toISOString(), delivery: null,
        options: Array.from({length: 65}, (_, index) => ({type: `Configuración ${index + 1}`, name: `Selección ${index + 1}: ` + 'Acabado especial con impresión y protección. '.repeat(index === 10 ? 90 : 3), extra: 0, total: 0}))});
      return Array.from(new Uint8Array(doc.output('arraybuffer')));
    });
    fs.writeFileSync(file('long.pdf'), Buffer.from(longPdf));
    const long = await readPdf(file('long.pdf'));
    assert(long.pages > 3 && long.text.includes('Selección 65:'));
    assert(long.text.includes('£200.00'));

    // Quantity prices cover all tiers of the click-time selection, even when
    // the current quantity is outside those ranges and the user changes branches.
    catalog.prices.find(price => price.id === 8).price = 2.75;
    catalog.prices.find(price => price.id === 8).max = 299;
    catalog.prices.find(price => price.id === 8).options = [{days: 7, type: 'amount', value: 6}];
    catalog.prices.push({id: 9, variationId: 8, min: 300, max: null, price: 2.25, options: []});
    const selection = () => page.evaluate(() => ({
      options: Array.from(document.querySelectorAll('.var-option.is-selected')).map(button => button.dataset.variationId),
      quantity: document.getElementById('quantity_input').value,
      total: document.getElementById('bb_total').textContent
    }));
    assert.equal((await selection()).quantity, '1');
    let releaseCatalog;
    catalogGate = new Promise(resolve => { releaseCatalog = resolve; });
    const allDownload = page.waitForEvent('download');
    const catalogRequest = page.waitForRequest(request => request.url().endsWith('/order/product.php') && request.postDataJSON()?.action === 'get_customer_preview');
    await page.locator('#download_all_costs_pdf').click();
    await catalogRequest;
    await select(2);
    await select(5);
    await select(7);
    const afterEdit = await selection();
    releaseCatalog();
    catalogGate = null;
    const all = await allDownload;
    assert.equal(all.suggestedFilename(), 'quantity-prices-PDF-TEST.pdf');
    await all.saveAs(file('quantity-prices.pdf'));
    await page.waitForFunction(() => !document.getElementById('download_all_costs_pdf').disabled);
    const quantityPrices = await readPdf(file('quantity-prices.pdf'));
    assert.equal(quantityPrices.pages, 1, 'The complete quantity table must fit on one sheet');
    assert.deepEqual(quantityPrices.clippedText, [], 'Quantity table text must stay inside the page margins');
    assert(Math.abs(quantityPrices.pageSizes[0].height - 841.89) < 1, 'Ordinary reports should retain A4 paper');
    for (const text of ['Selected quantity prices', 'Base product', 'Print method: Screen printing', 'Finish: Découpe spéciale',
      '10 - 99', '100+', '150 - 299', '300+', '£2.50', '£2.75', '£2.25']) {
      assert(quantityPrices.text.includes(text), `Missing selected quantity-price PDF text: ${text}`);
    }
    for (const text of ['Dye sublimation', 'Rolled', 'Flat', 'Eyelets', '£1.25', '£0.50', '£6.00', 'Delivery', 'working days', 'Estimated total (GBP)']) {
      assert(!quantityPrices.text.includes(text), `Unselected or non-quantity cost leaked into the PDF: ${text}`);
    }
    assert.deepEqual(await selection(), afterEdit, 'Quantity-price export changed the customer selection');
    assert.equal(previewRequests, 2);
    rejectNextCatalog = true;
    await page.locator('#download_all_costs_pdf').click();
    await page.waitForFunction(() => document.getElementById('estimate_download_status').dataset.tone === 'error');
    assert.match(await page.locator('#estimate_download_status').innerText(), /product is unavailable/);
    assert.equal(downloads.length, 4, 'A failed catalog fetch must not download an incomplete PDF');
    assert(await page.locator('#download_all_costs_pdf').isEnabled());
    assert(await page.locator('#download_estimate_pdf').isEnabled());
    const retry = page.waitForEvent('download');
    await page.locator('#download_all_costs_pdf').click();
    await (await retry).saveAs(file('quantity-prices-latest.pdf'));
    await page.waitForFunction(() => !document.getElementById('download_all_costs_pdf').disabled);
    assert.equal(downloads.length, 5);
    assert.deepEqual(await selection(), afterEdit);
    const currentPrices = await readPdf(file('quantity-prices-latest.pdf'));
    assert.equal(currentPrices.pages, 1);
    assert.deepEqual(currentPrices.clippedText, []);
    for (const text of ['Dye sublimation', 'Rolled', 'Eyelets', '£1.25', '£0.50']) assert(currentPrices.text.includes(text));
    for (const text of ['Screen printing', 'Découpe spéciale', 'Flat', 'working days']) assert(!currentPrices.text.includes(text));
    console.log('PASS: quantity-price PDF includes every tier of the click-time selection; excludes other branches and delivery; retries use the latest selection without modifying it.');
    const densePdf = await page.evaluate(async () => {
      const {createCostCatalogPdf} = await import('/view/preview_product_customers/estimate/estimate_pdf.js');
      const doc = await createCostCatalogPdf({product: {name: 'Selected configurations with extended quantity pricing', sku: 'DENSE-TEST', supplier: 'Print supplier'},
        createdAt: new Date().toISOString(), priceCount: 40,
        entries: Array.from({length: 10}, (_, index) => ({
          id: index + 1, name: `Selected option ${index + 1}: Découpe spéciale with a long description that must remain readable inside the table`,
          mode: index ? 'variation' : 'prices',
          prices: Array.from({length: 4}, (_, tier) => ({id: index * 4 + tier, min: tier * 100 + 10, max: tier === 3 ? null : (tier + 1) * 100 + 9,
            price: index * 10 + tier + .99, configured: true}))
        }))});
      return Array.from(new Uint8Array(doc.output('arraybuffer')));
    });
    fs.writeFileSync(file('quantity-prices-dense.pdf'), Buffer.from(densePdf));
    const dense = await readPdf(file('quantity-prices-dense.pdf'));
    assert.equal(dense.pages, 1, 'A dense table must stay on a single sheet');
    assert.deepEqual(dense.clippedText, [], 'Dense table labels and prices must not be cropped');
    for (let index = 1; index <= 10; index++) assert(dense.text.includes(`Selected option ${index}:`));
    for (let index = 0; index < 10; index++) {
      for (let tier = 0; tier < 4; tier++) assert(dense.text.includes(`£${(index * 10 + tier + .99).toFixed(2)}`));
    }
    assert.equal((dense.text.replace(/\s+/g, ' ').match(/Selected option Quantity range Unit price \(GBP\)/g) || []).length, 1, 'Use a single table header');
    console.log('PASS: one-sheet quantity tables, every row retained, long labels wrapped and no text outside page margins.');
    await page.locator('#quantity_input').fill('150');
    await page.locator('.estimate-download').screenshot({path: file('desktop.png')});
    await page.setViewportSize({width: 390, height: 844});
    assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
    await page.locator('.estimate-download').screenshot({path: file('mobile.png')});
    assert.deepEqual(errors, []);
    console.log(`PASS: accented text and pound signs; ${long.pages}-page document; desktop/mobile layout; no browser errors.`);
  } finally {
    await browser.close();
  }
})().catch(error => {console.error(error); process.exitCode = 1;});
