/* Shared supplier form/spreadsheet draft. Database writes occur only in save(). */
(() => {
  'use strict';
  const priceTypes = [{value:'prices',label:'Base price per unit'},{value:'variation',label:'Extra per unit'},{value:'one_off',label:'Extra per design'}];
  const clone = value => JSON.parse(JSON.stringify(value));
  const esc = value => String(value ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
  const columnLetter = index => { let out=''; do { out=String.fromCharCode(65+index%26)+out; index=Math.floor(index/26)-1; } while(index>=0); return out; };
  const newKey = () => 'n:' + (crypto.randomUUID ? crypto.randomUUID().replace(/-/g,'') : Array.from(crypto.getRandomValues(new Uint8Array(16)),x=>x.toString(16).padStart(2,'0')).join(''));
  class SupplierSheet {
    constructor(kind, controller) {
      this.kind=kind; this.controller=controller; this.rows=[]; this.base=[]; this.issues=[]; this.importIssues=[]; this.selected=new Set(); this.undoStack=[]; this.redoStack=[]; this.files=new Map();
      this.mode='prices'; this.deleteToken=''; this.active={r:0,c:0}; this.anchor=null; this.range=null; this.busy=false; this.loaded=false; this.leaving=false; this.formSync=false;
      this.selectedKey=''; this.initial=''; this.validationGeneration=0; this.mount(); this.ready=this.load();
    }
    q(selector) { return this.root.querySelector(selector); }
    async request(action, extra={}, binary=false) {
      const params=new URLSearchParams(location.search);
      const context={action,kind:this.kind,sku:params.get('sku'),sku_variation:params.get('sku_variation')};
      let body, headers={};
      if(extra instanceof FormData) { Object.entries(context).forEach(([k,v])=>extra.set(k,v ?? '')); body=extra; }
      else { body=JSON.stringify({...context,...extra}); headers['Content-Type']='application/json'; }
      const response=await fetch('../../controller/products/supplier_sheet.php',{method:'POST',credentials:'same-origin',headers,body});
      if(binary && response.ok) return response.blob();
      let result; try { result=await response.json(); } catch { throw new Error('The server did not return a valid response.'); }
      if(!response.ok && !result.issues) throw new Error(result.error || 'The operation could not be completed.');
      return result;
    }
    mount() {
      const decision=document.getElementById('variation_decision_section');
      this.current=document.createElement('div'); this.current.className='supplier-sheet-current'; this.current.id='supplier-current-view'; this.current.setAttribute('role','tabpanel'); this.current.setAttribute('aria-labelledby','supplier-current-tab');
      while(decision.nextElementSibling) this.current.append(decision.nextElementSibling);
      this.tabs=document.createElement('div'); this.tabs.className='supplier-sheet-tabs'; this.tabs.setAttribute('role','tablist'); this.tabs.setAttribute('aria-label','Editing view');
      this.tabs.innerHTML='<button id="supplier-current-tab" type="button" role="tab" aria-controls="supplier-current-view" aria-selected="true">Current view</button><button id="supplier-excel-tab" type="button" role="tab" aria-controls="supplier-excel-view" aria-selected="false">Excel</button>';
      this.root=document.createElement('section'); this.root.id='supplier-excel-view'; this.root.className='supplier-sheet'; this.root.hidden=true; this.root.setAttribute('role','tabpanel'); this.root.setAttribute('aria-labelledby','supplier-excel-tab');
      this.root.innerHTML=`<header class="sheet-head"><h2>${this.kind==='variations'?'Variations':'Prices'}</h2><span class="sheet-context"></span></header>
        <div class="sheet-files"><button type="button" data-action="export">Download Excel</button><button type="button" class="sheet-primary" data-action="import">Upload Excel</button><input type="file" accept=".xlsx" data-upload hidden><span class="sheet-hint">Current data · .xlsx · Grey cells are protected</span></div>
        ${this.kind==='prices'?`<label class="sheet-price-type">Price type <select data-price-type>${priceTypes.map(o=>`<option value="${o.value}">${o.label}</option>`).join('')}</select></label><p class="sheet-hint">Extra per design is charged once per order line. Extras accept negative values.</p>`:''}
        <div class="sheet-inner-tabs" role="tablist" aria-label="Excel review" hidden><button type="button" id="sheet-preview-tab" role="tab" aria-controls="sheet-preview" aria-selected="true" data-action="preview">Preview</button><button type="button" id="sheet-errors-tab" role="tab" aria-controls="sheet-errors" aria-selected="false" data-action="errors">Errors and corrections</button></div>
        <div class="sheet-notice" role="status" hidden></div>
        <div id="sheet-preview" role="tabpanel" aria-labelledby="sheet-preview-tab"><div class="sheet-toolbar"><span class="sheet-address">A2</span><span class="sheet-content"></span><span class="sheet-count"></span><button type="button" data-action="add">+ Row</button><button type="button" data-action="copy">Copy</button><button type="button" data-action="clear">Clear cells</button><button type="button" data-action="delete">Delete rows</button><button type="button" data-action="undo" aria-label="Undo">↶</button><button type="button" data-action="redo" aria-label="Redo">↷</button></div><div class="sheet-scroll"><table aria-label="Editable worksheet"><thead></thead><tbody></tbody></table></div><div class="sheet-bottom"><span class="sheet-name">${this.kind==='variations'?'Variations':'Prices'}</span><span class="sheet-selection">0 rows selected</span><span>100%</span></div><p class="sheet-hint">Shift + click to select a range · Ctrl/Cmd + C/V to copy and paste · Tab and Enter to move between cells</p></div>
        <div id="sheet-errors" role="tabpanel" aria-labelledby="sheet-errors-tab" hidden></div>
        <footer class="sheet-footer"><span class="sheet-status" aria-live="polite">Loading data…</span><div><button type="button" data-action="validate">Review changes</button> <button type="button" class="sheet-primary" data-action="save">Save</button></div></footer>`;
      decision.after(this.tabs,this.current,this.root);
      this.tabs.addEventListener('click',e=>{ const tab=e.target.closest('[role=tab]'); if(tab) this.show(tab.id==='supplier-excel-tab'?'excel':'current'); });
      this.root.addEventListener('click',e=>this.click(e));
      this.root.addEventListener('change',e=>this.change(e));
      this.root.addEventListener('focusin',e=>this.focusCell(e));
      this.root.addEventListener('pointerdown',e=>this.pointerCell(e));
      this.root.addEventListener('keydown',e=>this.keydown(e));
      this.root.addEventListener('paste',e=>this.paste(e));
      this.root.addEventListener('copy',e=>{ if(this.range) {e.preventDefault();e.clipboardData.setData('text/plain',this.copyText());} });
      this.current.addEventListener('input',()=>this.readForm()); this.current.addEventListener('change',e=>{this.captureFile(e.target);this.readForm();});
      this.current.addEventListener('click',e=>{const id=e.target.closest('button')?.id;if(id==='clear_image'||id==='clear_pdf'){this.checkpoint();const files={...(this.files.get(this.selectedKey)||{})};delete files[id==='clear_image'?'image':'pdf'];Object.keys(files).length?this.files.set(this.selectedKey,files):this.files.delete(this.selectedKey);this.update();}});
      this.q('[data-upload]').addEventListener('change',e=>this.importFile(e.target.files[0]).finally(()=>e.target.value=''));
      window.addEventListener('beforeunload',e=>{ if(!this.leaving && this.dirty()) {e.preventDefault(); e.returnValue='';} });
      document.addEventListener('click',e=>{ const a=e.target.closest('a[href]'); if(!a || a.target==='_blank' || a.hasAttribute('download') || e.ctrlKey || e.metaKey) return; const u=new URL(a.href,location.href); if(u.origin===location.origin && u.pathname!==location.pathname || u.origin===location.origin && u.search!==location.search) { if(this.dirty()) {e.preventDefault();e.stopImmediatePropagation();this.navigate(u.href);} } },true);
      const header=window.headerAddProduct;
      if(header) header.goNext=url=>this.navigate(this.destination(url));
    }
    async load() {
      try {
        const result=await this.request('load'); this.snapshot=result.snapshot; this.rows=clone(this.snapshot.rows); this.base=clone(this.rows); this.mode=this.snapshot.mode; this.selectedKey='r:'+this.snapshot.selected.id;
        this.fields=Object.entries(this.snapshot.fields).map(([key,label])=>({key,label})); this.initial=this.serialise(); this.loaded=true;
        this.renderGrid(); this.syncForm(); this.update();
        this.q('.sheet-context').textContent=this.kind==='prices' ? `Variation: ${this.snapshot.selected.name}` : this.snapshot.product.name;
      } catch(error) {this.notice(error.message);this.show('excel');} finally {this.update();}
    }
    serialise() {return JSON.stringify({rows:this.rows,mode:this.mode});}
    dirty() {return this.loaded && (this.serialise()!==this.initial || this.files.size>0 || this.importIssues.length>0);}
    draft() {return {rows:this.rows,mode:this.mode,version:this.snapshot.version,delete_token:this.deleteToken,selected_key:this.selectedKey};}
    historyState() {return {rows:clone(this.rows),mode:this.mode,issues:clone(this.importIssues),token:this.deleteToken,selectedKey:this.selectedKey,files:new Map([...this.files].map(([key,files])=>[key,{...files}]))};}
    checkpoint() {this.undoStack.push(this.historyState());if(this.undoStack.length>50)this.undoStack.shift();this.redoStack=[];}
    history(redo=false) {
      const from=redo?this.redoStack:this.undoStack, to=redo?this.undoStack:this.redoStack; if(!from.length)return;
      to.push(this.historyState());const state=from.pop();Object.assign(this,{rows:state.rows,mode:state.mode,importIssues:state.issues,deleteToken:state.token,selectedKey:state.selectedKey,files:state.files});this.changed(true);
    }
    notice(text) {const el=this.q('.sheet-notice');el.textContent=text;el.hidden=!text;}
    show(view) { if(this.loaded)this.readForm(); const excel=view==='excel';this.current.hidden=excel;this.root.hidden=!excel; this.tabs.querySelectorAll('[role=tab]').forEach((t,i)=>t.setAttribute('aria-selected',String(excel?i===1:i===0)));if(this.loaded){if(excel)this.renderGrid();else this.syncForm();} }
    inner(errors) {this.q('#sheet-preview').hidden=errors;this.q('#sheet-errors').hidden=!errors;this.q('#sheet-preview-tab').setAttribute('aria-selected',String(!errors));this.q('#sheet-errors-tab').setAttribute('aria-selected',String(errors));}
    locked(row,field) {return ['id','sku','image','pdf_artwork'].includes(field) || (row.is_default && ['name','type_id','parent_key'].includes(field)) || !!row._deleted;}
    options(row,field) {
      if(field==='price_display_mode')return priceTypes;
      if(field==='type_id')return this.snapshot.types.map(t=>({value:String(t.type_id),label:t.type_name}));
      if(field==='delivery_price_type')return [{value:'percentage',label:'Percentage (%)'},{value:'amount',label:'Amount (GBP)'}];
      if(field==='parent_key')return this.rows.filter(r=>!r._deleted && r.key!==row.key && !this.descendantOf(r,row.key)).map(r=>({value:r.key,label:`${r.name || '(unnamed)'} · ${r.sku || 'New'}`}));
      return null;
    }
    descendantOf(row,key) {let p=row.parent_key;const seen=new Set();while(p&&!seen.has(p)){if(p===key)return true;seen.add(p);p=this.rows.find(r=>r.key===p)?.parent_key;}return false;}
    label(row,field) {return this.options(row,field)?.find(o=>o.value===String(row[field] ?? ''))?.label ?? String(row[field] ?? '');}
    input(row,field,attrs='') {
      const value=String(row[field] ?? ''), locked=this.locked(row,field), options=this.options(row,field);
      if(options&&!locked) {const valid=options.some(o=>o.value===value);return `<select ${attrs} aria-label="${esc(this.snapshot.fields[field])}"><option value="">Select…</option>${!valid&&value?`<option value="${esc(value)}" selected>${esc(value)} · Review</option>`:''}${options.map(o=>`<option value="${esc(o.value)}" ${o.value===value?'selected':''}>${esc(o.label)}</option>`).join('')}</select>`;}
      return `<input ${attrs} type="text" value="${esc(options?this.label(row,field):value)}" ${locked?'readonly':''} aria-label="${esc(this.snapshot.fields[field])}${locked?' (protected)':''}" autocomplete="off" spellcheck="false">`;
    }
    rowState(row) {if(row._deleted)return 'To be deleted';if(!row.id)return 'New';const old=this.base.find(r=>r.key===row.key);return this.fields.some(f=>String(old?.[f.key]??'')!==String(row[f.key]??''))?'Modified':'Unchanged';}
    renderGrid() {
      if(!this.loaded)return;
      const errors=new Set(this.allIssues().map(i=>i.key+'|'+i.field));
      this.q('thead').innerHTML=`<tr><th class="sheet-row-number"><input type="checkbox" data-select-all aria-label="Select all rows" ${this.rows.length&&this.rows.every(r=>this.selected.has(r.key))?'checked':''}></th>${this.fields.map((f,i)=>`<th scope="col">${columnLetter(i)}</th>`).join('')}<th>${columnLetter(this.fields.length)}</th></tr><tr class="sheet-fields"><th class="sheet-row-number">1</th>${this.fields.map(f=>`<th scope="col">${esc(f.label)}${['id','sku','image','pdf_artwork'].includes(f.key)?' 🔒':''}</th>`).join('')}<th>Status</th></tr>`;
      this.q('tbody').innerHTML=this.rows.map((row,r)=>`<tr data-row="${r}" class="${row._deleted?'sheet-deleted':''} ${this.selected.has(row.key)?'sheet-row-selected':''}"><td class="sheet-row-number"><label><input type="checkbox" data-select-row="${r}" aria-label="Select row ${r+2}" ${this.selected.has(row.key)?'checked':''}>${r+2}</label></td>${this.fields.map((f,c)=>`<td class="sheet-cell ${this.locked(row,f.key)?'sheet-locked':''} ${errors.has(row.key+'|'+f.key)?'sheet-error':''}" data-r="${r}" data-c="${c}">${this.input(row,f.key,`data-field="${f.key}" data-r="${r}" data-c="${c}"`)}</td>`).join('')}<td class="sheet-row-state">${esc(this.rowState(row))}</td></tr>`).join('');
      this.paintSelection();this.update();
      if(this.rows[this.active.r]&&this.fields[this.active.c]){this.q('.sheet-address').textContent=columnLetter(this.active.c)+(this.active.r+2);this.q('.sheet-content').textContent=this.label(this.rows[this.active.r],this.fields[this.active.c].key);}
    }
    allIssues() {return [...this.importIssues,...this.issues].filter((x,i,a)=>a.findIndex(y=>y.key===x.key&&y.field===x.field&&y.message===x.message)===i);}
    update() {
      const count=this.allIssues().length;
      const modeInput=this.q('[data-price-type]');if(modeInput){modeInput.value=this.mode;modeInput.disabled=this.busy||!this.loaded;}
      this.root.setAttribute('aria-busy',String(this.busy));this.current.inert=this.busy;this.q('#sheet-preview').inert=this.busy;this.q('#sheet-errors').inert=this.busy;
      this.tabs.querySelectorAll('button').forEach(b=>b.disabled=this.busy);
      if(this.controller.addBtn)this.controller.addBtn.disabled=this.busy||!this.loaded;
      this.q('.sheet-inner-tabs').hidden=count===0; if(!count)this.inner(false);
      this.q('#sheet-errors-tab').textContent=`Errors and corrections (${count})`;
      const modified=this.rows.filter(r=>this.fields && this.rowState(r)!=='Unchanged').length;
      this.q('.sheet-count').textContent=`${modified} ${modified===1?'change':'changes'}`;
      this.q('.sheet-status').textContent=!this.loaded?'Loading data…':this.busy?'Processing…':count?`${count} ${count===1?'issue':'issues'} · Not saved`:this.dirty()?'Pending changes · Not saved':'No pending changes';
      this.q('.sheet-selection').textContent=`${this.selected.size} ${this.selected.size===1?'row selected':'rows selected'}`;
      this.root.querySelectorAll('[data-action]').forEach(b=>{b.disabled=this.busy||!this.loaded;});
      this.q('[data-action=undo]').disabled=this.busy||!this.undoStack.length;
      this.q('[data-action=redo]').disabled=this.busy||!this.redoStack.length;
      this.q('[data-action=save]').disabled=this.busy||!this.loaded||count>0;
      const saveButton=this.controller.saveBtn;if(saveButton)saveButton.disabled=this.busy||!this.loaded;
    }
    changed(render=true) {this.validationGeneration++;this.issues=[];this.syncForm();if(render)this.renderGrid();this.update();clearTimeout(this.validationTimer);this.validationTimer=setTimeout(()=>this.validate(false),450);}
    async validate(show=false) {
      clearTimeout(this.validationTimer);if(!this.loaded||this.busy)return false;const generation=++this.validationGeneration;
      try {const result=await this.request('validate',{draft:this.draft()});if(generation!==this.validationGeneration)return false;this.issues=result.issues||[];this.renderIssues();this.renderGrid();if(show&&this.allIssues().length){this.show('excel');this.inner(true);}return this.allIssues().length===0;}
      catch(error){this.notice(error.message);return false;}
    }
    setValue(r,c,value) {
      const row=this.rows[r],field=this.fields[c]?.key;if(!row||!field||this.locked(row,field))return false;
      const options=this.options(row,field);if(options){const matches=options.filter(o=>o.value===value||o.label===value||o.label.split(' · ')[0]===value);if(matches.length===1)value=matches[0].value;}
      row[field]=value;delete row._delivery_approved;
      this.importIssues=this.importIssues.filter(i=>!(i.key===row.key&&i.field===field));return true;
    }
    change(e) {
      if(e.target.matches('[data-price-type]')){this.checkpoint();this.mode=e.target.value;this.importIssues=this.importIssues.filter(i=>i.field!=='mode');this.changed();return;}
      const el=e.target;if(el.matches('[data-field]')){this.checkpoint();this.setValue(+el.dataset.r,+el.dataset.c,el.value);this.changed();}
      if(el.matches('[data-select-row]')){const key=this.rows[+el.dataset.selectRow].key;el.checked?this.selected.add(key):this.selected.delete(key);this.renderGrid();}
      if(el.matches('[data-select-all]')){this.selected=new Set(el.checked?this.rows.map(r=>r.key):[]);this.renderGrid();}
    }
    pointerCell(e) {const cell=e.target.closest('.sheet-cell');if(!cell)return;const pos={r:+cell.dataset.r,c:+cell.dataset.c};if(e.shiftKey&&this.anchor){e.preventDefault();this.range={a:this.anchor,b:pos};this.active=pos;this.paintSelection();}else{this.active=pos;this.anchor=pos;this.range=null;this.paintSelection();}}
    focusCell(e) {const el=e.target;if(!el.matches('[data-field]'))return;this.active={r:+el.dataset.r,c:+el.dataset.c};this.q('.sheet-address').textContent=columnLetter(this.active.c)+(this.active.r+2);this.q('.sheet-content').textContent=this.label(this.rows[this.active.r],el.dataset.field);}
    bounds() {const a=this.range?.a||this.active,b=this.range?.b||this.active;return {r0:Math.min(a.r,b.r),r1:Math.max(a.r,b.r),c0:Math.min(a.c,b.c),c1:Math.max(a.c,b.c)};}
    paintSelection() {const b=this.bounds();this.root.querySelectorAll('.sheet-cell').forEach(td=>td.classList.toggle('sheet-selected',!!this.range&&+td.dataset.r>=b.r0&&+td.dataset.r<=b.r1&&+td.dataset.c>=b.c0&&+td.dataset.c<=b.c1));}
    move(dr,dc,extend=false) {const old={...this.active};let r=old.r+dr,c=old.c+dc;if(c>=this.fields.length){c=0;r++;}if(c<0){c=this.fields.length-1;r--;}r=Math.max(0,Math.min(this.rows.length-1,r));if(extend){this.anchor=this.anchor||old;this.range={a:this.anchor,b:{r,c}};}else{this.range=null;this.anchor={r,c};}this.active={r,c};this.q(`[data-field][data-r="${r}"][data-c="${c}"]`)?.focus();this.paintSelection();}
    keydown(e) {
      if((e.ctrlKey||e.metaKey)&&e.key.toLowerCase()==='z'){e.preventDefault();this.history(e.shiftKey);return;}
      if((e.ctrlKey||e.metaKey)&&e.key.toLowerCase()==='y'){e.preventDefault();this.history(true);return;}
      if(!e.target.matches('[data-field]'))return;
      if(e.key==='Tab'||e.key==='Enter'){e.preventDefault();e.target.blur();this.move(e.key==='Enter'?(e.shiftKey?-1:1):0,e.key==='Tab'?(e.shiftKey?-1:1):0);}
      else if(e.shiftKey&&['ArrowUp','ArrowDown','ArrowLeft','ArrowRight'].includes(e.key)){e.preventDefault();this.move(e.key==='ArrowUp'?-1:e.key==='ArrowDown'?1:0,e.key==='ArrowLeft'?-1:e.key==='ArrowRight'?1:0,true);}
      else if((e.key==='Delete'||e.key==='Backspace')&&this.range){e.preventDefault();this.clearCells();}
    }
    copyText() {if(this.selected.size)return this.rows.filter(r=>this.selected.has(r.key)).map(r=>this.fields.map(f=>this.label(r,f.key)).join('\t')).join('\n');const b=this.bounds();return this.rows.slice(b.r0,b.r1+1).map(r=>this.fields.slice(b.c0,b.c1+1).map(f=>this.label(r,f.key)).join('\t')).join('\n');}
    async copy() {try{await navigator.clipboard.writeText(this.copyText());this.notice('Selection copied.');}catch{this.notice('Select cells and press Ctrl/Cmd + C to copy.');}}
    paste(e) {
      if(!e.target.matches('[data-field]'))return;e.preventDefault();const text=e.clipboardData.getData('text/plain');const matrix=text.replace(/\r\n?/g,'\n').replace(/\n$/,'').split('\n').map(line=>line.split('\t'));
      if(this.active.r+matrix.length>5000){this.notice('The worksheet supports up to 5,000 rows.');return;}
      this.checkpoint();let skipped=0;matrix.forEach((values,i)=>{const r=this.active.r+i;while(r>=this.rows.length)this.rows.push(this.blankRow());values.forEach((value,j)=>{if(!this.setValue(r,this.active.c+j,value))skipped++;});});
      this.changed();if(skipped)this.notice(`${skipped} protected or out-of-range cells were left unchanged.`);
    }
    clearCells() {this.checkpoint();const b=this.bounds();for(let r=b.r0;r<=b.r1;r++)for(let c=b.c0;c<=b.c1;c++)this.setValue(r,c,'');this.changed();}
    blankRow() {const row={key:newKey(),id:'',delivery_time_days:'',delivery_price:'',delivery_price_type:'percentage',price_display_mode:'prices'};this.fields.forEach(f=>{if(!(f.key in row))row[f.key]='';});if(this.kind==='variations')row.parent_key=this.rows.find(r=>r.is_default)?.key||'';return row;}
    addRow(fromForm=false) {if(!this.loaded||this.busy)return;this.readForm();this.checkpoint();if(this.rows.length>=5000){this.notice('The worksheet supports up to 5,000 rows.');return;}const row=this.blankRow();this.rows.push(row);if(fromForm&&this.kind==='variations')this.selectedKey=row.key;this.changed();if(!fromForm){this.active={r:this.rows.length-1,c:this.kind==='variations'?2:1};this.q(`[data-field][data-r="${this.active.r}"][data-c="${this.active.c}"]`)?.focus();}}
    async dialog(title,text,choices) {
      const el=document.createElement('dialog');el.className='sheet-dialog';el.setAttribute('aria-label',title);el.innerHTML=`<h2>${esc(title)}</h2><div class="sheet-dialog-body">${esc(text)}</div><div class="sheet-dialog-actions">${choices.map((s,i)=>`<button type="button" data-choice="${i}">${esc(s)}</button>`).join('')}</div>`;document.body.append(el);el.showModal();
      return new Promise(resolve=>{let done=false;const finish=v=>{if(done)return;done=true;el.close();el.remove();resolve(v);};el.addEventListener('click',e=>{const b=e.target.closest('[data-choice]');if(b)finish(+b.dataset.choice);});el.addEventListener('cancel',e=>{e.preventDefault();finish(0);});el.querySelector('button')?.focus();});
    }
    async deleteRows(keys=[...this.selected]) {
      if(!keys.length||this.busy)return;const all=new Set(keys);
      if(this.kind==='variations'){for(const r of this.rows)if(keys.some(k=>this.descendantOf(r,k)))all.add(r.key);}
      const existing=[...all].filter(k=>this.base.some(r=>r.key===k));
      try {
        const impact=(await this.request('delete_preview',{keys:existing})).impact;
        impact.rows.forEach(r=>all.add(r.key));
        const labels={items:'items',images:'images',prices:'prices',variation_promotions:'promotions',job_details:'orders'};
        const details=impact.rows.map(r=>{
          const records=[...(r.related?.items||[]).map(x=>`Item #${x.item_id}: ${x.name||''}${x.description?' — '+x.description:''}`),...(r.related?.images||[]).map(x=>`Image #${x.image_id}: ${x.link||''}`),...(r.related?.prices||[]).map(x=>`Price #${x.price_id}: ${x.min_quantity??'no minimum'}–${x.max_quantity??'no maximum'} · ${x.price} GBP`),...(r.related?.promotions||[]).map(x=>`Promotion #${x.promotion_id}: ${x.name||''}`)];
          return `${r.name}${r.sku?' · '+r.sku:''}\n${Object.entries(r.counts).filter(([k,n])=>n).map(([k,n])=>`${n} ${labels[k]}`).join(', ') || 'No associated records'}${records.length?'\n'+records.join('\n'):''}${r.image?'\nVariation image: '+r.image:''}${r.pdf?'\nPDF: '+r.pdf:''}${r.blocked?'\n'+r.blocked:''}`;
        }).join('\n\n');
        const newNames=this.rows.filter(r=>all.has(r.key)&&!r.id).map(r=>r.name||'New row').join(', ');
        const choice=await this.dialog(impact.blocked?'Cannot delete':'Confirm deletion',`${details}${newNames?'\n\nNew rows: '+newNames:''}\n\nDeletion will remain pending until you press Save.`,impact.blocked?['Back']:['Cancel','Delete listed rows']);
        if(impact.blocked||choice!==1)return;
        this.checkpoint();this.rows=this.rows.filter(r=>{if(!all.has(r.key))return true;if(!r.id){this.files.delete(r.key);return false;}r._deleted=true;return true;});
        const deleted=this.rows.filter(r=>r._deleted&&r.id).map(r=>r.key);this.deleteToken=(await this.request('delete_preview',{keys:deleted})).impact.token;this.selected.clear();this.changed();
      } catch(error){this.notice(error.message);this.show('excel');}
    }
    renderIssues() {
      const issues=this.allIssues();this.q('#sheet-errors').innerHTML=issues.map((i,index)=>{
        const r=this.rows.find(r=>r.key===i.key),rowIndex=this.rows.indexOf(r)+2;let proposal=i.proposal;
        const fields=proposal&&typeof proposal==='object'?Object.keys(proposal):[i.field];
        const received=String(i.value??'');
        let editor=i.field==='mode'?`<label>Price type <select data-correction="${index}" data-correction-field="mode">${priceTypes.map(o=>`<option value="${o.value}" ${o.value===(proposal??this.mode)?'selected':''}>${o.label}</option>`).join('')}</select></label>`:'';if(r&&!['delete_review','delete_blocked','delivery_review'].includes(i.code))editor=fields.map(f=>{const temp={...r,[f]:proposal&&typeof proposal==='object'?proposal[f]:(proposal??r[f])};return `<label>${esc(this.snapshot.fields[f]||f)}${this.input(temp,f,`data-correction="${index}" data-correction-field="${f}"`)}</label>`;}).join('');
        const proposalText=i.code==='delivery_review'?this.deliverySummary(proposal):proposal&&typeof proposal==='object'?Object.entries(proposal).map(([k,v])=>`${this.snapshot.fields[k]}: ${v}`).join('\n'):String(proposal??'Enter the correct value');
        return `<article class="sheet-issue"><span class="sheet-hint">${r?'ROW '+rowIndex+' · ':''}${esc(this.snapshot.fields[i.field]||({delivery_options:'Delivery options',mode:'Price display'}[i.field])||i.field)}</span><h3>${esc(i.message)}</h3><div class="sheet-comparison"><div><span class="sheet-hint">Received value</span><pre>${esc(i.code==='delivery_review'?this.deliverySummary(received):received)}</pre></div><div><span class="sheet-hint">Proposed correction</span><pre>${esc(proposalText)}</pre></div></div><div class="sheet-comparison">${editor}</div><div class="sheet-issue-actions">${(r||i.field==='mode')&&!['delete_review','delete_blocked'].includes(i.code)?`<button type="button" class="sheet-primary" data-accept="${index}">${i.code==='delivery_review'?'Accept delivery changes':'Accept correction'}</button>`:''}<button type="button" data-action="preview">Back to worksheet</button></div></article>`;
      }).join('');this.update();
    }
    deliverySummary(json) {try{return (JSON.parse(json)||[]).map(o=>`${o.days} days · ${o.value}${o.type==='percentage'?'%':' GBP'}`).join('\n')||'No options';}catch{return String(json??'No options');}}
    accept(index) {
      const issue=this.allIssues()[index],row=this.rows.find(r=>r.key===issue?.key);if(!row&&issue?.field!=='mode')return;this.checkpoint();
      if(issue.field==='mode')this.mode=this.q(`[data-correction="${index}"]`).value;
      else if(issue.code==='delivery_review')row._delivery_approved=true;
      else if(issue.code==='protected')row[issue.field]=issue.proposal;
      else this.root.querySelectorAll(`[data-correction="${index}"]`).forEach(el=>row[el.dataset.correctionField]=el.value);
      this.importIssues=this.importIssues.filter(i=>i!==issue);this.issues=[];this.changed();this.validate(true);
    }
    async exportFile() {try{this.readForm();const blob=await this.request('export',{draft:this.draft()},true);const url=URL.createObjectURL(blob),a=document.createElement('a');a.href=url;a.download=`Dot63-${this.kind}.xlsx`;a.click();setTimeout(()=>URL.revokeObjectURL(url),1000);}catch(error){this.notice(error.message);}}
    async importFile(file) {
      if(!file)return;if(file.size>8*1024*1024){this.notice('Upload an Excel file of up to 8 MB.');return;}
      this.busy=true;this.update();try {this.readForm();const form=new FormData();form.append('workbook',file);const result=await this.request('import',form);this.checkpoint();
        if(result.mode){if(this.mode!==this.snapshot.mode&&this.mode!==result.mode)(result.issues||=[]).push({key:'',field:'mode',value:result.mode,proposal:this.mode,message:'The price type has a pending change. Review the workbook value.',code:'conflict'});this.mode=result.mode;}
        const incoming=new Map(result.rows.map(r=>[r.key,r]));
        for(let i=0;i<this.rows.length;i++){const row=this.rows[i],next=incoming.get(row.key);if(!next)continue;
          if(this.rowState(row)!=='Unchanged')this.fields.forEach(f=>{if(!this.locked(row,f.key)&&String(row[f.key]??'')!==String(next[f.key]??'')){(result.issues||=[]).push({key:row.key,field:f.key,value:next[f.key],proposal:row[f.key],message:'This cell already has a pending change. Review the file value and the draft.',code:'conflict'});}});
          this.rows[i]={...next,_deleted:row._deleted||false};incoming.delete(row.key);
        }
        this.rows.push(...incoming.values());this.importIssues.push(...(result.issues||[]));this.issues=[];this.syncForm();this.renderGrid();this.notice(`${result.rows.length} rows reviewed. Press Save to apply the changes.`);
      }catch(error){this.notice(error.message);}finally{this.busy=false;this.update();await this.validate(true);}
    }
    async save(destination=null) {
      await this.ready;if(!this.loaded||this.busy)return false;this.readForm();clearTimeout(this.validationTimer);if(!await this.validate(true))return false;
      this.busy=true;this.update();try {
        const form=new FormData();form.append('draft',JSON.stringify(this.draft()));this.rows.forEach((row,index)=>{if(row._deleted)return;const files=this.files.get(row.key);if(files)Object.entries(files).forEach(([kind,file])=>form.append(kind+'_'+index,file));});
        const result=await this.request('save',form);if(!result.success){this.issues=result.issues||[];this.renderIssues();this.show('excel');this.inner(true);return false;}
        this.leaving=true;location.assign(this.savedDestination(destination,result.sku_variation));return true;
      } catch(error){this.notice(error.message);this.show('excel');return false;}finally{this.busy=false;this.update();}
    }
    destination(url) {const u=new URL(url,location.href),p=new URLSearchParams(location.search);for(const key of ['sku','sku_variation','mode'])if(p.has(key))u.searchParams.set(key,p.get(key));return u.href;}
    savedDestination(destination,skuVariation) {const target=new URL(destination||location.href,location.href);const explicitProduct=target.searchParams.get('sku'),explicitVariation=target.searchParams.get('sku_variation');if(!explicitProduct)target.searchParams.set('sku',this.snapshot.product.sku);if(!explicitVariation||(!destination||((!explicitProduct||explicitProduct===this.snapshot.product.sku)&&explicitVariation===this.snapshot.selected.sku)))target.searchParams.set('sku_variation',skuVariation);return target.href;}
    async navigate(url) {if(this.busy)return;this.readForm();if(!this.dirty()){this.leaving=true;location.assign(url);return;}const choice=await this.dialog('Unsaved changes','What would you like to do before leaving this section?',['Keep editing','Discard and continue','Save and continue']);if(choice===1){this.leaving=true;location.assign(url);}else if(choice===2)await this.save(url);}
    async reset() {if(await this.dialog('Discard changes','The saved data will be restored and this draft will be discarded.',['Keep editing','Discard changes'])!==1)return;this.rows=clone(this.base);this.mode=this.snapshot.mode;this.importIssues=[];this.issues=[];this.deleteToken='';this.files.clear();this.undoStack=[];this.redoStack=[];this.selected.clear();this.controller.imgInput&&(this.controller.imgInput.value='');this.controller.pdfInput&&(this.controller.pdfInput.value='');this.syncForm();this.renderGrid();this.notice('');}
    click(e) {
      const accept=e.target.closest('[data-accept]');if(accept){this.accept(+accept.dataset.accept);return;}
      const action=e.target.closest('[data-action]')?.dataset.action;if(!action||this.busy)return;
      const actions={export:()=>this.exportFile(),import:()=>this.q('[data-upload]').click(),preview:()=>this.inner(false),errors:()=>{this.renderIssues();this.inner(true);},add:()=>this.addRow(),copy:()=>this.copy(),clear:()=>this.clearCells(),delete:()=>this.deleteRows(),undo:()=>this.history(),redo:()=>this.history(true),validate:()=>this.validate(true),save:()=>this.save()};actions[action]?.();
    }
    readForm() {
      if(!this.loaded||this.formSync||this.current.hidden)return;
      const app=this.controller;let changed=false;
      if(this.kind==='prices') {
        const map=new Map(app.rows.map(r=>[r.id,r]));
        this.rows.forEach(row=>{const source=map.get(row.key);if(!source||row._deleted)return;for(const [field,form] of Object.entries({min_quantity:'min_qty',max_quantity:'max_qty',price:'price',delivery_time_days:'delivery_time_days',delivery_price:'delivery_price',delivery_price_type:'delivery_price_type'})){if(String(row[field]??'')!==String(source[form]??'')){if(!changed)this.checkpoint();row[field]=String(source[form]??'');delete row._delivery_approved;this.importIssues=this.importIssues.filter(i=>!(i.key===row.key&&i.field===field));changed=true;}}});
        const mode=app.getSelectedDisplayIn();if(mode!==this.mode){if(!changed)this.checkpoint();this.mode=mode;this.importIssues=this.importIssues.filter(i=>i.field!=='mode');changed=true;}
      } else {
        const row=this.rows.find(r=>r.key===this.selectedKey);if(!row||row._deleted)return;
        for(const [field,input] of Object.entries({name:app.nameInput,type_id:app.typeSelect,parent_key:app.parentSelect,delivery_time_days:app.deliveryTimeInput,delivery_price:app.deliveryPriceInput,delivery_price_type:app.deliveryPriceType,name_pdf_artwork:app.namePdfInput})){
          if(input&&!this.locked(row,field)&&row[field]!==input.value){if(!changed)this.checkpoint();row[field]=input.value;delete row._delivery_approved;this.importIssues=this.importIssues.filter(i=>!(i.key===row.key&&i.field===field));changed=true;}
        }
      }
      if(changed){this.validationGeneration++;this.issues=[];this.update();clearTimeout(this.validationTimer);this.validationTimer=setTimeout(()=>this.validate(false),450);}
    }
    syncForm() {
      if(!this.loaded)return;this.formSync=true;const app=this.controller;
      if(this.kind==='prices') {
        const modeInput=this.q('[data-price-type]');if(modeInput)modeInput.value=this.mode;
        app.rows=this.rows.filter(r=>!r._deleted).map((r,i)=>({id:r.key,min_qty:r.min_quantity,max_qty:r.max_quantity,price:r.price,delivery_time_days:r.delivery_time_days,delivery_price:r.delivery_price,delivery_price_type:r.delivery_price_type,order:i}));app.setDisplayIn(this.mode);app.renderRows();
      } else {
        let row=this.rows.find(r=>r.key===this.selectedKey&&!r._deleted);if(!row){row=this.rows.find(r=>!r._deleted);this.selectedKey=row?.key;}
        if(row){
          if(this.formKey!==row.key){if(app.imgInput)app.imgInput.value='';if(app.pdfInput)app.pdfInput.value='';app.attachImage=false;app.attachPDF=false;app.renderServerPreviews(row);this.formKey=row.key;}
          for(const [field,input] of Object.entries({name:app.nameInput,delivery_time_days:app.deliveryTimeInput,delivery_price:app.deliveryPriceInput,delivery_price_type:app.deliveryPriceType,name_pdf_artwork:app.namePdfInput}))if(input){input.value=row[field]??'';input.disabled=this.locked(row,field);}
          for(const [field,select] of [['type_id',app.typeSelect],['parent_key',app.parentSelect]])if(select){select.innerHTML='<option value="">Select…</option>'+this.options(row,field).map(o=>`<option value="${esc(o.value)}">${esc(o.label)}</option>`).join('');select.value=row[field];select.disabled=this.locked(row,field);}
          if(app.form)app.form.style.display='grid';app.updateDeliveryUnit();
        }
      }
      this.formSync=false;
    }
    captureFile(input) {
      const kind=input.id==='variation_image'?'image':input.id==='variation_pdf'?'pdf':null;if(!kind||!this.selectedKey)return;
      this.checkpoint();
      const files={...(this.files.get(this.selectedKey)||{})};if(input.files?.[0])files[kind]=input.files[0];else delete files[kind];
      Object.keys(files).length?this.files.set(this.selectedKey,files):this.files.delete(this.selectedKey);this.update();
    }
  }
  window.SupplierSheet=SupplierSheet;
})();
