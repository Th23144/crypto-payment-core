(function () {
  "use strict";

  function q(selector, context) {
    return (context || document).querySelector(selector);
  }

  function qa(selector, context) {
    return Array.prototype.slice.call((context || document).querySelectorAll(selector));
  }

  var root = q("[data-sf-p2-crypto-workspace]");
  var bootstrapNode = q("#sf-crypto-workspace-bootstrap");
  if (!root || !bootstrapNode) return;

  var bootstrap;
  try {
    bootstrap = JSON.parse(bootstrapNode.textContent || "{}");
  } catch (error) {
    return;
  }

  if (!bootstrap || bootstrap.schema !== "sf_crypto_workspace_bootstrap" || !bootstrap.workspace_token) {
    return;
  }

  var currentInvoice = null;
  var currentPayload = null;
  var requestBusy = false;
  var focusTimer = 0;

  var preparing = q("[data-sf-p2-preparing]", root);
  var preparingMessage = q("[data-sf-p2-preparing-message]", root);
  var ready = q("[data-sf-p2-ready]", root);
  var state = q("[data-sf-p2-state]", root);
  var stateMark = q("[data-sf-p2-state-mark]", root);
  var stateEyebrow = q("[data-sf-p2-state-eyebrow]", root);
  var stateTitle = q("[data-sf-p2-state-title]", root);
  var stateMessage = q("[data-sf-p2-state-message]", root);
  var stateActions = q("[data-sf-p2-state-actions]", root);
  var statusCard = q("[data-sf-p2-status-card]", root);
  var statusTitle = q("[data-sf-p2-status-title]", root);
  var statusMessage = q("[data-sf-p2-status-message]", root);
  var statusBadge = q("[data-sf-p2-status-badge]", root);
  var summaryState = q("[data-sf-p2-summary-state]", root);
  var summaryMessage = q("[data-sf-p2-summary-message]", root);
  var summaryFact = q("[data-sf-p2-summary-fact]", root);
  var invoiceIdNode = q("[data-sf-p2-invoice-id]", root);
  var assetNode = q("[data-sf-p2-asset]", root);
  var networkNode = q("[data-sf-p2-network]", root);
  var environmentNode = q("[data-sf-p2-environment]", root);
  var amountNode = q("[data-sf-p2-amount]", root);
  var addressNode = q("[data-sf-p2-address]", root);
  var transferComplete = q("[data-sf-p2-transfer-complete]", root);
  var hashForm = q("[data-sf-p2-hash-form]", root);
  var hashInput = q("[data-sf-p2-hash-input]", root);
  var hashError = q("[data-sf-p2-hash-error]", root);
  var verifyButton = q("[data-sf-p2-verify]", root);
  var refreshButton = q("[data-sf-p2-refresh]", root);
  var recoveryButton = q("[data-sf-p2-copy-recovery]", root);
  var sandboxButton = q("[data-sf-p2-sandbox]", root);

  function headers(json) {
    var result = {
      "X-SF-Workspace-Token": bootstrap.workspace_token
    };
    if (bootstrap.wp_rest_nonce) {
      result["X-WP-Nonce"] = bootstrap.wp_rest_nonce;
    }
    if (json) {
      result["Content-Type"] = "application/json";
    }
    return result;
  }

  async function request(url, options) {
    var settings = options || {};
    var method = settings.method || "GET";
    var body = settings.body;
    var response;
    var text = "";
    var data = null;

    try {
      response = await fetch(url, {
        method: method,
        headers: headers(body !== undefined),
        body: body !== undefined ? JSON.stringify(body) : undefined,
        credentials: "same-origin",
        cache: "no-store",
        referrer: window.location.href
      });
      text = await response.text();
      try {
        data = text ? JSON.parse(text) : null;
      } catch (ignore) {
        data = null;
      }
      return { ok: response.ok, status: response.status, data: data, text: text };
    } catch (error) {
      return {
        ok: false,
        status: 0,
        data: {
          success: false,
          code: "network_error",
          message: "The payment service could not be reached. Check your connection and try again.",
          retryable: true
        },
        text: String(error)
      };
    }
  }

  function setBusy(busy) {
    requestBusy = !!busy;
    root.classList.toggle("is-busy", requestBusy);
    if (verifyButton) verifyButton.disabled = requestBusy;
    if (refreshButton) refreshButton.disabled = requestBusy;
    if (sandboxButton) sandboxButton.disabled = requestBusy;
  }

  function setPreparing(message) {
    if (preparing) preparing.hidden = false;
    if (ready) ready.hidden = true;
    if (state) state.hidden = true;
    if (preparingMessage && message) preparingMessage.textContent = message;
    if (summaryState) summaryState.textContent = "Preparing payment";
    if (summaryMessage) summaryMessage.textContent = message || "Creating or restoring the secure invoice.";
    if (summaryFact) summaryFact.textContent = "Preparing invoice";
  }

  function clearStateClasses() {
    if (!state) return;
    state.classList.remove("is-error", "is-retry", "is-review", "is-terminal", "is-success");
  }

  function showState(kind, title, message, options) {
    options = options || {};
    if (!state) return;
    clearStateClasses();
    if (kind) state.classList.add("is-" + kind);
    state.hidden = false;
    if (stateMark) stateMark.textContent = options.mark || (kind === "success" ? "✓" : "!");
    if (stateEyebrow) stateEyebrow.textContent = options.eyebrow || "Payment status";
    if (stateTitle) stateTitle.textContent = title || "Payment status";
    if (stateMessage) stateMessage.textContent = message || "";
    if (stateActions) {
      stateActions.innerHTML = "";
      (options.actions || []).forEach(function (action) {
        var button = document.createElement("button");
        button.type = "button";
        button.textContent = action.label;
        button.addEventListener("click", action.onClick);
        stateActions.appendChild(button);
      });
    }
  }

  function hideState() {
    if (state) state.hidden = true;
  }

  function setStatusVisual(paymentState, title, message, badge) {
    if (statusCard) statusCard.setAttribute("data-payment-state", paymentState || "waiting_payment");
    if (statusTitle) statusTitle.textContent = title;
    if (statusMessage) statusMessage.textContent = message;
    if (statusBadge) statusBadge.textContent = badge;
    if (summaryState) summaryState.textContent = title;
    if (summaryMessage) summaryMessage.textContent = message;
    if (summaryFact) summaryFact.textContent = badge;
  }

  function fillInvoice(invoice) {
    currentInvoice = invoice || null;
    if (!invoice) return;
    if (invoiceIdNode) invoiceIdNode.textContent = invoice.invoice_id || "—";
    if (assetNode) assetNode.textContent = invoice.asset_code || "USDT";
    if (networkNode) networkNode.textContent = invoice.network_label || "TRON / TRC20";
    if (environmentNode) {
      var env = invoice.environment || "mainnet";
      environmentNode.textContent = env.charAt(0).toUpperCase() + env.slice(1);
    }
    if (amountNode) amountNode.textContent = invoice.expected_amount_decimal ? invoice.expected_amount_decimal + " USDT" : "—";
    if (addressNode) addressNode.textContent = invoice.receiver_address || "—";
  }

  function canSubmit(payload) {
    return !!(payload && payload.actions && payload.actions.can_submit_tx);
  }

  function updateControls(payload) {
    var actions = payload && payload.actions ? payload.actions : {};
    var submitAllowed = !!actions.can_submit_tx;
    if (transferComplete) transferComplete.hidden = !submitAllowed;
    if (hashForm && !submitAllowed) hashForm.hidden = true;
    if (refreshButton) refreshButton.hidden = actions.can_refresh === false;
    if (sandboxButton) sandboxButton.hidden = !actions.can_sandbox;
  }

  function paymentConfirmed(payload) {
    return !!(
      payload &&
      ((payload.payment && payload.payment.confirmed === true) ||
        (payload.actions && (payload.actions.can_enter_step_04 === true || payload.actions.reload_for_canonical_result === true)))
    );
  }

  function scheduleCanonicalReload() {
    if (root.classList.contains("is-confirmed")) return;
    root.classList.add("is-confirmed");
    window.setTimeout(function () {
      window.location.reload();
    }, 900);
  }

  function renderPayload(payload) {
    if (!payload) return;
    currentPayload = payload;
    if (preparing) preparing.hidden = true;

    if (paymentConfirmed(payload)) {
      if (ready) ready.hidden = false;
      fillInvoice(payload.invoice);
      updateControls(payload);
      setStatusVisual("paid_confirmed", "Payment confirmed", "The server has confirmed this payment. Opening your WooCommerce order result…", "Confirmed");
      showState("success", "Payment confirmed.", "The server has confirmed this payment. Your order result will open automatically.", { mark: "✓", eyebrow: "Settlement confirmed" });
      scheduleCanonicalReload();
      return;
    }

    var orderStatus = payload.order && payload.order.status ? payload.order.status : "";
    var code = payload.code || "";
    var invoice = payload.invoice || null;
    var invoiceStatus = invoice && invoice.status ? invoice.status : "";

    if (invoice) {
      if (ready) ready.hidden = false;
      fillInvoice(invoice);
    }

    updateControls(payload);

    if (code === "order_terminal" || ["cancelled", "refunded", "completed", "trash"].indexOf(orderStatus) !== -1 || invoiceStatus === "cancelled") {
      if (ready) ready.hidden = true;
      setStatusVisual("cancelled", "Payment unavailable", payload.message || "This order can no longer accept payment.", "Order closed");
      showState("terminal", "This payment session is closed.", payload.message || "This order can no longer accept payment.", { eyebrow: "Order status" });
      return;
    }

    if (code === "manual_review" || invoiceStatus === "manual_review") {
      if (ready) ready.hidden = false;
      setStatusVisual("manual_review", "Review required", payload.message || "Payment verification requires store review.", "Manual review");
      showState("review", "Payment review required.", payload.message || "Please do not submit another transaction while the store reviews this payment.", { eyebrow: "Verification paused" });
      return;
    }

    if (code === "verification_failed" || invoiceStatus === "verification_failed") {
      if (ready) ready.hidden = false;
      var rejectMessage = invoice && invoice.reject_message ? invoice.reject_message : (payload.message || "The latest transaction could not be verified.");
      setStatusVisual("verification_failed", "Verification failed", rejectMessage, "Try another hash");
      showState("error", "We could not verify that transaction.", rejectMessage, { eyebrow: "Verification result" });
      if (hashForm && canSubmit(payload)) hashForm.hidden = false;
      if (transferComplete && canSubmit(payload)) transferComplete.setAttribute("aria-expanded", "true");
      return;
    }

    if (invoice) {
      hideState();
      setStatusVisual("waiting_payment", "Waiting for payment", "Your order is reserved but not paid. Complete the transfer and submit the transaction hash below.", "Order on hold");
    }
  }

  function isAuthFailure(result) {
    var code = result && result.data && result.data.code ? result.data.code : "";
    return result && [401, 403].indexOf(result.status) !== -1 && (
      code.indexOf("token") !== -1 ||
      code.indexOf("workspace") !== -1 ||
      code.indexOf("nonce") !== -1 ||
      code.indexOf("actor") !== -1
    );
  }

  function handleRequestFailure(result, context) {
    var payload = result && result.data ? result.data : null;
    var code = payload && payload.code ? payload.code : "request_failed";
    var message = payload && payload.message ? payload.message : "The payment service could not complete this request.";

    if (isAuthFailure(result)) {
      showState("retry", "Secure session needs to be refreshed.", message, {
        eyebrow: "Workspace authorization",
        actions: [{ label: "Reload secure payment", onClick: function () { window.location.reload(); } }]
      });
      return;
    }

    if (context === "hash" && code === "invalid_format") {
      if (hashError) {
        hashError.textContent = message;
        hashError.hidden = false;
      }
      return;
    }

    if (context === "hash" && code === "rate_limited") {
      if (hashError) {
        hashError.textContent = message;
        hashError.hidden = false;
      }
      showState("retry", "Please wait before trying again.", message, { eyebrow: "Verification limit" });
      return;
    }

    if (payload && payload.retryable) {
      if (ready && currentInvoice) ready.hidden = false;
      setStatusVisual("temporary_error", "Verification temporarily unavailable", message, "Retry available");
      showState("retry", context === "invoice" ? "Invoice temporarily unavailable." : "Verification temporarily unavailable.", message, {
        eyebrow: "Temporary service issue",
        actions: [{
          label: context === "invoice" ? "Retry preparing invoice" : "Refresh status",
          onClick: context === "invoice" ? createInvoice : refreshStatus
        }]
      });
      return;
    }

    if (payload) {
      renderPayload(payload);
      if (!payload.success && code !== "verification_failed" && code !== "manual_review" && code !== "order_terminal") {
        showState("error", "Payment request could not be completed.", message, { eyebrow: "Payment workspace" });
      }
      return;
    }

    showState("retry", "Payment service unavailable.", message, {
      eyebrow: "Connection issue",
      actions: [{ label: "Try again", onClick: refreshStatus }]
    });
  }

  async function getWorkspace() {
    var result = await request(bootstrap.routes.workspace);
    if (!result.ok || !result.data) {
      handleRequestFailure(result, "workspace");
      return null;
    }
    renderPayload(result.data);
    return result.data;
  }

  async function createInvoice() {
    if (requestBusy) return;
    setBusy(true);
    setPreparing("Creating or restoring your secure invoice. Payment details will appear after the server returns the invoice.");
    var result = await request(bootstrap.routes.invoice, { method: "POST", body: {} });
    setBusy(false);
    if (!result.ok || !result.data || !result.data.success) {
      if (preparing) preparing.hidden = true;
      handleRequestFailure(result, "invoice");
      return;
    }
    renderPayload(result.data);
  }

  async function refreshStatus() {
    if (requestBusy) return;
    setBusy(true);
    var result = await request(bootstrap.routes.payment_status);
    setBusy(false);
    if (!result.ok || !result.data) {
      handleRequestFailure(result, "status");
      return;
    }
    renderPayload(result.data);
  }

  async function submitHash(event) {
    event.preventDefault();
    if (requestBusy || !currentInvoice || !currentInvoice.invoice_id) return;
    var hash = hashInput ? String(hashInput.value || "").trim() : "";
    if (hashError) hashError.hidden = true;
    if (!/^[a-fA-F0-9]{64}$/.test(hash)) {
      if (hashError) {
        hashError.textContent = "Enter the 64-character TRON transaction hash from your wallet or exchange history.";
        hashError.hidden = false;
      }
      if (hashInput) hashInput.focus();
      return;
    }

    setBusy(true);
    if (verifyButton) verifyButton.textContent = "Verifying…";
    setStatusVisual("waiting_payment", "Verifying transaction", "The server is checking the submitted TRON transaction. Do not close this page yet.", "Server verification");

    var url = bootstrap.routes.transaction_template.replace("{invoice_id}", encodeURIComponent(currentInvoice.invoice_id));
    var result = await request(url, { method: "POST", body: { tx_hash: hash } });

    setBusy(false);
    if (verifyButton) verifyButton.textContent = "Verify payment →";

    if (!result.data || !result.ok || result.data.success === false) {
      handleRequestFailure(result, "hash");
      return;
    }

    renderPayload(result.data);
  }

  async function runSandbox() {
    if (requestBusy || !currentInvoice || !currentInvoice.invoice_id || !currentPayload || !currentPayload.actions || !currentPayload.actions.can_sandbox) return;
    if (!window.confirm("Simulate a successful crypto payment for this test order?")) return;
    setBusy(true);
    var url = bootstrap.routes.sandbox_template.replace("{invoice_id}", encodeURIComponent(currentInvoice.invoice_id));
    var result = await request(url, { method: "POST", body: {} });
    setBusy(false);
    if (!result.ok || !result.data) {
      handleRequestFailure(result, "sandbox");
      return;
    }
    renderPayload(result.data);
  }

  async function copyText(value, button, successLabel) {
    if (!value || value === "—") return;
    try {
      await navigator.clipboard.writeText(value);
      if (button) {
        var old = button.textContent;
        button.textContent = successLabel || "Copied";
        window.setTimeout(function () { button.textContent = old; }, 1400);
      }
    } catch (ignore) {
      if (button) button.textContent = "Copy unavailable";
    }
  }

  if (transferComplete) {
    transferComplete.addEventListener("click", function () {
      if (!hashForm || transferComplete.hidden) return;
      var expanded = transferComplete.getAttribute("aria-expanded") === "true";
      transferComplete.setAttribute("aria-expanded", expanded ? "false" : "true");
      hashForm.hidden = expanded;
      if (!expanded && hashInput) hashInput.focus();
    });
  }

  if (hashForm) hashForm.addEventListener("submit", submitHash);
  if (refreshButton) refreshButton.addEventListener("click", refreshStatus);
  if (sandboxButton) sandboxButton.addEventListener("click", runSandbox);
  if (recoveryButton) recoveryButton.addEventListener("click", function () {
    copyText(window.location.href, recoveryButton, "Recovery link copied");
  });

  qa("[data-sf-p2-copy]", root).forEach(function (button) {
    button.addEventListener("click", function () {
      var target = button.getAttribute("data-sf-p2-copy");
      var value = target === "amount"
        ? (currentInvoice && currentInvoice.expected_amount_decimal ? currentInvoice.expected_amount_decimal : "")
        : (currentInvoice && currentInvoice.receiver_address ? currentInvoice.receiver_address : "");
      copyText(value, button, "Copied");
    });
  });

  window.addEventListener("focus", function () {
    if (!currentInvoice || requestBusy || root.classList.contains("is-confirmed")) return;
    window.clearTimeout(focusTimer);
    focusTimer = window.setTimeout(refreshStatus, 250);
  });

  (async function init() {
    setPreparing("Creating or restoring your secure invoice. The exact amount and receiver address will appear only after the server returns the invoice.");
    var payload = await getWorkspace();
    if (!payload) return;
    if (paymentConfirmed(payload)) return;
    if (!payload.invoice && payload.actions && payload.actions.can_create_invoice) {
      await createInvoice();
      return;
    }
    if (payload.invoice) renderPayload(payload);
  })();
})();
