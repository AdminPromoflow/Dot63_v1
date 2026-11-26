(() => {
  const root = document.getElementById('promotion-workspace');
  if (!root) return;
  const admin = root.dataset.admin === 'true';
  if (admin) document.addEventListener('DOMContentLoaded', () => {
    if (window.matchMedia('(max-width: 900px)').matches) document.getElementById('sidebar-close')?.click();
  });
  const el = id => document.getElementById(id);
  const money = new Intl.NumberFormat('en-GB', { style: 'currency', currency: 'GBP' });
  const discountText = (type, value) => type === 'fixed' ? money.format(Number(value) || 0) : `${Number(value) || 0}%`;
  const state = { customers: [], all: null, access: [], supplierId: '', busy: false, ready: false };
  const node = (tag, text, className) => {
    const item = document.createElement(tag);
    if (text !== undefined) item.textContent = text;
    if (className) item.className = className;
    return item;
  };
  const feedback = (message = '', error = false) => {
    el('promotion-feedback').textContent = message;
    el('promotion-feedback').classList.toggle('error', error);
  };
  async function request(action, data = {}) {
    const response = await fetch(root.dataset.endpoint, {
      method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ action, supplier_id: state.supplierId, _csrf: root.dataset.csrf, ...data })
    });
    let result;
    try { result = await response.json(); } catch { throw new Error('The server could not complete the request. Please refresh and try again.'); }
    if (!response.ok || !result.success) throw new Error(result.error || result.message || 'The request failed. Please try again.');
    return result;
  }
  function lock(busy) {
    state.busy = busy;
    root.setAttribute('aria-busy', String(busy));
    root.querySelectorAll('input, select, button').forEach(control => { control.disabled = busy; });
    if (!busy) {
      el('all-form').querySelectorAll('input, select, button').forEach(control => { control.disabled = !state.ready || !state.customers.length; });
      root.querySelectorAll('.promotion-row input, .promotion-row select, .promotion-row button, .access-row input').forEach(control => { control.disabled = !state.ready; });
    }
  }
  function person(customer) {
    const holder = node('div', undefined, 'promotion-person');
    holder.append(node('span', (customer.name || customer.email || 'C').slice(0, 1).toUpperCase(), 'promotion-avatar'));
    const details = node('div');
    details.append(node('strong', customer.name || 'Customer'), node('small', customer.email || 'No email address'));
    holder.append(details);
    return holder;
  }
  function field(label, name, type, value, customerId) {
    const wrapper = node('label');
    wrapper.append(node('span', label, 'field-label'));
    const input = node('input');
    Object.assign(input, { name, type, required: true, value: value ?? '' });
    input.setAttribute('aria-label', `${label} for customer ${customerId}`);
    if (type === 'number') Object.assign(input, { min: '0.01', max: '100', step: '0.01', placeholder: '10' });
    else Object.assign(input, { minLength: 3, maxLength: 50, pattern: '[A-Za-z0-9][A-Za-z0-9_-]{2,49}', placeholder: 'e.g. WELCOME10', autocomplete: 'off' });
    wrapper.append(input);
    return wrapper;
  }
  function toggle(label, checked) {
    const wrapper = node('label', undefined, 'promotion-toggle');
    const input = node('input');
    Object.assign(input, { name: 'is_active', type: 'checkbox', checked });
    wrapper.append(input, node('span', label));
    return wrapper;
  }
  function updateDiscount(form) {
    const fixed = form.elements.discount_type.value === 'fixed';
    const label = fixed ? 'Discount (£)' : 'Discount (%)';
    form.querySelector('[data-discount-label]').textContent = label;
    const input = form.elements.discount_value;
    input.max = fixed ? '99999999.99' : '100';
    input.setAttribute('aria-label', form.dataset.customerId ? `${label} for customer ${form.dataset.customerId}` : label);
  }
  function discountFields(customer) {
    const holder = node('div', undefined, 'promotion-discount');
    const wrapper = node('label');
    wrapper.append(node('span', 'Discount type', 'field-label'));
    const select = node('select');
    select.name = 'discount_type';
    select.setAttribute('aria-label', `Discount type for customer ${customer.customer_id}`);
    [['percentage', 'Percentage (%)'], ['fixed', 'Fixed amount (£)']].forEach(([value, label]) => {
      const option = node('option', label); option.value = value; select.append(option);
    });
    select.value = customer.discount_type || 'percentage';
    wrapper.append(select);
    const amount = field('Discount (%)', 'discount_value', 'number', customer.discount_value ?? customer.discount_percentage, customer.customer_id);
    amount.querySelector('span').dataset.discountLabel = '';
    holder.append(wrapper, amount);
    return holder;
  }
  function accept(result) {
    const data = admin ? result.promotions : result;
    state.customers = data.customers;
    state.all = data.all;
    if (admin) state.access = result.customers;
    state.ready = true;
    stats();
  }
  function stats() {
    el('approved-count').textContent = String(state.customers.length);
    el('individual-count').textContent = String(state.customers.filter(c => c.code && Number(c.is_active)).length);
    el('all-discount').textContent = state.all && Number(state.all.is_active) ? discountText(state.all.discount_type, state.all.discount_value ?? state.all.discount_percentage) : 'Off';
    el('all-audience').textContent = `${state.customers.length} approved customer${state.customers.length === 1 ? '' : 's'}`;
    el('all-empty').hidden = state.customers.length > 0;
  }
  function render() {
    const list = el('promotion-list');
    list.replaceChildren();
    if (!state.customers.length) list.append(node('p', 'No approved customers yet. An administrator must grant customer access in Promo Flow before you can create promotions.', 'promotion-empty'));
    state.customers.forEach(customer => {
      const form = node('form', undefined, 'promotion-row');
      form.dataset.search = `${customer.name || ''} ${customer.email || ''}`.toLowerCase();
      form.dataset.customerId = customer.customer_id;
      form.append(person(customer), field('Promotional code', 'code', 'text', customer.code, customer.customer_id),
        discountFields(customer),
        toggle('Active', customer.code ? Boolean(Number(customer.is_active)) : true));
      const save = node('button', 'Save', 'promotion-button');
      save.type = 'submit';
      save.setAttribute('aria-label', `Save promotion for ${customer.name || customer.email || 'customer'}`);
      form.append(save);
      updateDiscount(form);
      form.elements.discount_type.addEventListener('change', () => updateDiscount(form));
      form.addEventListener('submit', event => { event.preventDefault(); savePromotion(form, customer.customer_id); });
      list.append(form);
    });
    const form = el('all-form');
    form.elements.code.value = state.all?.code || '';
    form.elements.discount_type.value = state.all?.discount_type || 'percentage';
    form.elements.discount_value.value = state.all?.discount_value ?? state.all?.discount_percentage ?? '';
    form.elements.is_active.checked = state.all ? Boolean(Number(state.all.is_active)) : true;
    preview();
    if (admin) renderAccess();
    filter('customer');
  }
  async function savePromotion(form, customerId = null) {
    if (state.busy || !form.reportValidity()) return;
    const data = {
      scope: customerId === null ? 'all' : 'customer', customer_id: customerId,
      code: form.elements.code.value, discount_type: form.elements.discount_type.value,
      discount_value: form.elements.discount_value.value,
      is_active: form.elements.is_active.checked
    };
    lock(true); feedback('Saving promotion…');
    try {
      accept(await request(admin ? 'save_promotion' : 'save', data));
      form.elements.code.value = data.code.trim().toUpperCase();
      feedback(data.is_active ? 'Promotion saved. Customers can use this code in their shopping cart.' : 'Promotion saved as inactive.');
    } catch (error) { feedback(error.message, true); }
    finally { lock(false); }
  }
  function renderAccess() {
    const list = el('access-list');
    list.replaceChildren();
    if (!state.access.length) list.append(node('p', 'No customers have registered in Dot63 yet.', 'promotion-empty'));
    state.access.forEach(customer => {
      const row = node('div', undefined, 'access-row');
      row.dataset.search = `${customer.name || ''} ${customer.email || ''}`.toLowerCase();
      const label = toggle(Number(customer.approved) ? 'Approved' : 'Not approved', Boolean(Number(customer.approved)));
      const input = label.querySelector('input');
      input.setAttribute('aria-label', `Approve access for ${customer.name || customer.email || 'customer'}`);
      input.addEventListener('change', async () => {
        const approved = input.checked;
        if (state.busy) return;
        lock(true); feedback('Saving customer access…');
        try {
          accept(await request('set_access', { customer_id: customer.customer_id, approved }));
          render();
          feedback(approved ? 'Customer access approved. The customer is now available in Dot63.' : 'Customer access removed. Their individual promotion has been removed.');
        } catch (error) { input.checked = !approved; feedback(error.message, true); }
        finally { lock(false); }
      });
      row.append(person(customer), label);
      list.append(row);
    });
    filter('access');
  }
  function filter(type) {
    const query = el(`${type}-search`).value.trim().toLowerCase();
    const list = el(type === 'access' ? 'access-list' : 'promotion-list');
    const rows = [...list.querySelectorAll('[data-search]')];
    rows.forEach(row => { row.hidden = !row.dataset.search.includes(query); });
    el(`${type}-no-results`).hidden = !rows.length || rows.some(row => !row.hidden);
  }
  function preview() {
    const form = el('all-form');
    updateDiscount(form);
    el('all-preview').textContent = discountText(form.elements.discount_type.value, form.elements.discount_value.value);
  }
  async function load(initial = false) {
    if (state.busy) return;
    state.ready = false;
    lock(true); feedback('Loading promotion workspace…');
    // Clear the previous supplier immediately; a failed load must not leave editable stale records.
    el('promotion-list').replaceChildren(node('p', 'Loading approved customers…', 'promotion-empty'));
    if (admin) el('access-list').replaceChildren(node('p', 'Loading customer access…', 'promotion-empty'));
    try {
      if (admin && (initial || !el('promotion-supplier').options.length || !state.supplierId)) {
        const result = await request('suppliers');
        const select = el('promotion-supplier');
        select.replaceChildren();
        result.suppliers.forEach(supplier => {
          const option = node('option', supplier.company_name || supplier.contact_name || supplier.email || `Supplier ${supplier.supplier_id}`);
          option.value = supplier.supplier_id;
          select.append(option);
        });
        state.supplierId = select.value;
        if (!state.supplierId) throw new Error('No suppliers have registered in Dot63 yet.');
      }
      accept(await request('list'));
      render(); feedback();
    } catch (error) {
      state.customers = []; state.access = []; state.all = null; stats();
      el('promotion-list').replaceChildren(node('p', 'The customer list is unavailable. Use Refresh to try again.', 'promotion-empty'));
      if (admin) el('access-list').replaceChildren(node('p', 'The customer list is unavailable. Use Refresh to try again.', 'promotion-empty'));
      el('all-form').reset(); preview(); feedback(error.message, true);
    } finally { lock(false); }
  }
  root.querySelectorAll('[data-promo-tab]').forEach(button => {
    button.addEventListener('click', () => {
      root.querySelectorAll('[data-promo-tab]').forEach(tab => {
        const selected = tab === button;
        tab.classList.toggle('selected', selected);
        tab.setAttribute('aria-selected', String(selected)); tab.tabIndex = selected ? 0 : -1;
        el(`${tab.dataset.promoTab}-panel`).hidden = !selected;
      });
    });
    button.addEventListener('keydown', event => {
      if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;
      event.preventDefault();
      const target = event.key === 'Home' ? el('customer-tab') : event.key === 'End' ? el('all-tab') : button === el('all-tab') ? el('customer-tab') : el('all-tab');
      target.click(); target.focus();
    });
  });
  root.querySelectorAll('[data-admin-tab]').forEach(button => button.addEventListener('click', () => {
    root.querySelectorAll('[data-admin-tab]').forEach(tab => {
      tab.classList.toggle('selected', tab === button); tab.setAttribute('aria-pressed', String(tab === button));
    });
    el('access-panel').hidden = button.dataset.adminTab !== 'access';
    el('promotions-panel').hidden = button.dataset.adminTab !== 'promotions';
  }));
  el('customer-search').addEventListener('input', () => filter('customer'));
  el('access-search')?.addEventListener('input', () => filter('access'));
  el('promotion-supplier')?.addEventListener('change', event => { state.supplierId = event.target.value; load(); });
  el('all-form').addEventListener('submit', event => { event.preventDefault(); savePromotion(event.target); });
  el('all-form').elements.discount_value.addEventListener('input', preview);
  el('all-form').elements.discount_type.addEventListener('change', preview);
  el('promotion-refresh').addEventListener('click', () => load());
  load(true);
})();
