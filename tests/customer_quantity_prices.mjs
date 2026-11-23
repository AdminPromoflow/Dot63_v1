import assert from 'node:assert/strict';
import {buildCostCatalog} from '../view/preview_product_customers/estimate/cost_catalog.js';

const option = (id, name, mode = 'variation') => ({id, name, mode, options: [{days: 5, type: 'amount', value: 99}]});
const price = (id, variationId, min, max, amount) => ({id, variationId, min, max, price: amount, options: [{days: 8, type: 'percentage', value: 20}]});
const payload = {product: {sku: 'TEST'}, delivery_catalog: {
  variations: [option(1, 'Default', 'prices'), option(2, 'Selected base', 'prices'), option(3, 'Selected extra'), option(4, 'Unselected extra'), option(5, 'Free extra')],
  prices: [price(1, 1, 1, null, 99), price(2, 2, 10, 99, 5), price(3, 2, 100, null, 4),
    price(4, 3, 50, 200, 2), price(5, 3, 500, null, 1), price(6, 4, 1, null, 66),
    {...price(7, 3, 300, 400, 0), configured: false}]
}};
const selection = {product: {sku: 'TEST', name: 'Test product'}, rootVariationId: 1,
  variationIds: [1, 2, 3, 5], quantity: 15, createdAt: '2026-11-23T12:00:00Z',
  options: [{id: 2, type: 'Print', name: 'Selected base'}, {id: 3, type: 'Finish', name: 'Selected extra'}, {id: 5, type: 'Trim', name: 'Free extra'}]};
const report = buildCostCatalog(payload, selection);
assert.deepEqual(report.entries.map(entry => entry.id), [2, 3, 5], 'Use the effective base source, selected extras and free selected options');
assert.deepEqual(report.entries[0].prices.map(tier => tier.id), [2, 3], 'All base quantity tiers must be present');
assert.deepEqual(report.entries[1].prices.map(tier => tier.id), [4, 7, 5], 'Include every extra tier, sorted, regardless of current quantity or gaps');
assert.equal(report.entries[1].prices[1].configured, false, 'Missing prices must stay distinguishable from free prices');
assert.equal(report.entries[2].prices.length, 0);
assert.equal(report.priceCount, 5);
assert.equal(report.createdAt, selection.createdAt);
assert(!JSON.stringify(report).includes('delivery'));
assert(!JSON.stringify(report).includes('days'));
assert(!JSON.stringify(report).includes('Unselected'));
assert.equal(buildCostCatalog(payload, {...selection, quantity: null}).priceCount, 5);
const inherited = buildCostCatalog(payload, {...selection, variationIds: [1, 3]});
assert.equal(inherited.entries[0].name, 'Base product');
assert.equal(inherited.entries[0].prices[0].price, 99);
assert.throws(() => buildCostCatalog(payload), /select your product options/);
assert.throws(() => buildCostCatalog(payload, {...selection, variationIds: [1, 999]}), /no longer available/);
assert.throws(() => buildCostCatalog(payload, {...selection, product: {sku: 'OTHER'}}), /product has changed/);
payload.delivery_catalog.prices[1].price = 123;
assert.equal(report.entries[0].prices[0].price, 5, 'The finished report must be an independent snapshot');
console.log('PASS: selected tier filtering, inherited/replaced base prices, every quantity range, missing/free prices and invalid selections.');
