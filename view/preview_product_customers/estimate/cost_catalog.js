// List every quantity tier of the click-time selection, regardless of the
// current quantity. Never fall back to exporting the entire product catalog.
export function buildCostCatalog(payload, selection) {
  const catalog = payload?.delivery_catalog;
  if (!payload?.product || !Array.isArray(catalog?.variations) || !Array.isArray(catalog?.prices)) {
    throw new Error("The quantity prices could not be loaded. Please try again.");
  }
  const ids = [...new Set((selection?.variationIds || []).map(Number))];
  if (!ids.length || ids.some(id => !Number.isSafeInteger(id) || id <= 0)) {
    throw new Error("Please select your product options before downloading quantity prices.");
  }
  if (String(payload.product.sku).trim().toLowerCase() !== String(selection.product?.sku).trim().toLowerCase()) {
    throw new Error("The product has changed. Please reload it before downloading quantity prices.");
  }
  const variations = new Map(catalog.variations.map(item => [Number(item.id), item]));
  if (ids.some(id => !variations.has(id))) {
    throw new Error("A selected option is no longer available. Please reload the product and select your options again.");
  }
  const selectedIds = new Set(ids);
  const groupedPrices = new Map();
  for (const price of catalog.prices) {
    const id = Number(price.variationId);
    if (!selectedIds.has(id)) continue;
    if (!groupedPrices.has(id)) groupedPrices.set(id, []);
    groupedPrices.get(id).push({id: price.id, min: price.min, max: price.max, price: price.price, configured: price.configured});
  }
  // Match the configurator: the last selected base-price source replaces any
  // inherited base table. Selected extras keep all of their own quantity tiers.
  const baseId = ids.slice().reverse().find(id => variations.get(id).mode === "prices" && groupedPrices.get(id)?.length);
  const selectedOptions = new Map((selection.options || []).map(option => [Number(option.id), option]));
  const entries = ids.filter(id => id !== selection.rootVariationId || id === baseId || ids.length === 1).map(id => {
    const variation = variations.get(id);
    const option = selectedOptions.get(id);
    const isRoot = id === selection.rootVariationId;
    const mode = ["variation", "one_off"].includes(variation.mode) ? variation.mode : "prices";
    return {
      id,
      name: isRoot ? "Base product" : option?.type ? `${option.type}: ${option.name}` : String(option?.name || variation.name || "Option"),
      mode,
      prices: (mode !== "prices" || id === baseId ? groupedPrices.get(id) || [] : [])
        .slice().sort((a, b) => Number(a.min) - Number(b.min) || Number(a.id) - Number(b.id))
    };
  });
  return structuredClone({
    product: selection.product,
    createdAt: selection.createdAt,
    entries,
    priceCount: entries.reduce((count, entry) => count + entry.prices.length, 0)
  });
}
