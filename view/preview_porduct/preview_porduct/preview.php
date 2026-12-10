<?php

// [Supplier 2] index.php llegó a este archivo para construir el contenido específico del preview.
// [Supplier 2.1] Estas rutas indican qué CSS y qué módulo JavaScript debe recibir el navegador.
// Promoflow includes this same template, using its review coordinator and Dot63 assets.
$previewAssetBase = rtrim($previewAssetBase ?? '../..', '/');
$isReview = ($previewMode ?? 'supplier') === 'review';
$cssPath = $previewAssetBase . '/view/preview_porduct/preview_porduct/preview.css';
$sharedEntryPath = $previewAssetBase . '/view/preview_porduct/preview_porduct/preview_logic.js';
$entryPath = $previewEntryPath ?? $sharedEntryPath;
$cssFile = __DIR__ . '/preview.css';
$customerCssTime = filemtime(dirname(__DIR__, 2) . '/preview_product_customers/preview_porduct/preview.css');

// [Supplier 2.2] Todos estos módulos forman una sola funcionalidad. Si cambia cualquiera,
// se actualiza la versión del entry point para evitar que el navegador use lógica antigua de caché.
$moduleFiles = [
  dirname(__DIR__, 2) . '/global/delivery_options/common_delivery.js',
  dirname(__DIR__, 2) . '/preview_product_customers/preview_porduct/preview_store.js',
  dirname(__DIR__, 2) . '/preview_product_customers/prices/prices.js',
  dirname(__DIR__, 2) . '/preview_product_customers/variations/variations.js',
  dirname(__DIR__, 2) . '/global/quantity_selector/quantity_selector.js',
  __DIR__ . '/preview_logic.js',
  __DIR__ . '/preview_api.js',
  __DIR__ . '/preview_store.js',
  __DIR__ . '/preview.js',
  dirname(__DIR__) . '/images/images.js',
  dirname(__DIR__) . '/items/items.js',
  dirname(__DIR__) . '/artwork/artwork.js',
  dirname(__DIR__) . '/prices/prices.js',
  dirname(__DIR__) . '/variations/variations.js',
];

$cssTime = is_file($cssFile) ? filemtime($cssFile) : '1';
$entryTime = $previewEntryVersion ?? 1;
foreach ($moduleFiles as $moduleFile) {
  if (is_file($moduleFile)) {
    $entryTime = max($entryTime, filemtime($moduleFile));
  }
}
?>

<!-- [Supplier 2.3] El navegador carga los estilos del preview con su versión actual. -->
<link rel="stylesheet" href="<?= htmlspecialchars($previewAssetBase) ?>/view/preview_product_customers/preview_porduct/preview.css?v=<?= $customerCssTime ?>">
<link rel="stylesheet" href="<?= htmlspecialchars($cssPath) ?>?v=<?= $cssTime ?>">

