// Both portals supply already-authorized order data and their own artwork URLs.
export function createOrderView({dotBase, pdfBase, artworkUrl, jobControls}) {
  function element(tag, text, className = '') {
    const item = document.createElement(tag);
    item.className = className;
    item.textContent = text;
    return item;
  }

  function jobSummary(job, tag) {
    const line = element(tag, '', 'order-job');
    const product = document.createElement('span');
    product.append(element('strong', job.product || 'Product unavailable'), element('small', 'Job #' + job.job_id));
    const stage = job.status === 'ordered' ? 'New order' : (job.status || 'Unknown').replaceAll('_', ' ');
    line.append(product, element('span', jobControls ? job.sku || '—' : job.supplier || 'Supplier unavailable'),
      element('span', 'Qty ' + job.quantity), element('span', stage, 'job-stage'));
    return line;
  }

  function money(value, currency) {
    if (value == null || value === '' || !Number.isFinite(Number(value))) return 'Not recorded';
    if (!/^[a-z]{3}$/i.test(currency || '')) return Number(value).toFixed(2);
    return Number(value).toLocaleString('en-GB', {style: 'currency', currency});
  }

  function facts(fields) {
    const list = element('dl', '', 'proof-facts');
    for (const [label, value] of fields) {
      const pair = document.createElement('div');
      pair.append(element('dt', label), element('dd', value ?? 'Not recorded'));
      list.append(pair);
    }
    return list;
  }

  function proofJob(order, job, signal) {
    const details = element('details', '', 'proof-job');
    details.name = 'jobs-' + (order.id ?? order.order_id);
    details.append(jobSummary(job, 'summary'));
    details.addEventListener('toggle', () => {
      if (!details.open || details.childElementCount > 1) return;
      const body = element('div', '', 'proof-body');
      const data = document.createElement('div');
      const fields = [
        ['Product SKU', job.sku], ['Created', job.created_at],
        ['Unit price', money(job.price_per_unit, order.currency)], ['Subtotal', money(job.subtotal, order.currency)]
      ];
      if (!jobControls && job.product_id) fields.push(['Product ID', job.product_id]);
      if (Number(job.discount_percentage) > 0) fields.push(['Job discount', job.discount_percentage + '%']);
      if (job.id_order) fields.push(['Legacy order reference', job.id_order]);
      data.append(facts(fields), element('h3', jobControls ? 'Selected options' : 'Job items'));
      if (!job.options.length) data.append(element('p', 'No options recorded.'));
      for (const option of job.options) {
        const line = element('div', '', 'proof-option');
        if (option.image) {
          const image = document.createElement('img');
          image.alt = '';
          image.addEventListener('error', () => image.remove());
          image.src = dotBase + '/' + option.image;
          line.append(image);
        }
        const info = document.createElement('div');
        info.append(element('strong', [option.type, option.name || 'Option'].filter(Boolean).join(' · ')),
          element('small', ['Variation #' + option.id, option.sku].filter(Boolean).join(' · ')));
        line.append(info, element('span', 'Qty ' + (option.quantity ?? '—')),
          element('span', money(option.price, order.currency)));
        if (!jobControls && option.price != null && option.price !== '' && Number(option.quantity) > 0) {
          const total = Math.round(Number(option.price) * 100) * Number(option.quantity) / 100;
          line.append(element('strong', 'Total ' + money(total, order.currency)));
        }
        data.append(line);
      }
      if (job.notes || !jobControls) data.append(element('h3', 'Notes'), element('p', job.notes || 'No notes.'));
      if (jobControls && order.payment_status === 'paid') data.append(jobControls(job));
      const art = element('section', '', 'proof-artwork');
      art.append(element('h3', 'Artwork'));
      body.append(data);
      details.append(body);
      if (order.payment_status && order.payment_status !== 'paid') return;
      body.append(art);
      const url = artworkUrl(order, job);
      if (url) previewArtwork(art, url, job.job_id, signal);
      else art.append(element('p', 'No artwork supplied.'));
    });
    return details;
  }

  async function previewArtwork(art, url, jobId, signal) {
    const link = element('a', jobControls ? 'Download artwork PDF' : 'Open PDF ↗');
    link.href = new URL(url, document.baseURI).href;
    if (jobControls) link.download = 'job-' + jobId + '.pdf';
    link.target = '_blank';
    link.rel = 'noopener noreferrer';
    const status = element('p', 'Loading preview…');
    status.setAttribute('role', 'status');
    art.append(status, link);
    let task;
    try {
      const base = new URL(pdfBase, document.baseURI);
      const [response, pdf] = await Promise.all([fetch(url, {signal}), import(new URL('pdf.min.js', base).href)]);
      if (!response.ok) {
        link.remove();
        status.textContent = 'Artwork file unavailable.';
        return;
      }
      const bytes = await response.arrayBuffer();
      if (signal.aborted) return;
      pdf.GlobalWorkerOptions.workerSrc = new URL('pdf.worker.min.js', base).href;
      task = pdf.getDocument({data: bytes, wasmUrl: new URL('wasm/', base).href, isEvalSupported: false});
      const file = await task.promise;
      const first = await file.getPage(1);
      const {width, height} = first.getViewport({scale: 1});
      const viewport = first.getViewport({scale: 1200 / Math.max(width, height)});
      const canvas = document.createElement('canvas');
      canvas.width = Math.ceil(viewport.width);
      canvas.height = Math.ceil(viewport.height);
      canvas.setAttribute('role', 'img');
      canvas.setAttribute('aria-label', 'Artwork preview for job #' + jobId);
      await first.render({canvas, viewport}).promise;
      if (signal.aborted) return;
      status.before(canvas);
      status.textContent = 'Page 1 of ' + file.numPages;
    } catch (error) {
      if (!signal.aborted) status.textContent = 'Preview unavailable. Use the PDF link to view the artwork.';
    } finally {
      if (task) await task.destroy();
    }
  }

  function deliveryRow(order) {
    const details = element('details', '', 'proof-delivery');
    const summary = document.createElement('summary');
    const addresses = order.addresses || (order.shipping ? [order.shipping] : []);
    const location = address => [address.town_city, address.postcode, address.country].filter(Boolean).join(', ');
    const label = addresses.length > 1 ? addresses.length + ' addresses' : location(addresses[0] || {});
    summary.append(element('strong', 'Delivery Options'), element('small', label || 'No destination recorded'));
    const info = element('div', '', 'delivery-info');
    (addresses.length ? addresses : [{}]).forEach((address, index) => {
      const destination = [
        [address.first_name, address.last_name].filter(Boolean).join(' '), address.company_name,
        address.street_address_1, address.street_address_2, location(address)
      ].filter(Boolean).join('\n');
      const fields = [
        [addresses.length > 1 ? 'Delivery address ' + (index + 1) : 'Delivery address', destination || 'Not recorded'],
        ['Contact', [address.email, address.phone].filter(Boolean).join('\n') || 'Not recorded']
      ];
      if (!index && 'shipping_total' in order) fields.push(['Order delivery charge', money(order.shipping_total, order.currency)]);
      info.append(facts(fields));
    });
    info.append(element('h3', 'Current delivery options by job'));
    details.append(summary, info);
    details.addEventListener('toggle', async () => {
      if (!details.open || info.querySelector('p, .delivery-job')) return;
      const status = element('p', 'Loading delivery options…');
      info.append(status);
      try {
        const { commonDelivery } = await import('../delivery_options/common_delivery.js');
        for (const job of order.jobs) {
          const line = element('div', '', 'delivery-job');
          line.append(element('strong', ['Job #' + job.job_id, job.product].filter(Boolean).join(' · ')));
          const catalog = job.delivery;
          let text = 'Options unavailable';
          if (catalog) {
            // Same base-tier rule as the cart. Extra tiers are resolved by commonDelivery.
            const baseIds = catalog.variations.filter(v => v.mode === 'prices').map(v => v.id);
            const tier = item => catalog.prices.find(p => p.variationId === item.id);
            const bases = job.options.filter(item => baseIds.includes(item.id) && tier(item));
            const base = bases.find(item => Number(item.price) > 0) || bases[bases.length - 1];
            const result = commonDelivery(catalog, job.options.map(item => item.id), base && tier(base).id,
              job.quantity, Math.round(Number(job.subtotal) * 100));
            text = result.configured ? 'No common delivery time' : 'No delivery times configured';
            if (result.options.length) text = result.options.map(option =>
              option.days + (option.days === 1 ? ' working day' : ' working days') + ' · ' +
              (option.pence ? '+' + money(option.pence / 100, 'GBP') : 'Free')).join('\n');
          }
          line.append(element('span', text));
          info.append(line);
        }
        status.remove();
      } catch (error) {
        status.textContent = 'Delivery options are temporarily unavailable.';
      }
    });
    return details;
  }

  return {proofJob, deliveryRow};
}
