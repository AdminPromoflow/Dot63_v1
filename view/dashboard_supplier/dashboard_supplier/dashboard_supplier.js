import { createOrderView } from "../../global/order_details/order_details.js";

class ClassDashboardSupplier {
  constructor() {
    document.getElementById("button_new_product")?.addEventListener("click", () => this.createNewProduct());
    this.url = "../../controller/order/supplier.php";
    this.cards = [...document.querySelectorAll(".ds-grid [data-filter]")];
    this.search = document.getElementById("orders-search");
    this.tabs = [...document.querySelectorAll(".ds-tabs [role=tab]")];
    this.shortcuts = [...document.querySelectorAll(".ds-shortcuts [data-filter]")];
    this.panel = document.getElementById("orders-panel");
    this.list = document.getElementById("orders-list");
    this.rows = document.getElementById("orders-rows");
    this.empty = document.getElementById("orders-empty");
    this.retry = document.getElementById("orders-retry");
    this.feedback = document.getElementById("orders-feedback");
    this.pagination = document.querySelector(".ds-pagination");
    this.previous = document.getElementById("orders-previous");
    this.next = document.getElementById("orders-next");
    this.view = createOrderView({
      dotBase: "../..",
      pdfBase: document.querySelector(".dashboard_supplier").dataset.pdfBase,
      artworkUrl: (order, job) => job.artwork ? "../../" + job.artwork : null,
      jobControls: job => this.jobControls(job)
    });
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
    [...this.cards, ...this.tabs, ...this.shortcuts].forEach(button => {
      button.addEventListener("click", () => this.filterOrders(button.dataset.filter));
    });
    this.tabs.forEach((tab, index) => {
      tab.addEventListener("keydown", event => {
        const last = this.tabs.length - 1;
        const target = {ArrowLeft: index ? index - 1 : last, ArrowRight: index === last ? 0 : index + 1, Home: 0, End: last}[event.key];
        if (target === undefined) return;
        event.preventDefault();
        this.tabs[target].focus();
        this.tabs[target].click();
      });
    });
    document.getElementById("orders-refresh").addEventListener("click", () => this.loadOrders());
    this.retry.addEventListener("click", () => this.retry.dataset.action === "clear" ? this.filterOrders("all") : this.loadOrders());
    this.previous.addEventListener("click", () => this.changePage(-1));
    this.next.addEventListener("click", () => this.changePage(1));
    this.rows.addEventListener("keydown", event => {
      if (event.key === "Escape" && !this.saving) {
        const order = event.target.closest(".proof-order");
        if (order) {
          order.open = false;
          order.querySelector("summary").focus();
        }
      }
    });
    this.form.addEventListener("change", () => { this.save.disabled = !this.changes().length; });
    this.form.addEventListener("submit", event => {
      event.preventDefault();
      this.saveOrder();
    });
    const readFilter = () => {
      const key = location.hash.slice(1);
      this.filter = [...this.tabs, ...this.shortcuts].some(button => button.dataset.filter === key) ? key : "pending_proof";
      this.loadOrders(1);
    };
    window.addEventListener("hashchange", readFilter);
    readFilter();
  }

  filterOrders(filter) {
    this.filter = filter;
    this.search.value = "";
    history.replaceState(null, "", "#" + filter);
    this.loadOrders(1);
  }

  changePage(offset) {
    this.loadOrders(this.page + offset);
    document.querySelector(".ds-orders").scrollIntoView({ block: "start" });
  }

  async loadOrders(page = this.page, feedback = "") {
    clearTimeout(this.timer);
    this.detailRequest?.abort();
    this.form.hidden = true;
    this.listRequest?.abort();
    this.listRequest = new AbortController();
    const { signal } = this.listRequest;
    const data = { action: "list", filter: this.filter, search: this.search.value.trim(), page };
    this.feedback.textContent = feedback;
    this.feedback.hidden = !feedback;
    this.list.setAttribute("aria-busy", "true");
    const active = this.tabs.find(tab => tab.dataset.filter === data.filter);
    this.panel.setAttribute("aria-labelledby", active?.id || "supplier-orders-title");
    this.panel.setAttribute("role", active ? "tabpanel" : "region");
    [...this.cards, ...this.shortcuts].forEach(button => {
      button.setAttribute("aria-pressed", String(button.dataset.filter === data.filter));
    });
    this.tabs.forEach(tab => {
      tab.setAttribute("aria-selected", String(tab === active));
      tab.tabIndex = tab === (active || this.tabs[0]) ? 0 : -1;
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
        if (data.search || (result.counts.all && !active)) {
          this.showEmpty("No matching orders", "Try another search or status.", "clear");
        } else if (result.counts.all && active) {
          this.showEmpty("No orders in " + active.textContent, "Orders will appear here when their status changes.");
        } else {
          this.showEmpty("No orders yet", "Orders for your products will appear here as customers check out.");
        }
        return;
      }
      this.empty.hidden = true;
      this.list.hidden = false;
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
      if (!signal.aborted) this.list.removeAttribute("aria-busy");
    }
  }

