const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {execFileSync} = require('node:child_process');
const {pathToFileURL} = require('node:url');
const {chromium} = require('playwright');
const root = path.resolve(__dirname, '..');
const origin = 'http://options.test';
const php = process.env.PHP_BINARY || '/Applications/XAMPP/xamppfiles/bin/php';
const output = process.env.OPTION_TEST_OUTPUT || '/private/tmp';

(async () => {
  const browser = await chromium.launch({executablePath: process.env.CHROME_PATH || '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome', headless: true});
  try {
    const page = await browser.newPage({viewport: {width: 1280, height: 1000}});
    page.setDefaultTimeout(10000);
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    const tier = (id, price) => ({price_id: id, price, min_quantity: 1, max_quantity: null});
    const row = (id, name, type, mode, prices = [], children = false) => ({variation: {
      variation_id: id, name, type_id: type, price_display_mode: mode, has_children: Number(children)
    }, prices, images: [], items: []});
    const rows = {
      1: row(1, 'Default', 0, 'prices', [], true),
      2: row(2, 'Ribbed Polyester', 10, 'prices', [tier(2, 6.05)], true),
      3: row(3, 'Recycled Polyester', 10, 'prices', [tier(3, 6.05)], true),
      4: row(4, 'Safety Break removal', 20, 'variation', [tier(4, -.04)]),
      5: row(5, 'Safety Break (included)', 20, 'variation', [tier(5, 0)]),
      6: row(6, 'Standard colour', 30, 'one_off', [tier(6, 0)]),
      7: row(7, 'Pantone matching (Ribbed)', 30, 'one_off', [tier(7, 20)]),
      8: row(8, 'Standard recycled colour', 30, 'one_off', [tier(8, 0)]),
      9: row(9, 'Pantone matching (Recycled)', 30, 'one_off', [tier(9, 20)])
    };
    const parent = {2: 1, 3: 1, 4: 2, 5: 2, 6: 2, 7: 2, 8: 3, 9: 3};
    const catalog = {
      variations: Object.values(rows).map(r => ({id: r.variation.variation_id, parentId: parent[r.variation.variation_id] || 0, name: r.variation.name, mode: r.variation.price_display_mode, options: []})),
      prices: Object.values(rows).flatMap(r => r.prices.map(p => ({id: p.price_id, variationId: r.variation.variation_id, price: p.price, min: p.min_quantity, max: p.max_quantity, options: []})))
    };
    const html = Object.fromEntries(['preview_product_customers', 'preview_porduct', 'prices'].map(view => [view,
      execFileSync(php, [path.join(root, `view/${view}/${view === 'prices' ? 'prices/prices' : 'preview_porduct/preview'}.php`)], {cwd: path.join(root, 'view', view), encoding: 'utf8'})
    ]));
    const fields = {id:'ID',min_quantity:'Minimum quantity',max_quantity:'Maximum quantity',price:'Price',delivery_time_days:'Days',delivery_price:'Surcharge',delivery_price_type:'Surcharge type'};
    let savedDraft;
    const priceSnapshot = {kind:'prices',rows:[{key:'r:4',id:'4',min_quantity:'1',max_quantity:'',price:'0.00',delivery_time_days:'',delivery_price:'',delivery_price_type:'percentage'}],mode:'prices',version:'fixture',fields,types:[],variations:[],product:{sku:'TEST',name:'Lanyard'},selected:{id:4,sku:'REMOVAL',name:'Safety Break removal'}};
    await page.route('**/*', async route => {
      const url = new URL(route.request().url());
      if (url.origin !== origin) return route.abort();
      const reply = data => route.fulfill({contentType:'application/json',body:JSON.stringify(data)});
      const view = Object.keys(html).find(view => url.pathname === `/view/${view}/index.php`);
      if (view) return route.fulfill({contentType:'text/html',body:`<!doctype html><html lang="en"><head><meta charset="UTF-8"></head><body>${html[view]}</body></html>`});
      if (url.pathname.endsWith('/security/csrf.php')) return reply({token:'a'.repeat(64)});
      if (url.pathname.endsWith('/products/price.php')) return reply({success:true,price_display_mode:'prices',prices:[{price_id:4,min_quantity:1,max_quantity:null,price:0}]});
      if (url.pathname.endsWith('/products/variations.php')) return reply({success:true,variations:[]});
      if (url.pathname.endsWith('/products/supplier_sheet.php')) {
        const data = route.request().postDataJSON();
        if (data.action === 'load') return reply({snapshot:priceSnapshot});
        if (data.action === 'validate') { savedDraft = data.draft; return reply({issues:[]}); }
        throw Error(`Unexpected sheet action: ${data.action}`);
      }
      if (url.pathname.endsWith('/order/product.php')) {
        const data = route.request().postDataJSON();
        if (['get_customer_preview','get_supplier_preview'].includes(data.action)) return reply({success:true,root_variation_id:1,delivery_catalog:catalog,product:{sku:'TEST',name:'Lanyard',supplier_name:'Test supplier'},readiness:{checks:[],ready:true}});
        if (['get_customer_variation_children','get_supplier_variation_children'].includes(data.action)) return reply({success:true,current:rows[data.variation_id],children:Object.keys(parent).filter(id=>parent[id]===Number(data.variation_id)).map(id=>rows[id]),types:[{type_id:10,type_name:'Material'},{type_id:20,type_name:'Safety Break'},{type_id:30,type_name:'Colour matching'}]});
        throw Error(`Unexpected preview action: ${data.action}`);
      }
      const file = path.join(root,url.pathname);
      if (!fs.existsSync(file)) return route.fulfill({status:404,body:''});
      return route.fulfill({contentType:file.endsWith('.css')?'text/css':file.endsWith('.ttf')?'font/ttf':file.endsWith('.png')?'image/png':'text/javascript',body:fs.readFileSync(file)});
    });
    const select = async id => {
      const option = page.locator(`.var-option[data-variation-id="${id}"]`);
      const group = option.locator('xpath=ancestor::section[contains(@class,"wrap-variations")]');
      if (!(await group.getAttribute('class')).includes('is-open')) await group.locator('.var-collapse-header').click();
      await option.click();
    };
    const total = async expected => page.waitForFunction(value => document.querySelector('#bb_total').textContent===value, expected);
    for (const view of ['preview_product_customers','preview_porduct']) {
      await page.goto(`${origin}/view/${view}/index.php?sku=TEST`);
      await page.locator('#preview_content').waitFor({state:'visible'});
      await page.locator('#quantity_input').fill('100');
      await total('£605.00');
      assert(await page.locator('[data-variation-id="5"]').getAttribute('class').then(value=>value.includes('is-selected')), 'Included Safety Break should be the default, even if removal appears first');
      assert.equal(await page.locator('[data-variation-id="9"]').count(),0,'Other material Pantone should be hidden');
      await select(7);
      await total('£625.00');
      assert.equal(await page.locator('#bb_unit').textContent(),'£6.05','Pantone replaced the base price');
      assert.equal(await page.locator('#bb_extra_unit').textContent(),'£20.00');
      assert.equal(await page.locator('#bb_extra_quantity').textContent(),'1 design');
      await select(4);
      await total('£621.00');
      assert.equal(await page.locator('#bb_extra_total').textContent(),'£16.00');
      assert.match(await page.locator('[data-variation-id="4"]').innerText(),/−£0.04 each/);
      assert.match(await page.locator('[data-variation-id="7"]').innerText(),/£20.00 per design/);
      await page.locator('#quantity_input').fill('200');
      await total('£1222.00');
      if (view==='preview_product_customers') {
        await page.locator('#quantity_input').fill('100');
        await total('£621.00');
        await page.screenshot({path:path.join(output,'dot63-option-pricing.png'),fullPage:true});
        const pending=page.waitForEvent('download');
        await page.locator('#download_estimate_pdf').click();
        const download=await pending;
        const filename=path.join(output,'dot63-option-pricing.pdf');await download.saveAs(filename);
        const {getDocument}=await import(pathToFileURL(require.resolve('pdfjs-dist/legacy/build/pdf.mjs')).href);
        const pdf=await getDocument({data:new Uint8Array(fs.readFileSync(filename)),useSystemFonts:true}).promise;
        let text='';for(let i=1;i<=pdf.numPages;i++)text+=(await (await pdf.getPage(i)).getTextContent()).items.map(item=>item.str).join(' ');
        for(const value of ['£621.00','£20.00','per design','−£0.04'])assert(text.includes(value),`PDF missing ${value}`);
        await pdf.destroy();
      }
      await select(3);
      assert.equal(await page.locator('[data-variation-id="7"]').count(),0,'Previous material Pantone remained visible');
      await total(view==='preview_product_customers'?'£605.00':'£1210.00');
      await select(9);
      await total(view==='preview_product_customers'?'£625.00':'£1230.00');
    }
    console.log('PASS customer/supplier defaults, material-scoped Pantone, signed extras, 100/200-unit totals and PDF.');

    await page.goto(`${origin}/view/prices/index.php?sku=TEST&sku_variation=REMOVAL`);
    await page.locator('#supplier-excel-tab').click();
    await page.locator('[data-price-type]').selectOption('variation');
    const amount=page.locator('[data-field="price"]');await amount.fill('-0.04');await amount.press('Tab');
    await page.waitForFunction(()=>document.querySelector('.sheet-status').textContent.includes('Pending'));
    await page.locator('#supplier-current-tab').click();
    assert.equal(await page.locator('.price-input').inputValue(),'-0.04');
    assert.equal(await page.locator('.price-input').getAttribute('min'),'-999999.99');
    await page.locator('.cp-radio-card').filter({has:page.locator('input[value="one_off"]')}).click();
    await page.locator('#supplier-excel-tab').click();
    assert.equal(await page.locator('[data-price-type]').inputValue(),'one_off');
    await page.locator('[data-action="validate"]').click();
    assert.equal(savedDraft.mode,'one_off');assert.equal(savedDraft.rows[0].price,'-0.04');
    assert.deepEqual(errors,[]);
    console.log('PASS shared supplier form/Excel draft, editable negative price and per-design type.');
  } finally { await browser.close(); }
})().catch(error=>{console.error(error);process.exitCode=1;});
