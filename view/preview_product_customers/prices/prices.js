const { commonDelivery, renderDelivery, variationExtras } = await import(new URL("../../global/delivery_options/common_delivery.js" + new URL(import.meta.url).search, import.meta.url));
const { QuantitySelector } = await import(new URL("../../global/quantity_selector/quantity_selector.js" + new URL(import.meta.url).search, import.meta.url));

/*
 * [Customer 8]
 * Este controlador une rangos de cantidad, extras de variaciones, disponibilidad
 * y el resumen matemático que habilita o bloquea la compra.
 */
export class PricesController {
  constructor(options = {}) {
    // [Customer 8.1] onSummaryChange informa al coordinador cuándo la selección ya se puede comprar.
    this.api = options.api;
    this.store = options.store;
    this.getSku = options.getSku || (() => "");
    this.variationPricesAction = options.variationPricesAction || "get_customer_variation_prices";
    this.onSummaryChange = options.onSummaryChange || (() => {});
    this.root = document.getElementById("wrap-prices-group");
    this.empty = document.getElementById("prices_empty");
    this.abortController = null;
    this.extraVersion = 0;
    this.deliveryOptions = document.getElementById("delivery_options");
    this.elements = {
      unit: document.getElementById("bb_unit"),
      quantity: document.getElementById("bb_unit_quantity"),
      unitTotal: document.getElementById("bb_unit_total"),
      extraLabel: document.getElementById("bb_extra_label"),
      extraUnit: document.getElementById("bb_extra_unit"),
      extraQuantity: document.getElementById("bb_extra_quantity"),
      extraTotal: document.getElementById("bb_extra_total"),
      deliveryPercentage: document.getElementById("bb_delivery_percentage"),
      deliverySurcharge: document.getElementById("bb_delivery_surcharge"),
      total: document.getElementById("bb_total"),
      mainPrice: document.getElementById("sp_price"),
      quantityLabel: document.getElementById("var_label_quantity"),
      unitHint: document.getElementById("sp_unit_hint")
    };
    this.quantitySelector = new QuantitySelector(this);
    this.root?.addEventListener("click", event => this.handlePriceClick(event));
    this.deliveryOptions?.addEventListener("change", event => {
      if (!event.target.matches('input[name="delivery_option"]')) return;
      this.store.selectedDelivery = event.target.value;
      this.updateSummary();
    });
  }

  clear() {
    // [Customer 8.1.1] Cancelamos cálculos viejos y devolvemos precio/cantidad al estado inicial.
    this.abortController?.abort();
    this.abortController = null;
    this.extraVersion++;
    if (this.root) this.root.innerHTML = "";
    this.store.selectedPrice = null;
    this.store.selectedPriceId = null;
    this.store.selectedQuantity = null;
    this.quantitySelector.sync(null);
    this.setEmptyState(true);
    this.updateSummary();
  }

  render(rows = []) {
    // [Customer 8.1.2] Recordamos la cantidad para conservarla si otra variación ofrece el mismo rango.
    const preferredQuantity = Number(this.store.selectedQuantity);
    this.clear();
    if (!this.root || !Array.isArray(rows) || rows.length === 0) return false;

    // [Customer 8.1.3] Solo los registros de precio base se muestran como rangos y se ordenan.
    const sorted = [...rows].filter(row => String(row?.price_display_mode ?? "prices") === "prices").sort((a, b) => Number(a?.min_quantity) - Number(b?.min_quantity));
    if (sorted.length === 0) return false;
    const fragment = document.createDocumentFragment();
    for (const row of sorted) {
      // [Customer 8.1.4] Cada precio válido se transforma en botón y conserva price_id para el carrito.
      const min = Number(row?.min_quantity);
      const max = Number(row?.max_quantity);
      const price = Number(row?.price);
      if (!Number.isSafeInteger(min) || min <= 0 || !Number.isFinite(price)
        || (max > 0 && (!Number.isSafeInteger(max) || max < min))) continue;
      const button = document.createElement("button");
      button.type = "button";
      button.className = "price-tier";
      button.dataset.priceId = String(row?.price_id ?? "");
      button.dataset.quantity = String(min);
      button.dataset.minQuantity = String(min);
      button.dataset.maxQuantity = Number.isFinite(max) ? String(max) : "";
      button.dataset.price = String(price);
      button.setAttribute("aria-pressed", "false");
      const quantity = document.createElement("strong");
      quantity.textContent = min.toLocaleString("en-GB");
      const range = document.createElement("span");
      range.textContent = Number.isFinite(max) && max >= min ? `${min.toLocaleString("en-GB")}–${max.toLocaleString("en-GB")} units` : `${min.toLocaleString("en-GB")}+ units`;
      const amount = document.createElement("span");
      amount.className = "price-tier-amount";
      amount.textContent = `£${this.formatMoney(price)} each`;
      button.append(quantity, range, amount);
      fragment.appendChild(button);
    }
    this.root.appendChild(fragment);
    const first = this.root.querySelector(".price-tier");
    if (!first) return false;

    // [Customer 8.2] Se elige la cantidad anterior si todavía existe; de lo contrario, el primer rango.
    const preferred = this.quantitySelector.find(preferredQuantity);
    this.setEmptyState(false);
    this.select(preferred || first, preferred ? preferredQuantity : Number(first.dataset.quantity));
    return true;
  }

