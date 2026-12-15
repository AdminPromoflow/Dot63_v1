const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
class Element {
  constructor(tag) { this.tag = tag; this.children = []; }
  append(...children) { this.children.push(...children); }
  appendChild(child) { this.append(child); }
  replaceChildren(...children) { this.children = children; }
  closest() { return section; }
}
const section = new Element('fieldset');
const document = {createElement: tag => new Element(tag), createDocumentFragment: () => new Element('fragment')};
const context = vm.createContext({document});
vm.runInContext(fs.readFileSync('view/global/delivery_options/common_delivery.js', 'utf8').replaceAll('export function', 'function'), context);
const options = [
  {days:15, value:25, type:'percentage'},
  {days:20, value:0, type:'amount'},
  {days:25, value:0, type:'amount'}
];
const catalog = {variations:[{id:1, name:'Base', options}]};
const result = context.commonDelivery(catalog, [1], 0, 500, 10000);
assert.equal(result.options.length, 3, 'Every configured delivery time is retained, including free options');
assert.equal(result.options[0].days, 15);
assert.equal(result.options[0].pence, 2500);
assert.equal(options[1].days, 20, 'Stored catalog is not mutated');
const container = new Element('div');
let chosen = context.renderDelivery(container, result, 'normal');
assert.equal(chosen.days, 20, 'Default to the first configured free option');
const blocks = container.children[0].children;
assert.equal(blocks[1].children[0].children[0].checked, true);
assert.equal(blocks[1].children[0].children[1].textContent, '20 working days · +£0.00');
assert.equal(blocks[2].children[0].children[1].textContent, '25 working days · +£0.00');
assert.notEqual(blocks[1].children[0].children[0].value, blocks[2].children[0].children[0].value, 'Different free delivery times remain selectable');
chosen = context.renderDelivery(container, result, '15');
assert.equal(chosen.pence, 2500, 'Explicit paid selection is preserved');
assert.equal(context.renderDelivery(container, result, 'missing').pence, 0);
assert.equal(context.renderDelivery(container, result, '25').days, 25, 'Explicit free selection is preserved');
const standard = [{days:25, value:0, type:'amount'}];
const copse = context.commonDelivery({variations:[
  {id:1, name:'Default', options:standard},
  {id:2, name:'Small Square / 1 colour Pantone', options:standard},
  {id:3, name:'No extra finish', options:[]}
], prices:[{id:4, variationId:2, min:1, max:null, options:standard}]}, [1,2,3], 4, 500, 10000);
assert.equal(copse.options.length, 1);
assert.equal(copse.options[0].days, 25, 'Copse Pop must not fall back to 15 days');
assert.equal(copse.options[0].pence, 0);
chosen = context.renderDelivery(container, copse, 'free-15');
assert.equal(chosen.days, 25, 'A stale preview selection uses the configured standard');
assert.equal(container.children[0].children[0].children[0].children[1].textContent, '25 working days · +£0.00');
const express = context.commonDelivery({variations:[{id:1,options:[...standard,
  {days:10,value:20,type:'percentage'},{days:6,value:45,type:'percentage'}]}]}, [1], 0, 100, 10000);
assert.equal(JSON.stringify(express.options.map(o=>[o.days,o.pence])), JSON.stringify([[6,4500],[10,2000],[25,0]]));
context.renderDelivery(container, {configured:false, options:[]}, null);
assert.equal(section.hidden, true);
assert.equal(container.children.length, 0);
const paidOnly = context.commonDelivery({variations:[{id:1, options:[options[0]]}]}, [1], 0, 1, 10000);
assert.equal(paidOnly.options.length, 1, 'No free option is invented');
assert.equal(paidOnly.options[0].pence, 2500);
console.log('Working-day delivery: configured free days, Copse Pop 25-day standard, express 20%/45%, selections and empty state passed.');