<!-- [Supplier 2.4] Se entrega primero una estructura vacía; JavaScript la llenará con datos seguros del servidor. -->
<main id="preview_app" data-preview-mode="<?= $isReview ? 'review' : 'supplier' ?>" data-shared-module="<?= htmlspecialchars($sharedEntryPath) ?>?v=<?= $entryTime ?>" class="supplier-preview supplier-product-preview" aria-labelledby="sp-title">
  <!-- [Supplier 2.4.1] Este estado permanece visible mientras se buscan el producto y sus opciones. -->
  <section id="preview_loading" class="preview-state preview-state--loading" aria-live="polite">
    <span class="preview-spinner" aria-hidden="true"></span>
    <div>
      <strong>Preparing your product preview</strong>
      <span>Loading the product, variations and pricing…</span>
    </div>
  </section>

  <!-- [Supplier 2.4.2] Si falta el SKU, expira la sesión o falla el servidor, se muestra este bloque. -->
  <section id="preview_fatal" class="preview-state preview-state--error" hidden role="alert">
    <span class="preview-state-icon" aria-hidden="true">!</span>
    <div>
      <strong>Preview unavailable</strong>
      <span id="preview_fatal_message">The product preview could not be loaded.</span>
      <a id="preview_login_link" class="btn btn-secondary btn-compact" href="<?= $isReview ? '../../view/login/index.php' : '../../view/log_inSupplier/index.php' ?>" hidden>
        Sign in again
      </a>
    </div>
  </section>

  <!-- [Supplier 2.4.3] El contenido real empieza oculto y se muestra cuando termina la carga inicial. -->
  <div id="preview_content" class="preview-shell" hidden>
    <header class="preview-toolbar">
      <div class="preview-mode">
        <span class="preview-mode-icon" aria-hidden="true">◎</span>
        <div>
          <strong>Customer preview</strong>
          <span>This is how customers will see the configured product.</span>
        </div>
      </div>

      <div class="preview-actions">
        <button type="button" class="btn btn-secondary" id="btn_back_edit">
          <?= $isReview ? 'Back to Dashboard' : 'Back to editing' ?>
        </button>
        <?php if ($isReview): ?>
        <button type="button" class="btn btn-secondary" id="btn_msn_supplier">Message Supplier</button>
        <?php endif; ?>
        <button type="button" class="btn btn-primary" id="btn_publish" disabled>
          <span class="btn-label"><?= $isReview ? 'Approve status change' : 'Submit for approval' ?></span>
          <span class="btn-spinner" aria-hidden="true"></span>
        </button>
      </div>
    </header>

    <?php if ($isReview): ?>
    <div id="approval_status_summary" class="preview-notice" data-tone="info" role="status"></div>
    <?php endif; ?>
    <div id="preview_notice" class="preview-notice" data-tone="info" hidden role="status"></div>

    <nav class="sp-breadcrumbs" aria-label="Product breadcrumb">
      <ol id="sp_breadcrumbs" class="crumbs"></ol>
    </nav>

    <!-- [Supplier 2.4.4] Los módulos llenan estas tres zonas: galería, configuración y resumen. -->
    <section class="preview-layout">
      <aside class="preview-gallery-card" aria-label="Product media">
        <div class="preview-gallery-stage">
          <button id="gallery_previous" type="button" class="gallery-arrow gallery-arrow--previous" aria-label="Previous image">
            <span aria-hidden="true">←</span>
          </button>

          <div id="wrap-images-group" class="preview-gallery-media" aria-live="polite"></div>

          <button id="gallery_next" type="button" class="gallery-arrow gallery-arrow--next" aria-label="Next image">
            <span aria-hidden="true">→</span>
          </button>
        </div>

        <div id="sp_thumbs" class="sp-thumbs" aria-label="Product image thumbnails"></div>
        <p class="gallery-hint">Move over an image to inspect the details.</p>
      </aside>

      <article class="preview-product-card">
        <header class="product-heading">
          <div class="product-heading-topline">
            <span id="sp_category" class="sp-category"></span>
            <span id="product_status" class="status-pill" data-tone="draft">Draft</span>
          </div>

          <h1 id="sp-title" class="sp-title">Untitled product</h1>
          <p id="sp_subtitle" class="sp-subtitle"></p>

          <div class="product-meta">
            <span>By <strong id="sp-brand"></strong></span>
            <span class="meta-divider" aria-hidden="true"></span>
            <span>SKU <strong id="product_sku"></strong></span>
          </div>

          <div class="sp-price-main" aria-label="Selected unit price">
            <span class="sp-price-symbol">£</span>
            <strong id="sp_price" class="sp-price">—</strong>
            <span id="sp_unit_hint" class="sp-unit-hint">Pricing not configured</span>
          </div>
        </header>

        <section class="config-section" aria-labelledby="variations_heading">
          <div class="section-heading">
            <div>
              <span class="section-kicker">Configuration</span>
              <h2 id="variations_heading">Product options</h2>
            </div>
            <span class="section-helper">A default option is selected for each variation type.</span>
          </div>

          <div id="wrap-variations-group" class="variations-stack"></div>
          <div id="variations_empty" class="preview-empty" hidden>
            <strong>No variations configured</strong>
            <span>Add customer-selectable variations in the product editor.</span>
          </div>
        </section>

        <section class="config-section" aria-labelledby="pricing_heading">
          <div class="section-heading">
            <div>
              <span class="section-kicker">Quantity</span>
              <h2 id="pricing_heading">Price tiers</h2>
            </div>
            <strong id="var_label_quantity" class="selection-summary">Select a price tier</strong>
          </div>

          <div id="wrap-prices-group" class="price-tiers"></div>
          <?php include dirname(__DIR__, 2) . "/global/quantity_selector/quantity_selector.php"; ?>
          <div id="prices_empty" class="preview-empty" hidden>
            <strong>Pricing is not configured</strong>
            <span>Add at least one quantity and price range before submitting.</span>
          </div>
        </section>

        <section id="items_section" class="config-section" aria-labelledby="items_heading" hidden>
          <div class="section-heading">
            <div>
              <span class="section-kicker">Details</span>
              <h2 id="items_heading">What customers should know</h2>
            </div>
          </div>
          <div id="wrap-items-group" class="items-grid"></div>
        </section>

        <section class="config-section product-description" aria-labelledby="description_heading">
          <div class="section-heading">
            <div>
              <span class="section-kicker">Overview</span>
              <h2 id="description_heading">Product description</h2>
            </div>
          </div>
          <p id="sp_desc" class="sp-desc"></p>
        </section>
      </article>

      <aside class="preview-sidebar">


        <section class="buybox" aria-labelledby="summary_heading">
          <div class="buybox-header">
            <span class="section-kicker">Customer summary</span>
            <h2 id="summary_heading">Order estimate</h2>
          </div>

          <dl class="price-summary">
            <div>
              <dt>Unit price</dt>
              <dd id="bb_unit">—</dd>
            </div>
            <div>
              <dt>Quantity</dt>
              <dd id="bb_unit_quantity">—</dd>
            </div>
            <div>
              <dt>Base subtotal</dt>
              <dd id="bb_unit_total">—</dd>
            </div>
            <div>
              <dt id="bb_extra_label">Extras per unit</dt>
              <dd id="bb_extra_unit">—</dd>
            </div>
            <div>
              <dt>Extras quantity</dt>
              <dd id="bb_extra_quantity">—</dd>
            </div>
            <div>
              <dt>Extras subtotal</dt>
              <dd id="bb_extra_total">—</dd>
            </div>
          </dl>

          <?php include dirname(__DIR__, 2) . "/global/delivery_options/delivery_options.php"; ?>

          <dl class="price-summary" aria-live="polite" aria-atomic="true">
            <div>
              <dt>Delivery surcharge <span id="bb_delivery_percentage">(+0%)</span></dt>
              <dd id="bb_delivery_surcharge">—</dd>
            </div>
            <div class="price-summary-total">
              <dt>Estimated total</dt>
              <dd id="bb_total">—</dd>
            </div>
          </dl>

          <p class="preview-only-note">
            Checkout actions are disabled in <?= $isReview ? 'review' : 'supplier preview' ?> mode.
          </p>
          <div class="purchase-actions" aria-label="Purchase actions">
            <button type="button" class="btn btn-primary purchase-button" disabled>addToCart</button>
            <button type="button" class="btn btn-secondary purchase-button" disabled>Buy now</button>
          </div>
        </section>
      </aside>
    </section>

    <!-- [Supplier 2.4.5] Esta sección solo aparece si la ruta seleccionada tiene archivos de artwork. -->
    <section id="artwork_section" class="artwork-section" aria-labelledby="artwork_heading" hidden>
      <div class="section-heading">
        <div>
          <span class="section-kicker">Production assets</span>
          <h2 id="artwork_heading">Artwork templates</h2>
        </div>
        <span class="section-helper">Templates update with the selected options.</span>
      </div>
      <div id="wrap-artworks-group" class="artwork-grid"></div>
    </section>
    <details class="readiness-card supplier-readiness">
      <summary>Product checklist</summary>
      <p id="readiness_summary" class="readiness-summary"></p>
      <ul id="readiness_list" class="readiness-list"></ul>
    </details>
  </div>
</main>

<!-- [Supplier 2.5] Al final se ejecuta preview_logic.js como módulo; desde allí continúa el paso 3. -->
<script type="module" src="<?= htmlspecialchars($entryPath) ?>?v=<?= $entryTime ?>"></script>
