<?php
$cssTime = filemtime(__DIR__ . '/dashboard_supplier.css');
$jsTime = filemtime(__DIR__ . '/dashboard_supplier.js');
$promoflowBase = rtrim(getenv('PROMOFLOW_BASE_URL') ?: (strpos(__DIR__, '/Applications/XAMPP/') === 0 ? '/Promoflow_v1' : ''), '/');
$orderCards = [
  'pending_proof' => ['Pending Proof', 'M13 4H4v16h16v-9 M10 14l1-4 8-8 3 3-8 8z M17 4l3 3'],
  'in_production' => ['In Production', 'M3 21V4h4l1 9 6-4v4l7-4v12z M7 17h1 M12 17h1 M17 17h1'],
  'shipped' => ['Shipped', 'M3 17H2V5h13v12H8m7-9h4l3 5v4h-2m-5 0h1M8 17a2 2 0 1 1-4 0 2 2 0 1 1 4 0Zm12 0a2 2 0 1 1-4 0 2 2 0 1 1 4 0Z'],
  'delivered' => ['Delivered', 'M21 12a9 9 0 1 1-18 0 9 9 0 1 1 18 0M8 12l3 3 5-6'],
  'returns' => ['Returns', 'M9 5 3 11l6 6M3 11h12a6 6 0 0 1 6 6v2'],
];
?>
<link rel="stylesheet" href="../global/order_details/order_details.css?v=<?= filemtime(__DIR__ . '/../../global/order_details/order_details.css') ?>">
<link rel="stylesheet" href="./dashboard_supplier/dashboard_supplier.css?v=<?= $cssTime ?>">

<main class="dashboard_supplier" data-pdf-base="<?= htmlspecialchars($promoflowBase, ENT_QUOTES, 'UTF-8') ?>/view/global/vendor/pdfjs/" aria-labelledby="dashboard_supplier-title">
  <header class="ds-header">
    <div class="ds-heading">
      <p class="ds-eyebrow">Supplier workspace</p>
      <h1 id="dashboard_supplier-title">Supplier Dashboard</h1>
      <p class="ds-subtitle">Manage customer orders, production and your product catalogue.</p>
    </div>
    <div class="ds-actions">
      <button id="button_new_product" class="btn btn-primary" type="button">+ New Product</button>
      <a class="btn" href="../../view/products_supplier/index.php">View products</a>
    </div>
  </header>

  <section class="ds-grid" aria-label="Order totals">
    <?php foreach ($orderCards as $key => [$label, $icon]): ?>
      <button type="button" class="card stat" data-filter="<?= $key ?>"
              aria-controls="orders-panel" aria-pressed="<?= $key === 'pending_proof' ? 'true' : 'false' ?>">
        <span class="ds-stat-label"><?= $label ?></span>
        <span class="stat-num">—</span>
        <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round">
          <path d="<?= $icon ?>"/>
        </svg>
      </button>
    <?php endforeach; ?>
  </section>

  <section class="ds-columns ds-orders-layout" aria-label="Customer orders workspace">
    <section class="card ds-orders" aria-labelledby="supplier-orders-title">
      <header class="ds-orders-header">
        <h2 id="supplier-orders-title">Customer orders</h2>
        <button id="orders-refresh" class="ds-link" type="button">
          <svg aria-hidden="true" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <path d="M20 11a8 8 0 1 0-2 6M20 4v7h-7"/>
          </svg>
          Refresh
        </button>
      </header>
      <div class="ds-filters">
        <label class="ds-search">
          <svg aria-hidden="true" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round">
            <circle cx="10" cy="10" r="7"/><path d="m15 15 6 6"/>
          </svg>
          <input id="orders-search" type="search" maxlength="100" placeholder="Order, customer, product or SKU" aria-label="Search by order, job, customer, product or SKU">
        </label>
        <div class="ds-shortcuts" role="group" aria-label="Other order filters">
          <?php foreach (['all'=>'All orders', 'open'=>'Open', 'ordered'=>'New', 'unpaid'=>'Unpaid'] as $key => $label): ?>
          <button type="button" data-filter="<?= $key ?>" aria-pressed="false"><?= $label ?></button>
          <?php endforeach; ?>
        </div>
      </div>
      <div class="ds-tabs" role="tablist" aria-label="Order status">
        <?php foreach ($orderCards as $key => [$label]): ?>
          <button type="button" role="tab" id="tab-<?= $key ?>" data-filter="<?= $key ?>"
                  aria-controls="orders-panel" aria-selected="<?= $key === 'pending_proof' ? 'true' : 'false' ?>"
                  tabindex="<?= $key === 'pending_proof' ? 0 : -1 ?>"><?= $label ?></button>
        <?php endforeach; ?>
      </div>
      <div id="orders-panel" role="tabpanel" aria-labelledby="tab-pending_proof" tabindex="0">
      <p id="orders-feedback" role="status" hidden></p>
      <div id="orders-list" hidden>
        <div id="orders-rows"></div>
      </div>
      <div class="ds-orders-empty" id="orders-empty" role="status">
        <svg aria-hidden="true" viewBox="0 0 48 48" fill="none" width="52" height="52">
          <path d="M15 9h-4v32h26V9h-4M18 7h12v7H18zM17 23h14M17 30h10" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>
        </svg>
        <h3>Loading orders…</h3>
        <p></p>
        <button type="button" class="ds-link" id="orders-retry" hidden>Try again</button>
      </div>
      <footer class="ds-pagination" hidden>
        <span id="orders-count" role="status"></span>
        <div id="orders-pages">
          <button type="button" class="ds-link" id="orders-previous">Previous</button>
          <span id="orders-page"></span>
          <button type="button" class="ds-link" id="orders-next">Next</button>
        </div>
      </footer>
      </div>
    </section>

    <aside class="card profile" aria-labelledby="profile-title">
      <h2 id="profile-title" class="sr-only">Supplier Profile</h2>
      <div id="supplier-info" hidden>
        <div class="profile-row">
          <div class="avatar" aria-hidden="true"></div>
          <div>
            <p class="title"></p>
            <p class="muted"></p>
          </div>
        </div>
        <ul class="meta">
          <li><span>Company</span><b data-field="company_name"></b></li>
          <li><span>Country</span><b data-field="country"></b></li>
          <li><span>City</span><b data-field="city"></b></li>
        </ul>
      </div>
      <div class="quick-links">
        <a id="open-supplier-dashboard" class="btn btn-block" href="../../view/supplier_profile/index.php">Supplier Profile</a>
        <a class="btn btn-block" href="../../view/promotions_supplier/index.php">Manage Promotions</a>
        <a class="btn btn-block" href="../../view/messages/index.php">Messages</a>
      </div>
    </aside>
  </section>

  <form id="order-form" hidden>
    <div id="order-detail"></div>
    <footer class="ds-order-actions">
      <p id="order-message" role="status"></p>
      <button type="submit" id="order-save" class="btn" disabled>Save changes</button>
    </footer>
  </form>
</main>

<?php require __DIR__ . '/../../manufacturer_orders/dialog.php'; ?>
<script type="module" src="./dashboard_supplier/dashboard_supplier.js?v=<?= $jsTime ?>"></script>
