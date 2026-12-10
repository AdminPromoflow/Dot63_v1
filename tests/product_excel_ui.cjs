const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const root = path.resolve(__dirname, '..');
const window = {};
vm.runInNewContext(fs.readFileSync(path.join(root, 'view/product_excel/product_excel.js'), 'utf8'), {
  window, document: {getElementById: () => null}, crypto: globalThis.crypto,
});
const {buildLayout, mergeImported} = window.ProductExcelHelpers;
const draft = {product:{name:'Product'},version:'original',variations:[
  {key:'r:1',id:'1',name:'Default',parent_key:'',position:'0',_is_default:true},
  {key:'r:2',id:'2',name:'Polyester',parent_key:'r:1',position:'0',type_id:'1'},
  {key:'r:3',id:'3',name:'20 mm',parent_key:'r:2',position:'1',type_id:'2'},
  {key:'r:4',id:'4',name:'25 mm',parent_key:'r:2',position:'0',type_id:'2'},
],items:Array.from({length:7},(_,i)=>({key:`r:${i+1}`,variation_key:'r:3',name:`Item ${i}`,description:'Description'})),images:[{key:'r:1',variation_key:'r:3',link:'https://example.test/a.png'}],quantities:[{key:'r:1',variation_key:'r:3',price:'2'}],promotions:[]};
const types=[{type_id:1,type_name:'Material'},{type_id:2,type_name:'Width'}];
let layout=buildLayout(draft,types);
assert.deepEqual(Array.from(layout.slots,s=>s.label),['Default','Material','Width']);
assert.deepEqual(Array.from(layout.blocks,b=>b.variation.key),['r:4','r:3']);
assert.equal(layout.blocks[1].height,8,'Seven items plus add row remain visible');
assert.equal(layout.blocks[1].lists.images.length,1,'Lists must not form a cartesian product');
layout=buildLayout(draft,types,{collapsed:new Set(['r:2'])});
assert.equal(layout.blocks.length,1);assert.equal(layout.blocks[0].variation.key,'r:2');
layout=buildLayout(draft,types,{hidden:new Set(['items','images','quantities','promotions'])});
assert.equal(layout.blocks.length,4);assert(layout.blocks.every(b=>b.height===1));
layout=buildLayout(draft,types,{filters:{'2:2':'r:3'}});assert.equal(layout.blocks.length,1);
layout=buildLayout(draft,types,{query:'Description',collapsed:new Set(['r:1'])});assert.equal(layout.blocks.length,1,'Search reveals matches beneath collapsed parents');
const base=structuredClone(draft),local=structuredClone(draft),incoming=structuredClone(draft);
local.items[0].description='Local';incoming.items[0].description='File';local.product.name='Local product';
let merged=mergeImported(local,base,incoming);
assert.equal(merged.issues.length,1);assert.equal(merged.issues[0].current,'Local');assert.equal(merged.draft.product.name,'Local product');
incoming.items=incoming.items.slice(1);merged=mergeImported(local,base,incoming);assert.equal(merged.issues[0].code,'deleted_conflict');
console.log('PASS hierarchy/type headings, sibling order, independent lists, filtering/collapse and local import conflict preservation.');

