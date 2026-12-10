<?php

// Absolute paths (safe)
$base = realpath(__DIR__ . '/../../view/prices/prices/');

// If the files exist, create a hash from the content; otherwise use time()
$cssPath = $base . '/prices.css';
$jsPath  = $base . '/prices.js';

$cssVer = file_exists($cssPath) ? md5_file($cssPath) : time();
$jsVer  = file_exists($jsPath)  ? md5_file($jsPath) : time();
?>
<link rel="stylesheet" href="../../view/prices/prices/prices.css?v=<?= $cssVer ?>">

<main class="create_product" aria-labelledby="it-title">

  <h1 id="it-title" class="sr-only">Create Product — Items</h1>

  <!-- Tabs -->
  <?php include "../../view/global/header_add_product/header_add_product.php" ?>

  <section class="cp-card cp-section" id="variation_decision_section" aria-labelledby="cp-var-decision-title">
    <header class="cp-card-header">
      <h2 id="cp-var-decision-title">Variations</h2>
    </header>

    <div class="cp-decision">
      <div class="cp-choice">
        <div class="cp-choice-body">
          <div class="cp-actions cp-actions-decision" style="gap:6px; position:relative;">
            <button class="btn btn-ghost" id="menu_btn" type="button" aria-haspopup="true" aria-expanded="false">
              Select variation ▾
            </button>

            <ul
              id="menu_list"
              class="cp-menu-list"
              hidden
              style="position:absolute; right:0; top:110%; list-style:none; margin:0; padding:6px; background:#fff; border:1px solid var(--border); border-radius:12px; box-shadow:var(--shadow); min-width:240px; max-height:260px; overflow:auto;"
            >
              <li>Loading…</li>
            </ul>
          </div>
        </div>
      </div>
    </div>
  </section>

  <section class="cp-card cp-section" aria-labelledby="cp-pr-title">
    <header class="cp-card-header">
      <h2 id="cp-pr-title">Prices</h2>
    </header>

    <!-- Main form -->
    <form id="variationPricesForm" class="cp-form" autocomplete="off" novalidate>
      <div class="cp-field cp-field-full">
        <label class="cp-inline-label" id="display_in_label">Price type</label>

        <div class="cp-display-switch" role="radiogroup" aria-labelledby="display_in_label">
          <label class="cp-radio-card">
            <input type="radio" name="display_in" value="prices" checked>
            <span>Base price per unit</span>
          </label>

          <label class="cp-radio-card">
            <input type="radio" name="display_in" value="variation">
            <span>Extra per unit</span>
          </label>
          <label class="cp-radio-card">
            <input type="radio" name="display_in" value="one_off">
            <span>Extra per design</span>
          </label>
        </div>

        <small class="cp-hint">
          Applies to this variation. Extras can be negative. Extra per design is charged once per order line, regardless of quantity.
        </small>
      </div>

      <div class="cp-field cp-field-full">
        <div class="cp-actions">
          <button type="button" class="btn" id="add_price">+ Add price</button>
        </div>

        <!-- Dynamic list of price rows -->
        <div id="prices_list" class="cp-list cp-list-onecol" aria-live="polite" aria-relevant="additions removals"></div>

        <small class="cp-hint">
          Add price rows. Each row spans the full width and includes only: Min qty, Max qty, Price.
        </small>
      </div>
    </form>
  </section>

  <div class="cp-footer">
    <button id="btn_back_prices" class="btn-back" type="button" aria-label="Back to Items">
      ← Back
    </button>
    <button class="btn btn-danger" type="button" id="reset_form">Reset</button>

    <div class="cp-footer-actions">
      <button class="btn btn-primary" type="submit" id="save_prices" form="variationPricesForm">Save</button>
      <button class="btn" id="next_prices" type="button">Save & Next</button>
    </div>
  </div>
</main>

<?php include __DIR__ . '/../../global/supplier_sheet/assets.php'; ?>
<script src="../../view/prices/prices/prices.js?v=<?= $jsVer ?>" defer></script>
