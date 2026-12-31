<?php
if (!class_exists('Dot63Security', false)) { http_response_code(404); exit; }
$productionAssets = 'view/manufacturer_orders/';
?>
<link rel="stylesheet" href="<?= Dot63Security::assetUrl($productionAssets.'production.css') ?>?v=<?= filemtime(__DIR__.'/production.css') ?>">
<dialog id="dispatch" aria-labelledby="dispatch-title">
  <header>
    <div><small id="dispatch-order"></small><h2 id="dispatch-title">Email manufacturer</h2></div>
    <button id="dispatch-close" type="button" aria-label="Close email">×</button>
  </header>
  <div id="dispatch-scroll">
    <section id="dispatch-select" hidden>
      <h3>1. Choose jobs</h3>
      <div id="dispatch-jobs"></div>
      <h3><label for="dispatch-maker">2. Manufacturer</label></h3>
      <select id="dispatch-maker"></select>
      <p id="dispatch-hint"></p>
      <h3>3. Information to include</h3>
      <p>Order reference, supplier, job names and quantities are included. Prices and payment details are excluded.</p>
      <div id="dispatch-fields">
        <label><input type="checkbox" value="date" checked> Order date</label>
        <label><input type="checkbox" value="sku" checked> SKU</label>
        <label><input type="checkbox" value="specifications" checked> Specifications</label>
        <label><input type="checkbox" value="artwork"> Artwork PDFs</label>
        <label><input type="checkbox" value="delivery"> Delivery address</label>
      </div>
    </section>
    <section id="dispatch-preview" hidden>
      <h3 id="dispatch-to"></h3>
      <p id="dispatch-subject"></p>
      <pre id="dispatch-body"></pre>
    </section>
    <details id="dispatch-history" hidden><summary>Send history</summary><div></div></details>
  </div>
  <footer>
    <p id="dispatch-status" role="status"></p>
    <button type="button" id="dispatch-edit" hidden>Back</button>
    <button type="button" id="dispatch-primary" disabled>Preview email</button>
  </footer>
</dialog>
<script src="<?= Dot63Security::assetUrl($productionAssets.'production.js') ?>?v=<?= filemtime(__DIR__.'/production.js') ?>" defer></script>
