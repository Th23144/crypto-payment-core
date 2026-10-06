<?php
namespace CryptoPaymentRuntime\Checkout;

final class BrowserCheckoutRenderer {
    public static function render():string {
        return <<<'HTML'
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <meta name="robots" content="noindex,nofollow,noarchive">
  <title>Crypto payment</title>
  <link rel="stylesheet" href="/assets/checkout.css">
  <script defer src="/assets/vendor/qrcodegen.min.js"></script>
  <script defer src="/assets/checkout.js"></script>
</head>
<body>
  <main class="checkout-shell">
    <section class="checkout-card" aria-labelledby="checkout-title">
      <header class="checkout-header">
        <div>
          <p class="eyebrow">Self-hosted checkout</p>
          <h1 id="checkout-title">Crypto payment</h1>
          <p id="checkout-message" class="checkout-message" hidden></p>
        </div>
        <div id="status-pill" class="status-pill" data-tone="neutral" aria-live="polite">Loading</div>
      </header>

      <div id="loading-state" class="loading-state" aria-live="polite">
        <span class="spinner" aria-hidden="true"></span>
        <span>Loading payment request…</span>
      </div>

      <div id="error-state" class="error-state" hidden>
        <strong>Checkout is temporarily unavailable.</strong>
        <span id="error-message">The payment state could not be loaded.</span>
        <button id="retry-button" class="secondary-button" type="button">Retry</button>
      </div>

      <div id="checkout-content" class="checkout-content" hidden>
        <section class="payment-primary" aria-label="Payment request">
          <div id="qr-panel" class="qr-panel">
            <svg id="qr-code" class="qr-code" role="img" aria-label="Payment QR code"></svg>
            <p id="qr-caption" class="qr-caption">Scan with a compatible wallet</p>
          </div>
          <div class="amount-block">
            <span class="field-label">Amount due</span>
            <strong id="amount-due" class="amount-due">—</strong>
            <span id="countdown" class="countdown">—</span>
          </div>
          <div class="action-row">
            <button id="copy-amount" class="secondary-button" type="button">Copy amount</button>
            <a id="open-wallet" class="primary-button" href="#" rel="noreferrer noopener" hidden>Open wallet</a>
          </div>
          <div id="wallet-options" class="wallet-options" aria-label="Wallet-specific launch options" hidden></div>
        </section>

        <section class="payment-details" aria-label="Payment details">
          <div class="detail-row"><span class="field-label">Asset</span><strong id="asset-value">—</strong></div>
          <div class="detail-row"><span class="field-label">Network</span><strong id="network-value">—</strong></div>
          <div class="detail-row detail-stack">
            <span class="field-label">Recipient</span>
            <code id="recipient-value" class="break-value">—</code>
            <button id="copy-recipient" class="text-button" type="button">Copy address</button>
          </div>
          <div id="token-row" class="detail-row detail-stack" hidden>
            <span class="field-label">Token contract / mint</span>
            <code id="token-value" class="break-value">—</code>
          </div>
        </section>

        <aside class="network-warning">
          <strong>Verify the network before sending.</strong>
          <span id="network-warning-text">Send only the displayed asset on the displayed network to this recipient.</span>
        </aside>

        <section class="status-panel" aria-live="polite">
          <strong id="status-title">Waiting for payment</strong>
          <p id="status-detail">This page refreshes automatically.</p>
        </section>
      </div>

      <footer class="checkout-footer">
        <p>Never share a seed phrase, private key, or signing key with this checkout.</p>
        <p>Payment status refreshes from this self-hosted runtime.</p>
      </footer>
    </section>
  </main>
</body>
</html>
HTML;
    }
}
