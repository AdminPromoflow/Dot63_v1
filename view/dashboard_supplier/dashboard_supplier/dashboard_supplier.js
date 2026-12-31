class ClassDashboardSupplier {
  constructor() {
    document.getElementById("button_new_product")?.addEventListener("click", () => this.createNewProduct());
    this.url = "../../controller/order/supplier.php";
    this.cards = document.querySelectorAll(".ds-grid [data-filter]");
    this.search = document.getElementById("orders-search");
    this.filter = document.getElementById("orders-filter");
    this.table = document.querySelector(".ds-orders-table");
    this.rows = document.getElementById("orders-rows");
    this.empty = document.getElementById("orders-empty");
    this.retry = document.getElementById("orders-retry");
    this.feedback = document.getElementById("orders-feedback");
    this.pagination = document.querySelector(".ds-pagination");
    this.previous = document.getElementById("orders-previous");
    this.next = document.getElementById("orders-next");
    this.dialog = document.getElementById("order-dialog");
    this.form = document.getElementById("order-form");
    this.detail = document.getElementById("order-detail");
    this.message = document.getElementById("order-message");
    this.save = document.getElementById("order-save");
    this.page = 1;
    this.stages = new Map([
      ["ordered", "New order"], ["pending_proof", "Pending proof"],
      ["in_production", "In production"], ["shipped", "Shipped"], ["delivered", "Delivered"]
    ]);

    this.search.addEventListener("input", () => {
      clearTimeout(this.timer);
      this.timer = setTimeout(() => this.loadOrders(1), 250);
    });
    this.filter.addEventListener("change", () => this.loadOrders(1));
    this.cards.forEach(card => card.addEventListener("click", () => this.filterOrders(card.dataset.filter)));
    document.getElementById("orders-refresh").addEventListener("click", () => this.loadOrders());
    this.retry.addEventListener("click", () => this.retry.dataset.action === "clear" ? this.filterOrders("all") : this.loadOrders());
    this.previous.addEventListener("click", () => this.changePage(-1));
    this.next.addEventListener("click", () => this.changePage(1));
    this.rows.addEventListener("click", event => {
      const button = event.target.closest("[data-order]");
      if (button) this.openOrder(Number(button.dataset.order));
    });
    this.form.addEventListener("change", () => { this.save.disabled = !this.changes().length; });
    this.form.addEventListener("submit", event => {
      event.preventDefault();
      this.saveOrder();
    });
    this.form.querySelectorAll("[data-close]").forEach(button => {
      button.addEventListener("click", () => this.dialog.close());
    });
    this.dialog.addEventListener("cancel", event => {
      if (this.saving) event.preventDefault();
    });
    this.dialog.addEventListener("close", () => this.detailRequest?.abort());
    this.loadOrders();
  }

  filterOrders(filter) {
    this.filter.value = filter;
    this.search.value = "";
    this.loadOrders(1);
  }

  changePage(offset) {
    this.loadOrders(this.page + offset);
    document.querySelector(".ds-orders").scrollIntoView({ block: "start" });
  }

  async loadOrders(page = this.page, feedback = "") {
    clearTimeout(this.timer);
    this.listRequest?.abort();
    this.listRequest = new AbortController();
    const { signal } = this.listRequest;
    const data = { action: "list", filter: this.filter.value, search: this.search.value.trim(), page };
    this.feedback.textContent = feedback;
    this.feedback.hidden = !feedback;
    this.table.setAttribute("aria-busy", "true");
    this.cards.forEach(card => {
      card.setAttribute("aria-pressed", String(card.dataset.filter === data.filter && !data.search));
    });
    try {
      const result = await this.makeRequest(this.url, data, { requireSuccess: true, signal });
      if (signal.aborted) return;
      this.showProfile(result.supplier);
      this.cards.forEach(card => {
        card.querySelector(".stat-num").textContent = result.counts[card.dataset.filter];
      });
      this.page = result.page;
      this.rows.replaceChildren(...result.orders.map(order => this.orderRow(order)));
      if (!result.total) {
        if (data.search || data.filter !== "all") {
          this.showEmpty("No matching orders", "Try another search or status.", "clear");
        } else {
          this.showEmpty("No orders yet", "Orders for your products will appear here as customers check out.");
        }
        return;
      }
      this.empty.hidden = true;
      this.table.hidden = false;
      this.pagination.hidden = false;
      document.getElementById("orders-count").textContent = `${result.total} order${result.total === 1 ? "" : "s"}`;
      document.getElementById("orders-pages").hidden = result.pages === 1;
      document.getElementById("orders-page").textContent = `${this.page} of ${result.pages}`;
      this.previous.disabled = this.page === 1;
      this.next.disabled = this.page === result.pages;
    } catch (error) {
      if (signal.aborted) return;
      this.cards.forEach(card => { card.querySelector(".stat-num").textContent = "—"; });
      this.showEmpty("Could not load orders", error.message, "retry");
    } finally {
      if (!signal.aborted) this.table.removeAttribute("aria-busy");
    }
  }

  showEmpty(title, description, action = "") {
    this.pagination.hidden = this.table.hidden = true;
    this.empty.hidden = false;
    this.empty.querySelector("h3").textContent = title;
    this.empty.querySelector("p").textContent = description;
    this.retry.hidden = !action;
    this.retry.dataset.action = action;
    this.retry.textContent = action === "clear" ? "Clear filters" : "Try again";
  }

  showProfile(supplier) {
    const profile = document.getElementById("supplier-info");
    const name = supplier.contact_name || supplier.company_name || "Supplier";
    profile.querySelector(".avatar").textContent = name.charAt(0).toUpperCase();
    profile.querySelector(".title").textContent = name;
    profile.querySelector(".muted").textContent = supplier.email;
    profile.querySelectorAll("[data-field]").forEach(field => {
      field.textContent = supplier[field.dataset.field] || "—";
    });
    profile.hidden = false;
  }

  element(tag, text = "", className = "") {
    const node = document.createElement(tag);
    node.className = className;
    node.textContent = text;
    return node;
  }

  money(value, currency) {
    if (value == null || value === "" || !Number.isFinite(Number(value))) return "—";
    return Number(value).toLocaleString("en-GB", {
      style: "currency", currency: /^[a-z]{3}$/i.test(currency || "") ? currency : "GBP"
    });
  }

  date(value) {
    const date = new Date((value || "").replace(" ", "T"));
    if (Number.isNaN(date.getTime())) return "—";
    return date.toLocaleDateString("en-GB", { day: "numeric", month: "short", year: "numeric" });
  }

  badge(status) {
    const label = this.stages.get(status) || (status || "Unknown").replaceAll("_", " ");
    const badge = this.element("span", label.charAt(0).toUpperCase() + label.slice(1), "ds-badge");
    badge.dataset.stage = status;
    return badge;
  }

  orderRow(order) {
    const row = this.element("tr");
    const ref = this.element("td", "#" + order.order_id);
    ref.append(this.element("small", this.date(order.created_at)));
    const product = this.element("td", order.product || "Unnamed product");
    if (order.job_count > 1) product.append(this.element("small", `+${order.job_count - 1} more`));
    const paid = order.payment_status === "paid";
    const status = this.element("td");
    const stages = paid ? (order.stages || "").split(",") : [order.payment_status];
    stages.forEach(stage => status.append(this.badge(stage)));
    const action = this.element("td");
    const button = this.element("button", paid ? "Manage" : "View", "ds-manage");
    button.type = "button";
    button.dataset.order = order.order_id;
    button.setAttribute("aria-label", `${button.textContent} order #${order.order_id}`);
    action.append(button);
    row.append(ref, this.element("td", order.customer || "—"), product, status,
      this.element("td", this.money(order.subtotal, order.currency)), action);
    return row;
  }

  async openOrder(orderId) {
    this.detailRequest = new AbortController();
    const { signal } = this.detailRequest;
    this.orderId = orderId;
    document.getElementById("order-title").textContent = `Order #${orderId}`;
    this.save.disabled = this.save.hidden = true;
    this.message.textContent = "";
    this.detail.textContent = "Loading order…";
    this.dialog.showModal();
    try {
      const data = { action: "detail", order_id: orderId };
      const { order } = await this.makeRequest(this.url, data, { requireSuccess: true, signal });
      if (signal.aborted) return;
      this.drawOrder(order);
      this.detail.scrollTop = 0;
    } catch (error) {
      if (!signal.aborted) this.detail.textContent = error.message;
    }
  }

  drawOrder(order) {
    const paid = order.payment_status === "paid";
    const summary = this.element("div", "", "ds-detail-summary");
    summary.append(this.badge(order.payment_status), this.element("span", this.date(order.created_at)),
      this.element("strong", `Your subtotal ${this.money(order.subtotal, order.currency)}`));
    this.detail.replaceChildren(summary);
    if (paid) {
      const customer = this.element("div", "", "ds-address");
      customer.append(this.element("strong", "Customer"),
        this.element("p", [order.customer, order.customer_email].filter(Boolean).join("\n") || "Not recorded"));
      const address = order.shipping || {};
      const delivery = [
        [address.first_name, address.last_name].filter(Boolean).join(" "), address.company_name,
        address.street_address_1, address.street_address_2,
        [address.town_city, address.postcode].filter(Boolean).join(" "), address.country,
        address.phone, address.email !== order.customer_email ? address.email : ""
      ];
      const shipping = this.element("div", "", "ds-address");
      shipping.append(this.element("strong", "Delivery"), this.element("p", delivery.filter(Boolean).join("\n") || "Not recorded"));
      const contacts = this.element("div", "", "ds-contacts");
      contacts.append(customer, shipping);
      this.detail.append(contacts);
      const email = this.element("button", "Email manufacturer", "ds-manage");
      email.type = "button";
      email.id = "email-manufacturer";
      email.dataset.dispatchOrder = order.order_id;
      this.detail.append(email);
    } else {
      this.detail.append(this.element("p", "Payment has not been confirmed. Production changes, artwork and delivery details are unavailable.", "ds-notice"));
    }
    order.jobs.forEach(job => this.detail.append(this.jobCard(job, order.currency, paid)));
    this.detail.append(this.element("p", "Subtotals include only your products, before order discounts and shipping.", "ds-caption"));
    this.save.hidden = !this.detail.querySelector("select");
  }

  jobCard(job, currency, paid) {
    const card = this.element("article", "", "ds-job");
    const heading = this.element("div", "", "ds-job-heading");
    const product = this.element("div");
    product.append(this.element("small", [`Job #${job.job_id}`, job.sku].filter(Boolean).join(" · ")),
      this.element("h3", job.product || "Unnamed product"));
    heading.append(product, this.element("strong", this.money(job.subtotal, currency)));
    card.append(heading, this.element("p", `${job.quantity} units × ${this.money(job.price_per_unit, currency)} per unit`));
    const options = this.element("ul");
    for (const option of job.options) {
      const item = this.element("li", [option.name, option.sku].filter(Boolean).join(" · ") || "Option");
      item.append(this.element("span", `${option.quantity || "—"} × ${this.money(option.price, currency)}`));
      options.append(item);
    }
    card.append(options);
    if (paid) {
      const controls = this.element("div", "", "ds-job-controls");
      if (job.artwork) {
        const link = this.element("a", "Download artwork PDF", "ds-link");
        link.href = "../../" + job.artwork;
        link.download = `order-${this.orderId}-job-${job.job_id}.pdf`;
        controls.append(link);
      } else {
        controls.append(this.element("small", "No artwork supplied"));
      }
      if (this.stages.has(job.status)) {
        const select = this.element("select");
        select.setAttribute("aria-label", `Status for job #${job.job_id}`);
        select.dataset.job = job.job_id;
        select.dataset.from = job.status;
        this.stages.forEach((text, value) => select.add(new Option(text, value)));
        select.value = job.status;
        controls.append(select);
      } else {
        controls.append(this.badge(job.status));
      }
      card.append(controls);
    }
    return card;
  }

  changes() {
    return Array.from(this.detail.querySelectorAll("select[data-job]"))
      .filter(select => select.value !== select.dataset.from)
      .map(select => ({ job_id: Number(select.dataset.job), from: select.dataset.from, status: select.value }));
  }

  async saveOrder() {
    const changes = this.changes();
    if (this.saving || !changes.length) return;
    this.saving = true;
    this.message.textContent = "Saving…";
    const controls = this.form.querySelectorAll("button, select");
    controls.forEach(control => { control.disabled = true; });
    try {
      const data = { action: "update", order_id: this.orderId, changes };
      await this.makeRequest(this.url, data, { requireSuccess: true });
      this.dialog.close();
      this.loadOrders(this.page, `Order #${this.orderId} updated.`);
    } catch (error) {
      this.message.textContent = error.message;
    } finally {
      this.saving = false;
      controls.forEach(control => { control.disabled = false; });
    }
  }

  async createNewProduct() {
    const url = "../../controller/products/product.php";
    const data = {
      action: "create_new_product"
    };
    try {
      const response = await this.makeRequest(url, data);
      const sku = response["sku"];
      const sku_variation = response["all_variation"]["variation"]["SKU"];
      if (response["success"]) {
        window.location.href = `../../view/category/index.php?sku=${encodeURIComponent(sku)}&sku_variation=${encodeURIComponent(sku_variation)}`;
      }
    } catch (error) {
      console.error("Error:", error);
    }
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
const classDashboardSupplier = new ClassDashboardSupplier();
