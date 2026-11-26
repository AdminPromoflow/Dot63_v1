<section id="promotion-workspace" class="promotion-workspace" data-admin="<?= $promotionAdmin ? 'true' : 'false' ?>"
  data-endpoint="<?= $promotionAdmin ? '../../controller/dot63/promotions.php' : '../../controller/promotions/supplier.php' ?>"
  data-csrf="<?= htmlspecialchars($promotionCsrf ?? '', ENT_QUOTES, 'UTF-8') ?>">
  <header class="promotion-heading">
    <div><p class="promotion-eyebrow"><?= $promotionAdmin ? 'Administration · Dot63' : 'Supplier workspace' ?></p>
      <h1><?= $promotionAdmin ? 'Supplier promotions' : 'Promotions' ?></h1>
      <p><?= $promotionAdmin ? 'Manage customer access and promotions across your suppliers.' : 'Create a little more value for your approved customers.' ?></p>
    </div>
    <button type="button" class="promotion-button secondary" id="promotion-refresh">↻ Refresh</button>
  </header>
  <?php if ($promotionAdmin): ?>
    <div class="promotion-card supplier-picker"><label for="promotion-supplier">Select supplier</label><select id="promotion-supplier" disabled><option value="">Loading suppliers…</option></select><span class="promotion-muted">Only administrators can change customer access.</span></div>
    <nav class="promotion-tabs admin-tabs" aria-label="Administration views">
      <button type="button" class="selected" data-admin-tab="access" aria-pressed="true">Customer access</button>
      <button type="button" data-admin-tab="promotions" aria-pressed="false">Promotions</button>
    </nav>
  <?php endif; ?>
  <p id="promotion-feedback" role="status" aria-live="polite"></p>
  <div class="promotion-stats">
    <article><span class="stat-icon">♙</span><div><strong id="approved-count">—</strong><span>Approved customers</span></div></article>
    <article><span class="stat-icon">%</span><div><strong id="individual-count">—</strong><span>Active customer codes</span></div></article>
    <article><span class="stat-icon">◎</span><div><strong id="all-discount">—</strong><span>All customers discount</span></div></article>
  </div>
  <?php if ($promotionAdmin): ?>
    <section id="access-panel" class="promotion-card">
      <div class="promotion-section-heading"><div><h2>Customer access</h2><p>Approve the customers this supplier can see and offer promotions to.</p></div><label class="promotion-search">Search customers<input type="search" id="access-search" placeholder="Name or email"></label></div>
      <p class="promotion-notice">Removing access also removes that customer’s individual code and blocks the supplier’s All customers code.</p>
      <div id="access-list" class="promotion-list"><p class="promotion-empty">Select a supplier to manage access.</p></div>
      <p id="access-no-results" class="promotion-empty" hidden>No customers match your search.</p>
    </section>
  <?php endif; ?>
  <section id="promotions-panel" <?= $promotionAdmin ? 'hidden' : '' ?>>
    <div class="promotion-tabs" role="tablist" aria-label="Promotion audience">
      <button type="button" id="customer-tab" role="tab" aria-selected="true" aria-controls="customer-panel" data-promo-tab="customer" class="selected">By customer</button>
      <button type="button" id="all-tab" role="tab" aria-selected="false" aria-controls="all-panel" data-promo-tab="all" tabindex="-1">All customers</button>
    </div>
    <section id="customer-panel" class="promotion-card" role="tabpanel" aria-labelledby="customer-tab">
      <div class="promotion-section-heading"><div><h2>A promotion for each customer</h2><p>Set a code with a percentage or fixed amount discount for each approved customer.</p></div><label class="promotion-search">Search approved customers<input type="search" id="customer-search" placeholder="Name or email"></label></div>
      <div class="promotion-table-head" aria-hidden="true"><span>Customer</span><span>Promotional code</span><span>Discount</span><span>Status</span><span></span></div>
      <div id="promotion-list" class="promotion-list"><p class="promotion-empty">Loading approved customers…</p></div>
      <p id="customer-no-results" class="promotion-empty" hidden>No approved customers match your search.</p>
    </section>
    <section id="all-panel" class="promotion-card" role="tabpanel" aria-labelledby="all-tab" hidden>
      <div class="promotion-section-heading"><div><span class="promotion-pill">One code · One discount</span><h2>Give everyone the same offer</h2><p>This code applies to all currently approved customers, including customers approved later.</p></div></div>
      <div class="promotion-all-layout"><form id="all-form" class="promotion-all-form">
        <label>Promotional code<input name="code" required minlength="3" maxlength="50" pattern="[A-Za-z0-9][A-Za-z0-9_-]{2,49}" placeholder="e.g. TOGETHER15" autocomplete="off"></label>
        <label>Discount type<select name="discount_type"><option value="percentage">Percentage (%)</option><option value="fixed">Fixed amount (£)</option></select></label>
        <label><span data-discount-label>Discount (%)</span><input name="discount_value" type="number" required min="0.01" max="100" step="0.01" placeholder="15"></label>
        <label class="promotion-toggle"><input name="is_active" type="checkbox" checked> Active</label>
        <button class="promotion-button" type="submit">Save for all customers</button>
      </form><aside class="promotion-all-summary"><span class="promotion-eyebrow">Shared offer</span><strong id="all-preview">0%</strong><p>off this supplier’s products</p><span id="all-audience">No approved customers yet</span><p class="promotion-muted">Customers enter the code in their shopping cart. Only one code can be used per order.</p></aside></div>
      <p id="all-empty" class="promotion-notice" hidden>Approve at least one customer in Promo Flow before creating a shared promotion.</p>
    </section>
    <p class="promotion-footer">Access is managed by the administrator in Promo Flow. Discounts apply only to this supplier’s products. Fixed amounts are in GBP (£), applied once per order and capped at the eligible subtotal.</p>
  </section>
</section>
