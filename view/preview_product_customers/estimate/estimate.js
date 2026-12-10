const { commonDelivery, variationExtras } = await import(new URL(
  "../../global/delivery_options/common_delivery.js" + new URL(import.meta.url).search, import.meta.url
));

// Called only by Download PDF. Copy the selection before any asynchronous work,
// so later clicks in the configurator cannot change a download already requested.
export function captureSelection(store, variations, sku, {requirePrice = true} = {}) {
  if (variations.requestControllers.size) {
    throw new Error("The product options are still loading. Please try again once they finish.");
  }
  const groups = Array.from(variations.root?.querySelectorAll(".wrap-variations[data-group-key]") || []);
  const entries = store.getSelectedEntries();
  if (!store.product || !store.rootVariation || groups.some(group => !store.getGroupSelection(group.dataset.groupKey))) {
    throw new Error("Please complete your product options before downloading the estimate.");
  }
  if (store.getSelectedRows().some(row => !variations.nodeCache.has(String(row.variation.variation_id)))) {
    throw new Error("Some product options could not be loaded. Please reload the product before downloading the estimate.");
  }
  const snapshot = structuredClone({
    product: {name: store.product.name, sku: store.product.sku || sku, supplier: store.product.supplier_name},
    quantity: store.selectedQuantity,
    basePrice: store.selectedPrice,
    priceId: store.selectedPriceId,
    deliveryOption: store.selectedDelivery,
    catalog: store.deliveryCatalog,
    rootVariationId: Number(store.rootVariation.variation.variation_id),
    variationIds: [...new Set(store.getSelectedVariationIds())],
    options: entries.map(entry => {
      const variation = entry.row.variation;
      const group = groups.find(item => item.dataset.groupKey === entry.groupKey);
      return {
        id: Number(variation.variation_id),
        type: group?.dataset.typeName || variation.type_name || "Option",
        name: variation.name || "Option",
        mode: variation.price_display_mode || "prices"
      };
    }),
    createdAt: new Date().toISOString()
  });
  if (requirePrice && (!Number.isSafeInteger(snapshot.quantity) || snapshot.quantity <= 0
      || !Number.isFinite(snapshot.basePrice) || snapshot.basePrice < 0
      || !Number.isSafeInteger(snapshot.priceId) || snapshot.priceId <= 0)) {
    throw new Error("Please select a quantity with an available price before downloading the estimate.");
  }
  return snapshot;
}

export function calculateEstimate(snapshot, result) {
  const prices = new Map((result.prices || []).map(row => [Number(row.variation_id), Number(row.price)]));
  const pricedIds = new Set((result.priced_variation_ids || []).map(Number));
  const options = snapshot.options.map(option => {
    let extra = 0;
    if (["variation", "one_off"].includes(option.mode)) {
      if (pricedIds.has(option.id) && !prices.has(option.id)) {
        throw new Error(`The option "${option.name}" has no price for this quantity. Please choose an available option.`);
      }
      extra = prices.has(option.id) ? prices.get(option.id) : 0;
      if (!Number.isFinite(extra)) throw new Error("An option price could not be calculated. Please try again.");
    }
    return {...option, extra, total: extra * (option.mode === "one_off" ? 1 : snapshot.quantity)};
  });
  const extrasPerUnit = options.reduce((sum, option) => sum + (option.mode === "one_off" ? 0 : option.extra), 0);
  const extrasPerDesign = options.reduce((sum, option) => sum + (option.mode === "one_off" ? option.extra : 0), 0);
  const baseTotal = snapshot.basePrice * snapshot.quantity;
  const extrasTotal = extrasPerUnit * snapshot.quantity + extrasPerDesign;
  // Use the same pence rounding and delivery policy as the on-screen estimate.
  const subtotalPence = Math.round((baseTotal + extrasTotal) * 100);
  const delivery = commonDelivery(snapshot.catalog, snapshot.variationIds, snapshot.priceId, snapshot.quantity, subtotalPence);
  const chosen = delivery.options.find(option => String(option.key ?? option.days) === String(snapshot.deliveryOption));
  if (delivery.configured && !chosen) {
    throw new Error("Please select an available delivery option before downloading the estimate.");
  }
  const totalPence = subtotalPence + (chosen?.pence || 0);
  if (!Number.isSafeInteger(totalPence) || totalPence < 0) throw new Error("This quantity cannot be priced. Please choose a smaller quantity.");
  return {
    ...snapshot, options, baseTotal, extrasPerUnit, extrasPerDesign, extrasTotal,
    delivery: chosen || null,
    deliveryTotal: (chosen?.pence || 0) / 100,
    total: totalPence / 100
  };
}