if (!process.argv[2]) process.exit(0);
const {chromium} = require('playwright');
(async()=>{
  const browser=await chromium.launch({executablePath:process.env.CHROME_PATH||'/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',headless:true});
  try {
    const page=await browser.newPage({viewport:{width:1600,height:1100}});
    const errors=[];page.on('pageerror',e=>errors.push(e.message));
    const origin=new URL(process.argv[2]).origin;
    await page.route('**/*',route=>new URL(route.request().url()).origin===origin?route.continue():route.abort());
    await page.goto(process.argv[2]);
    await page.waitForFunction(()=>window.productExcel?.draft&&!window.productExcel.busy);
    assert.equal(await page.locator('.cp-tab.active').innerText(),'Excel');
    assert.equal(await page.locator('.px-hierarchy-label').filter({hasText:/^Default$/}).count(),1,'Default repeated in grid');
    assert.equal(await page.locator('.px-hierarchy-label').filter({hasText:/^Dye sub polyester$/}).count(),1,'Material repeated in grid');
    assert.match(await page.locator('.px-field-head').innerText(),/Material.*Width.*Clips/s);
    const description=page.locator('[data-entity="items"][data-key="r:2"][data-field="description"]');
    const beforeDescription=await description.inputValue(),editedDescription='Browser item '+Date.now();
    await description.fill(editedDescription);await description.press('Tab');
    assert.equal(await page.evaluate(()=>productExcel.draft.items.find(r=>r.key==='r:2').description),editedDescription);
    await page.locator('[data-action=undo]').click();assert.equal(await description.inputValue(),beforeDescription);
    await page.locator('[data-action=redo]').click();assert.equal(await description.inputValue(),editedDescription);
    await page.locator('[data-action=only-variations]').click();assert.equal(await page.locator('.px-grid [data-entity=items]').count(),0);
    await page.locator('[data-action=show-all]').click();assert(await description.isVisible());
    await page.locator('[data-action=collapse-all]').click();assert.equal(await page.locator('[data-block="r:3"]').count(),0);
    await page.locator('[data-action=expand-all]').click();assert(await description.isVisible());
    await page.locator('[data-action=filters]').click();await page.locator('[data-filter-slot="2:2"]').selectOption('r:3');
    assert(await page.locator('[data-block="r:3"]').count()>0);assert.equal(await page.locator('[data-block="r:4"]').count(),0);
    await page.locator('[data-action=clear-filters]').click();
    await page.locator('.px-hierarchy-label[data-key="r:5"]').click();
    const parents=await page.locator('[data-var=parent_key] option').evaluateAll(els=>els.map(el=>el.value));assert(!parents.includes('r:5'),'Self offered as parent');
    await page.locator('[data-var=parent_key]').selectOption('r:3');await page.locator('[data-action=variation-apply]').click();
    assert.equal(await page.evaluate(()=>productExcel.draft.variations.find(v=>v.key==='r:5').parent_key),'r:3');
    await page.locator('[data-action=save]').click();await page.waitForFunction(()=>!productExcel.busy);
    assert.match(await page.locator('.px-notice').innerText(),/saved/i);assert.equal(await page.evaluate(()=>productExcel.dirty()),false);
    const qty=page.locator('[data-entity=quantities][data-key="r:1"][data-field=max_quantity]');
    await qty.fill('1');await qty.press('Tab');await page.locator('[data-action=save]').click();await page.waitForFunction(()=>!productExcel.busy);
    assert(await page.locator('.px-errors').isVisible());assert.equal(await qty.inputValue(),'1','Invalid draft erased');
    await qty.fill('49');await qty.press('Tab');await page.locator('[data-action=save]').click();await page.waitForFunction(()=>!productExcel.busy);
    assert.equal(await page.evaluate(()=>productExcel.dirty()),false);
    const downloadEvent=page.waitForEvent('download');await page.locator('[data-action=export]').click();const download=await downloadEvent;
    const file='/private/tmp/product-excel-browser.xlsx';await download.saveAs(file);await page.waitForFunction(()=>!productExcel.busy);
    await page.locator('[data-workbook]').setInputFiles(file);await page.waitForFunction(()=>!productExcel.busy&&document.querySelector('.px-notice').textContent.includes('imported'));
    assert.equal(await page.locator('.px-errors li').count(),0,'Unchanged browser round trip caused conflicts');
    await page.locator('[data-action=undo]').click();assert.equal(await page.evaluate(()=>productExcel.dirty()),false,'Undo import did not restore baseline');
    await page.locator('[data-action=filters]').click();
    await page.evaluate(()=>{productExcel.scroll.scrollTop=0;productExcel.scroll.scrollLeft=0;window.scrollTo(0,0);});
    await page.screenshot({path:'/private/tmp/product-excel-desktop.png',fullPage:true});
    await page.setViewportSize({width:390,height:844});
    assert(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+2),'Page overflows mobile viewport instead of scrolling the worksheet');
    await page.screenshot({path:'/private/tmp/product-excel-mobile.png',fullPage:true});
    assert.deepEqual(errors,[],'Uncaught browser errors');
    console.log('PASS real browser edit/save, undo/redo, filters, section/tree collapse, reparenting, validation draft retention, XLSX download/import and responsive layout.');
  } finally {await browser.close();}
})().catch(e=>{console.error(e);process.exitCode=1;});
