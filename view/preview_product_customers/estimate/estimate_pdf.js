let assetsPromise;
const assetUrl = path => new URL(`../../global/vendor/${path}`, import.meta.url).href;
const money = value => `£${Number(value).toLocaleString("en-GB", {minimumFractionDigits: 2, maximumFractionDigits: 2})}`;
const clean = value => String(value ?? "").replace(/[\u0000-\u001f\u007f]/g, " ").trim();

async function fontData(name) {
  const response = await fetch(assetUrl(`liberation-sans/LiberationSans-${name}.ttf`));
  if (!response.ok) throw new Error("The PDF fonts could not be loaded. Please try again.");
  const bytes = new Uint8Array(await response.arrayBuffer());
  let binary = "";
  for (let offset = 0; offset < bytes.length; offset += 8192) {
    binary += String.fromCharCode(...bytes.subarray(offset, offset + 8192));
  }
  return btoa(binary);
}

function loadAssets() {
  if (!assetsPromise) {
    const library = new Promise((resolve, reject) => {
      if (globalThis.jspdf?.jsPDF) return resolve(globalThis.jspdf.jsPDF);
      const script = document.createElement("script");
      const timeout = setTimeout(() => fail(), 20000);
      const fail = () => {
        clearTimeout(timeout);
        script.remove();
        reject(new Error("The PDF generator could not be loaded. Please try again."));
      };
      script.src = assetUrl("jspdf/jspdf.umd.min.js");
      script.onload = () => {
        clearTimeout(timeout);
        if (globalThis.jspdf?.jsPDF) resolve(globalThis.jspdf.jsPDF);
        else fail();
      };
      script.onerror = fail;
      document.head.appendChild(script);
    });
    assetsPromise = Promise.all([library, fontData("Regular"), fontData("Bold")]).catch(error => {
      assetsPromise = null;
      throw error;
    });
  }
  return assetsPromise;
}

