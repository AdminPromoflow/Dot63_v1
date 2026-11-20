// Full public product pricing, independent of the customer's selected branch
// and quantity. Alternative options are listed, never added into a false total.
export function buildCostCatalog(payload) {
  const catalog = payload?.delivery_catalog;
  if (!payload?.product || !Array.isArray(catalog?.variations) || !Array.isArray(catalog?.prices)) {
    throw new Error("The complete product costs could not be loaded. Please try again.");
  }
  const product = payload.product;
  const rootId = Number(payload.root_variation_id);
  const variations = new Map(catalog.variations.map(item => [Number(item.id), item]));
  const children = new Map();
  for (const item of variations.values()) {
    const parentId = Number(item.parentId);
    if (!children.has(parentId)) children.set(parentId, []);
    children.get(parentId).push(item);
  }
  const sort = (a, b) => String(a.name).localeCompare(String(b.name), "en") || Number(a.id) - Number(b.id);
  for (const siblings of children.values()) siblings.sort(sort);
  const groupedPrices = new Map();
  for (const price of catalog.prices) {
    const id = Number(price.variationId);
    if (!variations.has(id)) throw new Error("Some product costs are incomplete. Please reload the product and try again.");
    if (!groupedPrices.has(id)) groupedPrices.set(id, []);
    groupedPrices.get(id).push(price);
  }
  const entries = [], visited = new Set();
  const visit = (first, parentPath = []) => {
    const stack = [{item: first, path: parentPath}];
    while (stack.length) {
      const {item, path} = stack.pop();
      const id = Number(item.id);
      if (visited.has(id)) continue;
      visited.add(id);
      const isRoot = id === rootId;
      const currentPath = isRoot ? [] : [...path, String(item.name || "Option")];
      entries.push({
        id,
        name: isRoot ? "Base product" : currentPath.join(" / "),
        mode: item.mode === "variation" ? "variation" : "prices",
        prices: (groupedPrices.get(id) || []).slice().sort((a, b) => Number(a.min) - Number(b.min) || Number(a.id) - Number(b.id)),
        delivery: item.options || []
      });
      for (const child of (children.get(id) || []).slice().reverse()) {
        stack.push({item: child, path: currentPath});
      }
    }
  };
  if (variations.has(rootId)) visit(variations.get(rootId));
  // Keep standalone or cyclic configurations visible without looping or dropping costs.
  for (const item of [...variations.values()].sort(sort)) visit(item);
  return structuredClone({
    product: {name: product.name, sku: product.sku, supplier: product.supplier_name},
    createdAt: new Date().toISOString(), entries, priceCount: catalog.prices.length
  });
}
