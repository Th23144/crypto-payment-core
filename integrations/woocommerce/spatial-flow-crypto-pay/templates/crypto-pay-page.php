<?php
if (!defined('ABSPATH')) exit;
$total = $order->get_total();
$currency = $order->get_currency();
$order_key = $order->get_order_key();
$invoice_param = isset($_GET['invoice']) ? sanitize_text_field(wp_unslash($_GET['invoice'])) : '';
$is_submitted = isset($_GET['submitted']);
$error_message = isset($_GET['sf_crypto_error']) ? sanitize_text_field(rawurldecode(wp_unslash($_GET['sf_crypto_error']))) : '';
$reject_reason = $order ? $order->get_meta('_sf_crypto_reject_reason') : '';
$reject_code = $order ? $order->get_meta('_sf_crypto_reject_code') : '';
$last_rejected_tx_hash = $order ? $order->get_meta('_sf_crypto_last_rejected_tx_hash') : '';
$sandbox_enabled = function_exists('sf_crypto_pay_is_sandbox_mode_enabled') && sf_crypto_pay_is_sandbox_mode_enabled();
$can_run_sandbox = $sandbox_enabled && is_user_logged_in() && current_user_can('manage_woocommerce');
$gateway_settings = get_option('woocommerce_spatial_flow_crypto_settings', array());
$tron_mode = function_exists('sf_crypto_pay_get_tron_network_mode') ? sf_crypto_pay_get_tron_network_mode($gateway_settings) : 'mainnet';
$network_label = function_exists('sf_crypto_pay_get_tron_network_label') ? sf_crypto_pay_get_tron_network_label($tron_mode) : 'TRON / TRC20';
$is_testnet_mode = in_array($tron_mode, array('nile', 'shasta'), true);
$token_label = $is_testnet_mode ? 'Test USDT' : 'USDT';
?>
<div class="sf-crypto-wrap">
  <div class="sf-crypto-card">
    <div class="sf-crypto-header">
      <div>
        <div class="sf-crypto-eyebrow">Spatial Flow Crypto Pay</div>
        <h1>Pay with Crypto</h1>
      </div>
      <div class="sf-crypto-order">Order #<?php echo esc_html($order->get_order_number()); ?></div>
    </div>

    <?php if ($error_message): ?>
      <div class="sf-crypto-alert sf-crypto-alert-error"><?php echo esc_html($error_message); ?></div>
    <?php endif; ?>

    <?php if (!$receiver): ?>
      <div class="sf-crypto-alert sf-crypto-alert-error">TRON receiver address is not configured. Please contact store support.</div>
    <?php elseif (!$invoice || (!$invoice_param && $invoice->status === 'expired')): ?>
      <div class="sf-crypto-warning">Please use a normal wallet or exchange withdrawal address for direct transfer. Smart contract deposits are not supported in this trial version.</div>

      <section class="sf-crypto-section">
        <h2>Select Network</h2>
        <div class="sf-crypto-grid sf-crypto-networks">
          <button type="button" class="sf-crypto-pill active"><?php echo esc_html($is_testnet_mode ? ('TRON ' . ucfirst($tron_mode) . ' Testnet') : 'TRON'); ?></button>
          <button type="button" class="sf-crypto-pill disabled">BNB Chain <span>Coming Soon</span></button>
          <button type="button" class="sf-crypto-pill disabled">Ethereum <span>Coming Soon</span></button>
          <button type="button" class="sf-crypto-pill disabled">Base <span>Coming Soon</span></button>
          <button type="button" class="sf-crypto-pill disabled">Arbitrum <span>Coming Soon</span></button>
        </div>
      </section>

      <section class="sf-crypto-section">
        <h2>Select Token</h2>
        <div class="sf-crypto-grid">
          <button type="button" class="sf-crypto-pill active"><?php echo esc_html($token_label); ?></button>
        </div>
      </section>

      <section class="sf-crypto-summary">
        <div>
          <span>Order Total</span>
          <strong><?php echo esc_html($currency . ' ' . wc_format_decimal($total, 2)); ?></strong>
        </div>
        <div>
          <span>You will pay</span>
          <strong><?php echo esc_html(wc_format_decimal($total, 2)); ?> <?php echo esc_html($token_label); ?></strong>
        </div>
      </section>

      <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
        <?php wp_nonce_field('sf_crypto_generate_invoice'); ?>
        <input type="hidden" name="action" value="sf_crypto_generate_invoice">
        <input type="hidden" name="order_id" value="<?php echo esc_attr($order_id); ?>">
        <input type="hidden" name="order_key" value="<?php echo esc_attr($order_key); ?>">
        <button class="sf-crypto-primary" type="submit">Generate Payment Invoice</button>
      </form>

    <?php else: ?>
      <?php if ($is_submitted): ?>
        <div class="sf-crypto-alert">Transaction hash submitted. Your order is waiting for manual review.</div>
      <?php endif; ?>

      <div class="sf-crypto-warning"><?php echo esc_html($is_testnet_mode ? ('Only send test USDT on ' . $network_label . '. Do not send real USDT or mainnet funds to this test invoice.') : 'Only send USDT on TRON / TRC20. Do not send USDT on Ethereum, BNB Chain, Polygon, Arbitrum, or other networks.'); ?></div>

      <section class="sf-crypto-paybox">
        <div class="sf-crypto-payrow">
          <span>Status</span>
          <strong class="sf-status sf-status-<?php echo esc_attr($invoice->status); ?>"><?php echo esc_html(str_replace('_', ' ', $invoice->status)); ?></strong>
        </div>
        <div class="sf-crypto-payrow">
          <span>Send exactly</span>
          <strong><?php echo esc_html(wc_format_decimal($invoice->expected_amount_decimal, 2)); ?> <?php echo esc_html($token_label); ?></strong>
        </div>
        <div class="sf-crypto-payrow">
          <span>Network</span>
          <strong><?php echo esc_html($network_label); ?></strong>
        </div>
        <div class="sf-crypto-address">
          <span>Receiver Address</span>
          <code id="sfCryptoAddress"><?php echo esc_html($invoice->receiver_address); ?></code>
          <button type="button" class="sf-copy-btn" data-copy-target="sfCryptoAddress">Copy Address</button>
        </div>
        <div class="sf-crypto-payrow">
          <span>Invoice ID</span>
          <strong><?php echo esc_html($invoice->invoice_id); ?></strong>
        </div>
      </section>

      <?php if ($can_run_sandbox && $invoice->status !== 'paid_confirmed'): ?>
        <section class="sf-crypto-sandbox-box">
          <div>
            <strong>Sandbox Test Mode</strong>
            <p>This admin-only button simulates a successful crypto payment so you can test WooCommerce order status, Thank You page, stock handling, and emails without paying on-chain gas. It does not create a real blockchain transaction.</p>
          </div>
          <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <?php wp_nonce_field('sf_crypto_sandbox_success'); ?>
            <input type="hidden" name="action" value="sf_crypto_sandbox_success">
            <input type="hidden" name="order_id" value="<?php echo esc_attr($order_id); ?>">
            <input type="hidden" name="order_key" value="<?php echo esc_attr($order_key); ?>">
            <input type="hidden" name="invoice_id" value="<?php echo esc_attr($invoice->invoice_id); ?>">
            <button class="sf-crypto-sandbox-btn" type="submit">Simulate Successful Payment</button>
          </form>
        </section>
      <?php endif; ?>

      <?php if ($invoice->tx_hash): ?>
        <section class="sf-crypto-submitted">
          <span>Submitted Transaction Hash</span>
          <code><?php echo esc_html($invoice->tx_hash); ?></code>
          <?php if ($invoice->status === 'manual_review' && $reject_reason): ?>
            <div class="sf-crypto-reject-reason"><strong>Verification result:</strong> <?php echo esc_html($reject_reason); ?></div>
          <?php endif; ?>
        </section>
      <?php else: ?>
        <?php if ($reject_reason && $last_rejected_tx_hash): ?>
          <section class="sf-crypto-submitted sf-crypto-rejected-latest">
            <span>Latest rejected transaction hash</span>
            <code><?php echo esc_html($last_rejected_tx_hash); ?></code>
            <div class="sf-crypto-reject-reason"><strong>Verification result<?php echo $reject_code ? ' [' . esc_html(strtoupper($reject_code)) . ']' : ''; ?>:</strong> <?php echo esc_html($reject_reason); ?></div>
          </section>
        <?php endif; ?>

        <form class="sf-crypto-tx-form" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
          <?php wp_nonce_field('sf_crypto_submit_tx'); ?>
          <input type="hidden" name="action" value="sf_crypto_submit_tx">
          <input type="hidden" name="order_id" value="<?php echo esc_attr($order_id); ?>">
          <input type="hidden" name="order_key" value="<?php echo esc_attr($order_key); ?>">
          <label for="sf_tx_hash">After payment, submit your transaction hash</label>
          <input id="sf_tx_hash" name="tx_hash" type="text" placeholder="Paste TRON transaction hash<?php echo esc_attr($is_testnet_mode ? ' from testnet' : ''); ?>" required>
          <button class="sf-crypto-primary" type="submit">Submit Payment Proof</button>
        </form>
      <?php endif; ?>
    <?php endif; ?>
  </div>
</div>
