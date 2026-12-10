import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';
import {variationExtras} from '../view/global/delivery_options/common_delivery.js';
import {calculateEstimate} from '../view/preview_product_customers/estimate/estimate.js';
import {buildCostCatalog} from '../view/preview_product_customers/estimate/cost_catalog.js';

const catalog = {
  variations: [{id:1,mode:'prices',name:'Lanyard',options:[]},{id:2,mode:'variation',name:'Safety Break removal',options:[]},{id:3,mode:'one_off',name:'Pantone',options:[]}],
  prices: [{id:1,variationId:1,min:1,max:null,price:6.05},{id:2,variationId:2,min:1,max:200,price:-.04},{id:3,variationId:3,min:1,max:null,price:20}]
};
const selection = {product:{sku:'TEST'},rootVariationId:1,variationIds:[1,2,3],quantity:100,basePrice:6.05,priceId:1,catalog,options:[{id:2,mode:'variation',name:'Safety Break removal'},{id:3,mode:'one_off',name:'Pantone'}]};
for (const [quantity, total] of [[1,26.01],[100,621],[200,1222]]) {
  const extras=variationExtras(catalog,[1,2,3,3],quantity);
  const estimate=calculateEstimate({...selection,quantity},extras);
  assert.equal(estimate.total,total);
  assert.equal(estimate.extrasPerDesign,20);
  assert.equal(estimate.extrasPerUnit,-.04);
  assert.equal(extras.prices.length,2,'Duplicate selected IDs must not duplicate a fee');
}
assert.throws(()=>calculateEstimate({...selection,quantity:201},variationExtras(catalog,[1,2,3],201)),/no price for this quantity/);
const report=buildCostCatalog({product:{sku:'TEST'},delivery_catalog:catalog},selection);
assert.equal(report.entries[0].prices[0].price,6.05,'One-off child must not replace the effective base tier');
assert.equal(report.entries[2].mode,'one_off');
assert.equal(report.entries[2].prices[0].price,20);

// Exercise the actual cart rendering/calculation methods on the stored pricing breakdown.
const context=vm.createContext({document:{readyState:'loading',addEventListener(){}},window:{},Intl});
vm.runInContext(fs.readFileSync(new URL('../view/shopping_cart/shopping_cart/shopping_cart.js',import.meta.url),'utf8')+'\nthis.Cart=ShoppingCart;',context);
const cart=Object.create(context.Cart.prototype);
const input={value:'100'},line={textContent:''};
const item={dataset:{unitPrice:'6.01',extrasPerDesign:'20'},querySelector:selector=>selector==='.quantity-input'?input:line};
Object.assign(cart,{getCartItems:()=>[item],currencyFormatter:new Intl.NumberFormat('en-GB',{style:'currency',currency:'GBP'}),discountValue:0});
cart.updateItemTotal(item);assert.equal(line.textContent,'£621.00');assert.equal(cart.calculateTotals().subtotal,621);
input.value='200';cart.updateItemTotal(item);assert.equal(line.textContent,'£1,222.00');assert.equal(cart.calculateTotals().subtotal,1222);
cart.discountType='percentage';cart.discountValue=10;assert.equal(cart.calculateTotals().discount,122.2);
console.log('PASS signed/one-off estimate maths, missing tiers, quantity-price export and cart totals with promotions.');