  select(button, quantity = Number(button?.dataset.quantity)) {
    // [Customer 8.2.1] La selección visual, cantidad, precio y price_id se actualizan juntos.
    if (!this.root) return false;
    this.root.querySelectorAll(".price-tier").forEach(item => {
      const selected = item === button;
      item.classList.toggle("is-selected", selected);
      item.setAttribute("aria-pressed", String(selected));
    });
    const price = Number(button?.dataset.price);
    const priceId = Number(button?.dataset.priceId);
    this.store.selectedQuantity = Number.isFinite(quantity) ? quantity : null;
    this.quantitySelector.sync(this.store.selectedQuantity);
    this.store.selectedPrice = Number.isFinite(price) ? price : null;
    this.store.selectedPriceId = Number.isInteger(priceId) && priceId > 0 ? priceId : null;

    // [Customer 8.2.2] Cambiar cantidad puede cambiar precio o disponibilidad de todos los extras.
    this.refreshVariationExtras();
    this.updateSummary();
    return true;
  }

  async refreshVariationExtras() {
    // [Customer 8.3] La versión permite ignorar respuestas antiguas si la cantidad cambia rápido.
    const requestVersion = ++this.extraVersion;
    this.resetVariationPriceOptions();
    const quantity = Number(this.store.selectedQuantity);
    if (!Number.isFinite(quantity) || quantity <= 0) {
      this.updateSummary();
      return;
    }

    // [Customer 8.3.1] Todos los IDs visibles viajan en una sola solicitud.
    const buttons = Array.from(document.querySelectorAll("#wrap-variations-group .var-option[data-variation-id]"));
    const ids = buttons.map(button => Number(button.dataset.variationId)).filter(id => Number.isFinite(id) && id > 0);
    if (ids.length === 0) {
      this.updateSummary();
      return;
    }
    this.abortController?.abort();
    this.abortController = new AbortController();
    try {
      // [Customer 8.3.2] PreviewApi continúa el flujo en controller/order/product.php.
      const result = variationExtras(this.store.deliveryCatalog, ids, quantity) || await this.makeRequest(this.api.previewUrl, {
        action: this.variationPricesAction,
        sku: this.getSku(),
        ids: ids,
        quantity: quantity
      }, {
        requireSuccess: true,
        signal: this.abortController.signal
      });
      if (requestVersion !== this.extraVersion) return;

      // [Customer 8.3.3] Limpiamos otra vez porque el DOM pudo cambiar durante la espera.
      this.resetVariationPriceOptions();

      // [Customer 8.3.4] Un Map resuelve extras y un Set distingue precio cero de rango inexistente.
      const priceById = new Map((result.prices || []).map(row => [String(row.variation_id), row]));
      const pricedVariationIds = new Set((result.priced_variation_ids || []).map(id => String(id)));
      for (const button of buttons) {
        const variationId = String(button.dataset.variationId);
        const hasApplicablePrice = priceById.has(variationId);
        const priceRow = priceById.get(variationId);
        const extra = Number(priceRow?.price);
        if (hasApplicablePrice && Number.isFinite(extra)) {
          button.dataset.extraPrice = String(extra);
          button.dataset.extraPriceType = priceRow.price_display_mode || button.dataset.priceDisplayMode;
          if (extra !== 0) {
            const label = document.createElement("span");
            label.className = "opt-price-extra";
            label.textContent = `${extra < 0 ? "−" : "+"}£${this.formatMoney(Math.abs(extra))} ${button.dataset.extraPriceType === "one_off" ? "per design" : "each"}`;
            button.appendChild(label);
          }
        } else if (["variation", "one_off"].includes(button.dataset.priceDisplayMode) && pricedVariationIds.has(variationId)) {
          // [Customer 8.3.5] Esta opción sí tiene precios configurados, pero ninguno cubre la cantidad elegida.
          button.classList.add("is-price-unavailable");
          button.disabled = true;
          button.title = "This option has no price for the selected quantity";
          const label = document.createElement("span");
          label.className = "opt-price-extra is-unavailable";
          label.textContent = "Unavailable";
          button.appendChild(label);
        } else if (["variation", "one_off"].includes(button.dataset.priceDisplayMode)) {
          button.dataset.extraPrice = "0";
        }
      }
      this.updateSummary();
    } catch (error) {
      // [Customer 8.3.6] Una cancelación es esperada; otros errores se registran para diagnóstico.
      if (error.name !== "AbortError") {
        console.error("Unable to load variation prices:", error);
      }
    }
  }

