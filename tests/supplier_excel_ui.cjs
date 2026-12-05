const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const window = {};
vm.runInNewContext(fs.readFileSync(require('node:path').join(__dirname, '../view/global/supplier_sheet/supplier_sheet.js'), 'utf8'), {
  window, URL, URLSearchParams, crypto: globalThis.crypto,
  location: {href:'https://example.test/view/variations/index.php?sku=PRODUCT&sku_variation=BLUE'},
});
const sheet = Object.create(window.SupplierSheet.prototype);
Object.assign(sheet, {kind:'variations', rows:[
  {key:'r:1',id:'1',name:'Default',parent_key:'',is_default:true},
  {key:'r:2',id:'2',name:'Blue',parent_key:'r:1',type_id:'1'},
  {key:'r:3',id:'3',name:'Small',parent_key:'r:2',type_id:'2'},
], snapshot:{types:[{type_id:1,type_name:'Colour'},{type_id:2,type_name:'Size'}],product:{sku:'PRODUCT'},selected:{sku:'BLUE'}},
  fields:[{key:'id'},{key:'name'},{key:'type_id'},{key:'parent_key'}], mode:'prices', files:new Map(),importIssues:[],undoStack:[],redoStack:[],selectedKey:'r:2',deleteToken:'',selected:new Set(),changed(){},notice(text){this.lastNotice=text;},active:{r:1,c:1},range:null,
});
assert.deepEqual(Array.from(sheet.options(sheet.rows[1],'parent_key'),o=>o.value),['r:1'],'Parent dropdown must exclude self and descendants');
assert.equal(sheet.setValue(0,1,'Changed'),false,'Default identity is protected');
assert.equal(sheet.setValue(1,0,'999'),false,'ID is protected');
sheet.setValue(1,2,'Size');assert.equal(sheet.rows[1].type_id,'2','Dropdown labels resolve to stable IDs');
sheet.paste({target:{matches:()=>true},preventDefault(){},clipboardData:{getData:()=> 'Navy\tColour\nMedium\tSize'}});
assert.equal(sheet.rows[1].name,'Navy');assert.equal(sheet.rows[1].type_id,'1');assert.equal(sheet.rows[2].name,'Medium');
sheet.history();assert.equal(sheet.rows[1].name,'Blue');assert.equal(sheet.rows[2].name,'Small');
sheet.history(true);assert.equal(sheet.rows[1].name,'Navy');
const file = new File(['attachment'], 'artwork.pdf', {type:'application/pdf'});
sheet.files.set('r:2',{pdf:file});sheet.checkpoint();sheet.files.delete('r:2');sheet.history();
assert.equal(sheet.files.get('r:2').pdf,file,'Undo preserves the actual upload File');
sheet.selected.add('r:2');assert.match(sheet.copyText(),/^2\tNavy\tColour/,'Selected rows copy their displayed values');
const destination=path=>new URL(sheet.savedDestination(path,'NEW')).searchParams;
assert.equal(destination('/view/prices/index.php?sku=PRODUCT&sku_variation=SMALL').get('sku_variation'),'SMALL','Explicit variation destination is preserved');
assert.equal(destination('/view/prices/index.php').get('sku_variation'),'NEW','New row selection survives Save and continue');
assert.equal(destination('/view/prices/index.php?sku=OTHER&sku_variation=BLUE').get('sku_variation'),'BLUE','Another product destination is preserved');
assert.equal(destination(null).get('sku_variation'),'NEW');
console.log('PASS parent dropdowns, protected cells, block paste, undo/redo with attachments, row copy and navigation.');