export class CustomerEstimate {
  constructor(options) {
    Object.assign(this, options);
    this.button = document.getElementById("download_estimate_pdf");
    this.costButton = document.getElementById("download_all_costs_pdf");
    this.status = document.getElementById("estimate_download_status");
    this.pending = false;
    // No selection-change listeners: neither PDF assets nor documents are
    // generated until the customer explicitly requests this download.
    this.button?.addEventListener("click", () => this.download());
    this.costButton?.addEventListener("click", () => this.downloadQuantityPrices());
  }

  async download() {
    if (this.pending) return;
    try {
      const snapshot = captureSelection(this.store, this.variations, this.getSku());
      this.setPending(true, this.button);
      this.showStatus("Preparing the estimate for your selected options.");
      const extras = variationExtras(snapshot.catalog, snapshot.variationIds, snapshot.quantity)
        || await this.prices.makeRequest(this.prices.api.previewUrl, {
          action: this.prices.variationPricesAction,
          sku: snapshot.product.sku,
          ids: snapshot.variationIds,
          quantity: snapshot.quantity
        }, {requireSuccess: true});
      const estimate = calculateEstimate(snapshot, extras);
      const { downloadEstimatePdf } = await import(new URL(
        "./estimate_pdf.js" + new URL(import.meta.url).search, import.meta.url
      ));
      await downloadEstimatePdf(estimate);
      this.showStatus("Your PDF is ready. Download again to include any new selections.");
    } catch (error) {
      this.showStatus(error.message || "The PDF could not be downloaded. Please try again.", "error");
    } finally {
      this.setPending(false);
    }
  }

  async downloadQuantityPrices() {
    if (this.pending) return;
    try {
      const snapshot = captureSelection(this.store, this.variations, this.getSku(), {requirePrice: false});
      this.setPending(true, this.costButton);
      this.showStatus("Preparing quantity prices for your selected options.");
      // Freeze the selected IDs before requesting prices. The current quantity
      // does not limit a document that lists every tier of this configuration.
      const [{buildCostCatalog}, payload] = await Promise.all([
        import(new URL("./cost_catalog.js" + new URL(import.meta.url).search, import.meta.url)),
        this.prices.makeRequest(this.prices.api.previewUrl, {
          action: "get_customer_preview", sku: snapshot.product.sku
        }, {requireSuccess: true})
      ]);
      const catalog = buildCostCatalog(payload, snapshot);
      const {downloadCostCatalogPdf} = await import(new URL(
        "./estimate_pdf.js" + new URL(import.meta.url).search, import.meta.url
      ));
      await downloadCostCatalogPdf(catalog);
      this.showStatus("Your PDF with quantity prices for the selected options is ready.");
    } catch (error) {
      this.showStatus(error.message || "The costs PDF could not be downloaded. Please try again.", "error");
    } finally {
      this.setPending(false);
    }
  }

  setPending(pending, activeButton = null) {
    this.pending = pending;
    for (const [button, label] of [[this.button, "Download PDF"], [this.costButton, "Quantity prices PDF"]]) {
      if (!button) continue;
      button.disabled = pending;
      if (pending && button === activeButton) button.setAttribute("aria-busy", "true");
      else button.removeAttribute("aria-busy");
      button.textContent = pending && button === activeButton ? "Preparing PDF…" : label;
    }
  }

  showStatus(message, tone = "info") {
    if (!this.status) return;
    this.status.hidden = false;
    this.status.textContent = message;
    this.status.dataset.tone = tone;
  }
}
