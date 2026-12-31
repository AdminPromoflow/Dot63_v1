<?php
$cssTime = filemtime(__DIR__ . '/dashboard_supplier.css');
$jsTime = filemtime(__DIR__ . '/dashboard_supplier.js');
$orderCards = [
  'all' => ['All orders', 'M5 5h14v16H5z M9 3h6v4H9z M9 12h6 M9 16h4'],
  'open' => ['Open orders', 'M21 12a9 9 0 1 1-18 0 9 9 0 1 1 18 0 M12 7v5l3 2'],
  'pending_proof' => ['Pending proofs', 'M13 4H4v16h16v-9 M10 14l1-4 8-8 3 3-8 8z M17 4l3 3'],
  'in_production' => ['In production', 'M3 21V4h4l1 9 6-4v4l7-4v12z M7 17h1 M12 17h1 M17 17h1'],
];
?>
<link rel="stylesheet" href="./dashboard_supplier/dashboard_supplier.css?v=<?= $cssTime ?>">

<main class="dashboard_supplier" aria-labelledby="dashboard_supplier-title">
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

  <section class="ds-grid" aria-label="Filter by order status">
    <?php foreach ($orderCards as $key => [$label, $icon]): ?>
      <button type="button" class="card stat" data-filter="<?= $key ?>" aria-pressed="<?= $key === 'all' ? 'true' : 'false' ?>">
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
        <select id="orders-filter" aria-label="Filter orders">
          <option value="all">All orders</option>
          <option value="open">Open orders</option>
          <option value="ordered">New orders</option>
          <option value="pending_proof">Pending proofs</option>
          <option value="in_production">In production</option>
          <option value="shipped">Shipped</option>
          <option value="delivered">Delivered</option>
          <option value="unpaid">Payment unconfirmed</option>
        </select>
      </div>
      <p id="orders-feedback" role="status" hidden></p>
      <table class="ds-orders-table" hidden>
        <caption class="sr-only">Your orders, newest first. Subtotals cover only your products before order discounts and shipping.</caption>
        <thead>
          <tr>
            <th scope="col">Order</th>
            <th scope="col">Customer</th>
            <th scope="col">Product</th>
            <th scope="col">Status</th>
            <th scope="col">Subtotal</th>
            <th scope="col"><span class="sr-only">Actions</span></th>
          </tr>
        </thead>
        <tbody id="orders-rows"></tbody>
      </table>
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

  <dialog id="order-dialog" aria-labelledby="order-title">
    <form id="order-form">
      <header class="ds-dialog-head">
        <h2 id="order-title">Order details</h2>
        <button type="button" class="ds-link" data-close aria-label="Close order" autofocus>×</button>
      </header>
      <div id="order-detail"></div>
      <footer class="ds-dialog-footer">
        <p id="order-message" role="status"></p>
        <button type="button" class="btn" data-close>Close</button>
        <button type="submit" id="order-save" class="btn" disabled>Save changes</button>
      </footer>
    </form>
  </dialog>
</main>

<?php require __DIR__ . '/../../manufacturer_orders/dialog.php'; ?>
<script src="./dashboard_supplier/dashboard_supplier.js?v=<?= $jsTime ?>"></script>
