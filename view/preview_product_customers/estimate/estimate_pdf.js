let assetsPromise;
const assetUrl = path => new URL(`../../global/vendor/${path}`, import.meta.url).href;
const money = value => `${Number(value) < 0 ? "−" : ""}£${Math.abs(Number(value)).toLocaleString("en-GB", {minimumFractionDigits: 2, maximumFractionDigits: 2})}`;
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

async function createProductPdf(estimate, quantityPrices = false) {
  const [JsPDF, regular, bold] = await loadAssets();
  const doc = new JsPDF({unit: "mm", format: "a4", compress: true, putOnlyUsedFonts: true});
  for (const [name, data, weight] of [["Regular", regular, "normal"], ["Bold", bold, "bold"]]) {
    const filename = `LiberationSans-${name}.ttf`;
    doc.addFileToVFS(filename, data);
    doc.addFont(filename, "Estimate", weight);
  }
  if (quantityPrices) return createQuantityTablePdf(doc, estimate);
  const title = "Product estimate";
  doc.setProperties({title: `${title} - ${clean(estimate.product.sku)}`, creator: "Dot63", subject: "Selected product options and costs"});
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
  const columns = [40, 66, 34, 34];
  const headings = ["Option", "Selected value", "Extra rate", "Extra total"];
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
  {
    paragraph(`Quantity: ${estimate.quantity.toLocaleString("en-GB")} units  |  Base unit price: ${money(estimate.basePrice)}`, 11, true);
    section("Selected options");
    if (estimate.options.length) {
      tableHeader();
      estimate.options.forEach(option => optionRow([
        option.type, option.name, option.extra !== 0 ? `${money(option.extra)}${option.mode === "one_off" ? " / design" : " / unit"}` : "Included", money(option.total)
      ]));
    } else {
      paragraph("This product has no additional selectable options.");
    }
    section("Cost summary");
    amountRow(`Base product (${estimate.quantity.toLocaleString("en-GB")} × ${money(estimate.basePrice)})`, estimate.baseTotal);
    amountRow(`Extras per unit (${money(estimate.extrasPerUnit)} × ${estimate.quantity.toLocaleString("en-GB")})`, estimate.extrasPerUnit * estimate.quantity);
    if (estimate.extrasPerDesign) amountRow("Extras per design (1 design)", estimate.extrasPerDesign);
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
    doc.text("DOT63  /  Product configuration & costs", left, 287);
    doc.text(`${page} / ${doc.getNumberOfPages()}`, right, 287, {align: "right"});
  }
  return doc;
}