  updateSummary() {
    // [Customer 8.4] Base y extras por unidad se multiplican por cantidad; los extras por diseño se suman una vez.
    const quantity = Number(this.store.selectedQuantity);
    const basePrice = Number(this.store.selectedPrice);
    const hasPrice = Number.isFinite(quantity) && quantity > 0 && this.store.selectedPrice !== null && Number.isFinite(basePrice);
    let extrasPerUnit = 0;
    let extrasPerDesign = 0;
    const selectedOptions = Array.from(document.querySelectorAll("#wrap-variations-group .var-option.is-selected"));
    const hasUnavailableSelection = selectedOptions.some(button => button.classList.contains("is-price-unavailable"));
    selectedOptions.forEach(button => {
      const value = Number(button.dataset.extraPrice);
      if (!Number.isFinite(value)) return;
      if ((button.dataset.extraPriceType || button.dataset.priceDisplayMode) === "one_off") extrasPerDesign += value;
      else extrasPerUnit += value;
    });
    const safeQuantity = hasPrice ? quantity : 0;
    const safeBase = hasPrice ? basePrice : 0;
    const baseTotal = safeBase * safeQuantity;
    const extrasTotal = extrasPerUnit * safeQuantity + extrasPerDesign;
    const subtotalPence = Math.round((baseTotal + extrasTotal) * 100);
    const deliveryResult = commonDelivery(this.store.deliveryCatalog, (this.store.getSelectedVariationIds?.() || []), this.store.selectedPriceId, safeQuantity, subtotalPence);
    const chosen = renderDelivery(this.deliveryOptions?.querySelector('.delivery-options-list'), deliveryResult, this.store.selectedDelivery);
    this.store.selectedDelivery = chosen ? String(chosen.key ?? chosen.days) : null;
    const deliveryUnavailable = deliveryResult.configured && !chosen;
    const deliveryPercentage = chosen?.breakdown.filter(item => item.type === 'percentage').reduce((sum,item)=>sum+item.value,0) || 0;
    const deliveryPence = chosen?.pence || 0;
    const deliverySurcharge = deliveryPence / 100;
    const total = (subtotalPence + deliveryPence) / 100;

    // [Customer 8.4.1] Si la opción seleccionada no tiene precio, no mostramos un total engañoso.
    this.setText(this.elements.unit, hasPrice ? `£${this.formatMoney(safeBase)}` : "—");
    this.setText(this.elements.quantity, hasPrice ? safeQuantity.toLocaleString("en-GB") : "—");
    this.setText(this.elements.unitTotal, hasPrice ? `£${this.formatMoney(baseTotal)}` : "—");
    const money = value => `${value < 0 ? "−" : ""}£${this.formatMoney(Math.abs(value))}`;
    const mixedExtras = extrasPerUnit !== 0 && extrasPerDesign !== 0;
    this.setText(this.elements.extraLabel, mixedExtras ? "Extras rates" : extrasPerDesign !== 0 ? "Extras per design" : "Extras per unit");
    const extraRates = mixedExtras ? `${money(extrasPerUnit)} / unit + ${money(extrasPerDesign)} / design` : money(extrasPerDesign || extrasPerUnit);
    this.setText(this.elements.extraUnit, hasPrice && !hasUnavailableSelection ? extraRates : "—");
    this.setText(this.elements.extraQuantity, hasPrice && !hasUnavailableSelection && (extrasPerUnit !== 0 || extrasPerDesign !== 0) ? `${extrasPerUnit !== 0 ? safeQuantity.toLocaleString("en-GB") + " units" : ""}${extrasPerUnit !== 0 && extrasPerDesign !== 0 ? " + " : ""}${extrasPerDesign !== 0 ? "1 design" : ""}` : "—");
    this.setText(this.elements.extraTotal, hasPrice && !hasUnavailableSelection ? money(extrasTotal) : "—");
    this.setText(this.elements.deliveryPercentage, chosen ? `(${chosen.days} working days)` : "");
    this.setText(this.elements.deliverySurcharge, hasPrice && !hasUnavailableSelection ? `£${this.formatMoney(deliverySurcharge)}` : "—");
    this.setText(this.elements.total, hasPrice && !hasUnavailableSelection && !deliveryUnavailable ? `£${this.formatMoney(total)}` : "—");
    this.setText(this.elements.mainPrice, hasPrice ? this.formatMoney(safeBase) : "—");
    this.setText(this.elements.quantityLabel, hasPrice ? `${safeQuantity.toLocaleString("en-GB")} units` : "Select a price tier");
    this.setText(this.elements.unitHint, hasPrice ? hasUnavailableSelection ? "Choose an available option for this quantity" : `per unit at ${safeQuantity.toLocaleString("en-GB")} units` : "Pricing not configured");

    // [Customer 8.5] Solo una combinación con precio base, price_id y extras disponibles queda lista.
    this.onSummaryChange({
      ready: hasPrice && !hasUnavailableSelection && !deliveryUnavailable && total >= 0 && safeBase + extrasPerUnit >= 0 && Number(this.store.selectedPriceId) > 0,
      quantity: safeQuantity,
      basePrice: safeBase,
      extrasPerUnit,
      extrasPerDesign,
      extrasTotal,
      deliveryOption: chosen ? String(chosen.key ?? chosen.days) : null,
      deliveryPercentage,
      deliverySurcharge,
      total
    });
  }