  showEmpty(title, description, action = "") {
    this.pagination.hidden = this.list.hidden = true;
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
    const row = this.element("details", "", "proof-order");
    row.name = "supplier-orders";
    const heading = this.element("summary");
    heading.dataset.order = order.order_id;
    const ref = this.element("span", "Order #" + order.order_id, "ds-order-ref");
    ref.append(this.element("small", this.date(order.created_at)));
    const customer = this.element("span", order.customer || "—", "ds-order-customer");
    customer.append(this.element("small", order.product || "Unnamed product"));
    const status = this.element("span", "", "ds-order-status");
    const stages = order.payment_status === "paid" ? (order.stages || "").split(",") : [order.payment_status];
    stages.forEach(stage => status.append(this.badge(stage)));
    const amount = this.element("strong", this.money(order.subtotal, order.currency), "ds-order-total");
    amount.append(this.element("small", order.job_count + (Number(order.job_count) === 1 ? " job" : " jobs")));
    heading.append(ref, customer, status, amount);
    row.append(heading);
    row.addEventListener("toggle", () => {
      if (row.open) this.openOrder(Number(order.order_id), row);
    });
    return row;
  }

  async openOrder(orderId, row) {
    this.detailRequest?.abort();
    this.detailRequest = new AbortController();
    const {signal} = this.detailRequest;
    this.orderId = orderId;
    this.save.disabled = this.save.hidden = true;
    this.message.textContent = "";
    this.detail.textContent = "Loading jobs…";
    row.append(this.form);
    this.form.hidden = false;
    try {
      const data = {action: "detail", order_id: orderId};
      const {order} = await this.makeRequest(this.url, data, {requireSuccess: true, signal});
      if (signal.aborted) return;
      this.drawOrder(order, signal);
    } catch (error) {
      if (!signal.aborted) this.detail.textContent = error.message;
    }
  }

  drawOrder(order, signal) {
    const paid = order.payment_status === "paid";
    const jobs = this.element("div", "", "proof-content");
    jobs.append(...order.jobs.map(job => this.view.proofJob(order, job, signal)));
    this.detail.replaceChildren(jobs);
    if (!paid) {
      this.detail.append(this.element("p", "Payment has not been confirmed. Production changes, artwork and delivery details are unavailable.", "ds-notice"));
      return;
    }
    jobs.append(this.view.deliveryRow(order));
    const actions = this.element("div", "", "ds-contact");
    const customer = this.element("span", order.customer || "Customer");
    customer.append(this.element("small", order.customer_email || ""));
    const email = this.element("button", "Email manufacturer", "ds-manage");
    email.type = "button";
    email.id = "email-manufacturer";
    email.dataset.dispatchOrder = order.order_id;
    actions.append(customer, email);
    this.detail.append(actions);
    this.save.hidden = !order.jobs.some(job => this.stages.has(job.status));
  }

  jobControls(job) {
    if (!this.stages.has(job.status)) return this.badge(job.status);
    const group = this.element("fieldset", "", "ds-job-controls");
    group.append(this.element("legend", "Production status"));
    const buttons = this.element("div", "", "ds-status-options");
    this.stages.forEach((text, value) => {
      const label = this.element("label");
      const input = this.element("input");
      input.type = "radio";
      input.name = "status-" + job.job_id;
      input.value = value;
      input.dataset.job = job.job_id;
      input.dataset.from = job.status;
      input.checked = value === job.status;
      label.append(input, this.element("span", text));
      buttons.append(label);
    });
    group.append(buttons);
    return group;
  }

  changes() {
    return Array.from(this.detail.querySelectorAll("input[data-job]:checked"))
      .filter(input => input.value !== input.dataset.from)
      .map(input => ({ job_id: Number(input.dataset.job), from: input.dataset.from, status: input.value }));
  }

  async saveOrder() {
    const changes = this.changes();
    if (this.saving || !changes.length) return;
    const orderId = this.orderId;
    this.saving = true;
    this.message.textContent = "Saving…";
    const controls = this.form.querySelectorAll("button, input");
    controls.forEach(control => { control.disabled = true; });
    try {
      const data = { action: "update", order_id: orderId, changes };
      await this.makeRequest(this.url, data, { requireSuccess: true });
      this.loadOrders(this.page, `Order #${orderId} updated.`);
    } catch (error) {
      if (orderId === this.orderId) this.message.textContent = error.message;
    } finally {
      this.saving = false;
      controls.forEach(control => { control.disabled = false; });
      this.save.disabled = !this.changes().length;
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