async function createProductPdf(estimate, allCosts = false) {
  const [JsPDF, regular, bold] = await loadAssets();
  const doc = new JsPDF({unit: "mm", format: "a4", compress: true, putOnlyUsedFonts: true});
  for (const [name, data, weight] of [["Regular", regular, "normal"], ["Bold", bold, "bold"]]) {
    const filename = `LiberationSans-${name}.ttf`;
    doc.addFileToVFS(filename, data);
    doc.addFont(filename, "Estimate", weight);
  }
  const title = allCosts ? "All product costs" : "Product estimate";
  doc.setProperties({title: `${title} - ${clean(estimate.product.sku)}`, creator: "Dot63", subject: allCosts ? "All product options, price tiers and delivery charges" : "Selected product options and costs"});
  const left = 18, right = 192, width = right - left, bottom = 273;
  let y = 0;
  const font = (size = 10, bold = false, color = [24, 33, 47]) => {
    doc.setFont("Estimate", bold ? "bold" : "normal");
    doc.setFontSize(size);
    doc.setTextColor(...color);
  };
  const header = () => {
    doc.setFillColor(22, 38, 63);
    doc.rect(0, 0, 210, 29, "F");
    font(17, true, [255, 255, 255]);
    doc.text(title, left, 18);
    font(9, false, [255, 255, 255]);
    doc.text("DOT63  /  GBP", right, 18, {align: "right"});
    y = 41;
  };
  const ensure = height => {
    if (y + height > bottom) {
      doc.addPage();
      header();
      return true;
    }
    return false;
  };
  const paragraph = (value, size = 10, bold = false) => {
    font(size, bold);
    const lines = doc.splitTextToSize(clean(value), width);
    const lineHeight = size * 0.45;
    for (const line of lines) {
      ensure(lineHeight);
      font(size, bold);
      doc.text(line, left, y);
      y += lineHeight;
    }
    y += 3;
  };
  const section = title => {
    ensure(40);
    y += 5;
    paragraph(title, 12, true);
  };
  const columns = allCosts ? [42, 40, 92] : [40, 66, 34, 34];
  let headings = ["Option", "Selected value", "Extra / unit", "Extra total"];
  const tableHeader = () => {
    doc.setFillColor(238, 242, 247);
    doc.rect(left, y, width, 10, "F");
    font(9, true);
    let x = left;
    headings.forEach((label, index) => {
      doc.text(label, x + 3, y + 6.5);
      x += columns[index];
    });
    y += 10;
  };
  const optionRow = cells => {
    font(9);
    const wrapped = cells.map((cell, index) => doc.splitTextToSize(clean(cell), columns[index] - 6));
    let remaining = Math.max(...wrapped.map(lines => lines.length));
    let offset = 0;
    // Split exceptionally long option labels across pages, repeating the header.
    while (remaining > 0) {
      if (ensure(12)) tableHeader();
      const count = Math.min(remaining, Math.floor((bottom - y - 6) / 4.4));
      const height = count * 4.4 + 6;
      font(9);
      let x = left;
      wrapped.forEach((lines, index) => {
        const chunk = lines.slice(offset, offset + count);
        if (chunk.length) doc.text(chunk, x + 3, y + 6, {lineHeightFactor: 4.4 / (9 * 25.4 / 72)});
        x += columns[index];
      });
      doc.setDrawColor(223, 229, 236);
      doc.line(left, y + height, right, y + height);
      y += height;
      offset += count;
      remaining -= count;
    }
  };
  const amountRow = (label, amount, total = false) => {
    font(total ? 13 : 10, total);
    const labels = doc.splitTextToSize(clean(label), 118);
    const height = Math.max(12, labels.length * 5 + 6);
    ensure(height);
    if (total) {
      doc.setFillColor(255, 240, 232);
      doc.rect(left, y, width, height, "F");
    }
    font(total ? 13 : 10, total);
    doc.text(labels, left + 3, y + 7);
    doc.text(money(amount), right - 3, y + 7, {align: "right"});
    y += height;
  };

  header();
  paragraph(estimate.product.name || "Product", 19, true);
  paragraph(`SKU: ${estimate.product.sku}`);
  if (estimate.product.supplier) paragraph(`Supplier: ${estimate.product.supplier}`);
  paragraph(`Prepared: ${new Date(estimate.createdAt).toLocaleString("en-GB")}`);
  if (allCosts) {
    paragraph(`${estimate.entries.length} configurations  |  ${estimate.priceCount} quantity tiers`, 11, true);
    paragraph("Complete product price list, including options that are not selected. Prices are per unit in GBP. Alternative configurations are not added together.", 9);
    paragraph("Delivery percentages apply to the product and extras subtotal; fixed charges apply to the order. Only delivery times shared by the chosen configuration are available. Free delivery is displayed as 15 working days in the configurator.", 9);
    const deliveryText = options => options.length ? options.map(option =>
      `${Number(option.days).toLocaleString("en-GB")} working days: ${option.type === "percentage" ? `${option.value}% of subtotal` : `${money(option.value)} per order`}`
    ).join("; ") : "No surcharge configured";
    if (!estimate.entries.length) paragraph("No product options or prices are configured.");
    for (const entry of estimate.entries) {
      section(entry.name);
      paragraph(entry.mode === "variation" ? "Additional cost per unit" : "Base price per unit", 10, true);
      paragraph(`Option delivery: ${deliveryText(entry.delivery)}`, 9);
      if (!entry.prices.length) {
        paragraph(entry.mode === "variation" ? "No extra charge configured." : "No separate base price configured.", 9);
        continue;
      }
      headings = ["Quantity", entry.mode === "variation" ? "Extra / unit" : "Base / unit", "Delivery for this quantity tier"];
      ensure(24);
      tableHeader();
      for (const price of entry.prices) {
        const min = Number(price.min).toLocaleString("en-GB");
        const range = Number(price.max) > 0 ? `${min} - ${Number(price.max).toLocaleString("en-GB")}` : `${min}+`;
        const configured = price.configured !== false && price.price != null && Number.isFinite(Number(price.price));
        optionRow([range, configured ? money(price.price) : "Not configured", deliveryText(price.options || [])]);
      }
    }
    y += 6;
    paragraph("For a total based on your selected options, quantity and delivery, use Download PDF in the product configurator.", 9);
  } else {
    paragraph(`Quantity: ${estimate.quantity.toLocaleString("en-GB")} units  |  Base unit price: ${money(estimate.basePrice)}`, 11, true);
    section("Selected options");
    if (estimate.options.length) {
      tableHeader();
      estimate.options.forEach(option => optionRow([
        option.type, option.name, option.extra > 0 ? money(option.extra) : "Included", money(option.total)
      ]));
    } else {
      paragraph("This product has no additional selectable options.");
    }
    section("Cost summary");
    amountRow(`Base product (${estimate.quantity.toLocaleString("en-GB")} × ${money(estimate.basePrice)})`, estimate.baseTotal);
    amountRow(`Selected extras (${money(estimate.extrasPerUnit)} per unit)`, estimate.extrasTotal);
    amountRow(estimate.delivery ? `Delivery (${estimate.delivery.days} working days)` : "Delivery surcharge (not configured)", estimate.deliveryTotal);
    amountRow("Estimated total (GBP)", estimate.total, true);
    if (estimate.delivery?.breakdown.length) {
      section("Delivery breakdown");
      for (const item of estimate.delivery.breakdown) {
        paragraph(`${item.name}: ${item.type === "percentage" ? `${item.value}%` : money(item.value)} = ${money(item.pence / 100)}`, 9);
      }
    }
    y += 6;
    paragraph("Estimate based on the options and quantity selected at download time. Final charges are confirmed at checkout.", 9);
  }
  for (let page = 1; page <= doc.getNumberOfPages(); page++) {
    doc.setPage(page);
    font(8, false, [101, 112, 131]);
    doc.text(allCosts ? "DOT63  /  All product costs" : "DOT63  /  Product configuration & costs", left, 287);
    doc.text(`${page} / ${doc.getNumberOfPages()}`, right, 287, {align: "right"});
  }
  return doc;
}

export function createEstimatePdf(estimate) {
  return createProductPdf(estimate);
}

export function createCostCatalogPdf(catalog) {
  return createProductPdf(catalog, true);
}

export async function downloadEstimatePdf(estimate) {
  const doc = await createEstimatePdf(estimate);
  const sku = clean(estimate.product.sku).replace(/[^a-zA-Z0-9_-]/g, "-").slice(0, 80) || "product";
  await doc.save(`estimate-${sku}.pdf`, {returnPromise: true});
}

export async function downloadCostCatalogPdf(catalog) {
  const doc = await createCostCatalogPdf(catalog);
  const sku = clean(catalog.product.sku).replace(/[^a-zA-Z0-9_-]/g, "-").slice(0, 80) || "product";
  await doc.save(`all-costs-${sku}.pdf`, {returnPromise: true});
}