  resetVariationPriceOptions() {
    // [Customer 8.3.7] Este helper concentra la limpieza usada antes y después de la solicitud.
    document.querySelectorAll("#wrap-variations-group .opt-price-extra").forEach(node => node.remove());
    document.querySelectorAll("#wrap-variations-group .var-option").forEach(button => {
      delete button.dataset.extraPrice;
      delete button.dataset.extraPriceType;
      button.classList.remove("is-price-unavailable");
      button.disabled = false;
      button.removeAttribute("title");
    });
  }

  setEmptyState(show) {
    if (this.empty) this.empty.hidden = !show;
  }

  setText(element, value) {
    if (element) element.textContent = value;
  }

  formatMoney(value) {
    // [Customer 8.4.2] La interfaz siempre presenta dos decimales y nunca muestra NaN.
    const number = Number(value);
    return Number.isFinite(number) ? number.toFixed(2) : "0.00";
  }

  handlePriceClick(event) {
    const button = event.target.closest(".price-tier");
    if (!button || !this.root.contains(button)) return;
    this.select(button);
  }

  async makeRequest(url, data, options = {}) {
    const {
      requireSuccess = false,
      responseType = "json",
      ...requestOptions
    } = options;
    const isFormData = data instanceof FormData;
    const headers = new Headers(requestOptions.headers || {});
    if (!isFormData && !headers.has("Content-Type")) headers.set("Content-Type", "application/json");
    const response = await fetch(url, {
      method: "POST",
      credentials: "same-origin",
      ...requestOptions,
      headers,
      body: isFormData ? data : JSON.stringify(data)
    });
    const text = await response.text();
    let result;
    try {
      result = responseType === "text" ? text : JSON.parse(text);
    } catch {
      const error = new Error("The server returned an invalid response.");
      error.status = response.status;
      throw error;
    }
    if (!response.ok || requireSuccess && !result?.success) {
      const error = new Error(result?.error || result?.message || "The request could not be completed.");
      error.status = response.status;
      error.code = result?.code || null;
      error.details = result;
      throw error;
    }
    return result;
  }
}