// Measure the complete quantity table before drawing. Every selected option and
// tier stays on one sheet; dense reports use a larger sheet rather than clipping
// rows or reducing the text below 8.5 pt.
function createQuantityTablePdf(doc, catalog) {
  const margin = 14;
  const setFont = (size, bold = false, color = [24, 33, 47]) => {
    doc.setFont("Estimate", bold ? "bold" : "normal");
    doc.setFontSize(size);
    doc.setTextColor(...color);
  };
  const wrap = (text, width, size, bold = false) => {
    setFont(size, bold);
    return doc.splitTextToSize(clean(text), width);
  };
  const measure = (pageWidth, size) => {
    const width = pageWidth - margin * 2;
    const columns = [width * .53, width * .23, width * .24];
    const padding = size >= 9.5 ? 2 : 1.6;
    const lineHeight = size * 25.4 / 72 * 1.2;
    const product = wrap(catalog.product.name || "Product", width, 16, true);
    const metadata = wrap(`SKU: ${catalog.product.sku}${catalog.product.supplier ? `  |  Supplier: ${catalog.product.supplier}` : ""}`, width, 9);
    const prepared = wrap(`Prepared: ${new Date(catalog.createdAt).toLocaleString("en-GB")}  |  ${catalog.priceCount} quantity tiers`, width, 9);
    const description = wrap("Quantity ranges for the selected options. Prices are in GBP; charges per design are labelled.", width, 9);
    const tableTop = 32 + product.length * 6.8 + 2 + metadata.length * 4 + prepared.length * 4 + 2 + description.length * 4 + 4;
    const groups = catalog.entries.map(entry => {
      const label = wrap(entry.name, columns[0] - padding * 2, size, true);
      const caption = entry.prices.length ? (entry.mode === "one_off" ? "Extra per design (charged once)" : entry.mode === "variation" ? "Extra per unit" : "Base price per unit") : "";
      const rows = (entry.prices.length ? entry.prices : [null]).map(price => {
        let quantity = "-", amount = entry.mode !== "prices" ? "No extra charge" : "No separate price";
        if (price) {
          const min = Number(price.min).toLocaleString("en-GB");
          quantity = Number(price.max) > 0 ? `${min} - ${Number(price.max).toLocaleString("en-GB")}` : `${min}+`;
          const configured = price.configured !== false && price.price != null && Number.isFinite(Number(price.price));
          amount = configured ? money(price.price) : "Not configured";
        }
        const quantityLines = wrap(quantity, columns[1] - padding * 2, size);
        const amountLines = wrap(amount, columns[2] - padding * 2, size);
        return {quantityLines, amountLines, height: Math.max(quantityLines.length, amountLines.length) * lineHeight + padding * 2};
      });
      const rowsHeight = rows.reduce((sum, row) => sum + row.height, 0);
      const labelHeight = padding * 2 + label.length * lineHeight + (caption ? lineHeight + 1 : 0);
      const height = Math.max(rowsHeight, labelHeight);
      for (const row of rows) row.height += (height - rowsHeight) / rows.length;
      return {label, caption, rows, height};
    });
    return {pageWidth, size, columns, padding, lineHeight, product, metadata, prepared, description, tableTop, groups,
      tableHeight: 9 + groups.reduce((sum, group) => sum + group.height, 0)};
  };
  let layout;
  for (const [pageWidth, pageHeight] of [[210, 297], [297, 420], [420, 594]]) {
    for (const size of [10, 9.5, 9, 8.5]) {
      const candidate = measure(pageWidth, size);
      if (candidate.tableTop + candidate.tableHeight <= pageHeight - 22) {
        layout = {...candidate, pageHeight};
        break;
      }
    }
    if (layout) break;
  }
  if (!layout) {
    const candidate = measure(420, 9);
    layout = {...candidate, pageHeight: Math.ceil(candidate.tableTop + candidate.tableHeight + 22)};
    // jsPDF caps a page at 14,400 points. Never let that silently crop a report.
    if (layout.pageHeight > 5000) throw new Error("There are too many quantity tiers to fit on one PDF sheet.");
  }
  const {pageWidth, pageHeight, size, columns, padding, lineHeight, tableTop, tableHeight, groups} = layout;
  if (pageWidth !== 210 || pageHeight !== 297) {
    doc.addPage([pageWidth, pageHeight], "portrait");
    doc.deletePage(1);
  }
  const width = pageWidth - margin * 2;
  doc.setProperties({title: `Selected quantity prices - ${clean(catalog.product.sku)}`, creator: "Dot63", subject: "All quantity ranges and unit prices for selected options"});
  const textLines = (lines, x, y, fontSize = size, bold = false, color) => {
    setFont(fontSize, bold, color);
    doc.text(lines, x, y, {lineHeightFactor: 1.2});
  };
  doc.setFillColor(22, 38, 63);
  doc.rect(0, 0, pageWidth, 22, "F");
  textLines("Selected quantity prices", margin, 14, 16, true, [255, 255, 255]);
  setFont(9, false, [255, 255, 255]);
  doc.text("DOT63  /  GBP", pageWidth - margin, 14, {align: "right"});
  let y = 32;
  textLines(layout.product, margin, y, 16, true);
  y += layout.product.length * 6.8 + 2;
  textLines(layout.metadata, margin, y, 9);
  y += layout.metadata.length * 4;
  textLines(layout.prepared, margin, y, 9);
  y += layout.prepared.length * 4 + 2;
  textLines(layout.description, margin, y, 9, false, [101, 112, 131]);

  doc.setFillColor(238, 242, 247);
  doc.rect(margin, tableTop, width, 9, "F");
  let x = margin;
  ["Selected option", "Quantity range", "Price (GBP)"].forEach((heading, index) => {
    textLines(heading, x + padding, tableTop + 6, size, true);
    x += columns[index];
  });
  y = tableTop + 9;
  for (const [index, group] of groups.entries()) {
    if (index % 2 === 1) {
      doc.setFillColor(248, 250, 252);
      doc.rect(margin, y, width, group.height, "F");
    }
    const baseline = y + padding + lineHeight * .8;
    textLines(group.label, margin + padding, baseline, size, true);
    if (group.caption) textLines(group.caption, margin + padding, baseline + group.label.length * lineHeight + 1, size - 1, false, [101, 112, 131]);
    let rowTop = y;
    for (const [rowIndex, row] of group.rows.entries()) {
      textLines(row.quantityLines, margin + columns[0] + padding, rowTop + padding + lineHeight * .8);
      textLines(row.amountLines, margin + columns[0] + columns[1] + padding, rowTop + padding + lineHeight * .8);
      rowTop += row.height;
      doc.setDrawColor(223, 229, 236);
      if (rowIndex < group.rows.length - 1) doc.line(margin + columns[0], rowTop, pageWidth - margin, rowTop);
    }
    y += group.height;
    doc.setDrawColor(203, 212, 223);
    doc.line(margin, y, pageWidth - margin, y);
  }
  doc.setDrawColor(203, 212, 223);
  doc.setLineWidth(.2);
  doc.rect(margin, tableTop, width, tableHeight, "S");
  doc.line(margin, tableTop + 9, pageWidth - margin, tableTop + 9);
  x = margin;
  for (const column of columns.slice(0, -1)) {
    x += column;
    doc.line(x, tableTop, x, tableTop + tableHeight);
  }
  setFont(8, false, [101, 112, 131]);
  doc.text("DOT63  /  Selected quantity prices", margin, pageHeight - 10);
  doc.text("1 / 1", pageWidth - margin, pageHeight - 10, {align: "right"});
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
  await doc.save(`quantity-prices-${sku}.pdf`, {returnPromise: true});
}
