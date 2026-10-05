<?php
/**
 * Project 2 Crypto order-pay Workspace.
 *
 * Customer-facing Step 03 presentation for the accepted V0.2.9 backend.
 * WooCommerce and the Crypto plugin remain the authority for the order,
 * invoice, payment status and settlement result.
 */

if (!defined('ABSPATH')) {
    exit;
}

$sf_crypto_workspace_state = class_exists('SF_Crypto_Pay_Workspace')
    ? SF_Crypto_Pay_Workspace::get_template_state()
    : null;

$sf_crypto_workspace_ready = is_array($sf_crypto_workspace_state)
    && !empty($sf_crypto_workspace_state['ready']);
$sf_crypto_workspace_message = is_array($sf_crypto_workspace_state)
    && !empty($sf_crypto_workspace_state['message'])
        ? (string) $sf_crypto_workspace_state['message']
        : 'Payment workspace authorization is temporarily unavailable. Please refresh the page.';
$sf_crypto_workspace_bootstrap = is_array($sf_crypto_workspace_state)
    && isset($sf_crypto_workspace_state['bootstrap'])
    && is_array($sf_crypto_workspace_state['bootstrap'])
        ? $sf_crypto_workspace_state['bootstrap']
        : array();

$sf_crypto_order = isset($order) && class_exists('WC_Order') && $order instanceof WC_Order
    ? $order
    : null;

if (!$sf_crypto_order && !empty($sf_crypto_workspace_state['order_id']) && function_exists('wc_get_order')) {
    $sf_crypto_order = wc_get_order((int) $sf_crypto_workspace_state['order_id']);
}

$sf_crypto_order_number = $sf_crypto_order ? (string) $sf_crypto_order->get_order_number() : '';
$sf_crypto_order_status = $sf_crypto_order ? (string) $sf_crypto_order->get_status() : '';
$sf_crypto_currency = $sf_crypto_order ? (string) $sf_crypto_order->get_currency() : '';
$sf_crypto_total_html = $sf_crypto_order && function_exists('wc_price')
    ? wc_price($sf_crypto_order->get_total(), array('currency' => $sf_crypto_currency))
    : '';
$sf_crypto_subtotal_html = $sf_crypto_order && function_exists('wc_price')
    ? wc_price($sf_crypto_order->get_subtotal(), array('currency' => $sf_crypto_currency))
    : '';
$sf_crypto_shipping_html = $sf_crypto_order && function_exists('wc_price')
    ? wc_price($sf_crypto_order->get_shipping_total(), array('currency' => $sf_crypto_currency))
    : '';
$sf_crypto_tax_html = $sf_crypto_order && function_exists('wc_price')
    ? wc_price($sf_crypto_order->get_total_tax(), array('currency' => $sf_crypto_currency))
    : '';
$sf_crypto_items = $sf_crypto_order ? $sf_crypto_order->get_items() : array();
$sf_crypto_order_received = $sf_crypto_order && $sf_crypto_order->is_paid();
?>

<div class="sf-p2-crypto-workspace" data-sf-p2-crypto-workspace data-workspace-ready="<?php echo $sf_crypto_workspace_ready ? '1' : '0'; ?>">
    <nav class="sf-p2-crypto-breadcrumb" aria-label="Breadcrumb">
        <a href="<?php echo esc_url(home_url('/')); ?>">Home</a>
        <span aria-hidden="true">/</span>
        <a href="<?php echo esc_url(function_exists('wc_get_cart_url') ? wc_get_cart_url() : home_url('/')); ?>">Your Bag</a>
        <span aria-hidden="true">/</span>
        <span>Checkout · Payment</span>
        <span aria-hidden="true">/</span>
        <strong>Crypto payment</strong>
    </nav>

    <section class="sf-p2-crypto-intro">
        <div>
            <span class="sf-p2-crypto-kicker">Secure checkout · Step 03 of 04</span>
            <h1>Complete the <em>transfer</em>.</h1>
        </div>
        <div>
            <p class="sf-p2-crypto-lede">Send the exact USDT amount through TRON / TRC20, then submit the transaction hash so the server can verify your payment.</p>
            <div class="sf-p2-crypto-steps" aria-label="Checkout progress">
                <span class="is-complete" data-step="01">Address</span>
                <span class="is-complete" data-step="02">Shipping</span>
                <span class="is-active" data-step="03">Payment</span>
                <span data-step="04">Confirmed</span>
            </div>
        </div>
    </section>

    <div class="sf-p2-crypto-shell">
        <main class="sf-p2-crypto-main" aria-live="polite">
            <section class="sf-p2-crypto-bootstrap" data-sf-p2-preparing>
                <div class="sf-p2-crypto-bootstrap__inner">
                    <span class="sf-p2-crypto-spinner" aria-hidden="true"></span>
                    <span class="sf-p2-crypto-eyebrow">Secure payment workspace</span>
                    <h2>Preparing your <em>Crypto payment</em>.</h2>
                    <p data-sf-p2-preparing-message>Creating or restoring your secure invoice. The exact amount and receiver address will appear only after the server returns the invoice.</p>
                </div>
            </section>

            <section class="sf-p2-crypto-state" data-sf-p2-state hidden>
                <span class="sf-p2-crypto-state__mark" data-sf-p2-state-mark>!</span>
                <div>
                    <span class="sf-p2-crypto-eyebrow" data-sf-p2-state-eyebrow>Payment status</span>
                    <h3 data-sf-p2-state-title>Payment status</h3>
                    <p data-sf-p2-state-message></p>
                    <div class="sf-p2-crypto-state__actions" data-sf-p2-state-actions></div>
                </div>
            </section>

            <div class="sf-p2-crypto-ready" data-sf-p2-ready hidden>
                <section class="sf-p2-crypto-status" data-sf-p2-status-card data-payment-state="waiting_payment">
                    <span class="sf-p2-crypto-status__signal" aria-hidden="true"><i></i></span>
                    <div>
                        <span class="sf-p2-crypto-eyebrow">Payment status</span>
                        <h2 data-sf-p2-status-title>Waiting for payment</h2>
                        <p data-sf-p2-status-message>Your order is reserved but not paid. Complete the transfer and submit the transaction hash below.</p>
                    </div>
                    <span class="sf-p2-crypto-status__badge" data-sf-p2-status-badge>Order on hold</span>
                </section>

                <section class="sf-p2-crypto-panel">
                    <header class="sf-p2-crypto-panel__head">
                        <span>Payment invoice · 03</span>
                        <h2>Your secure <em>invoice</em>.</h2>
                    </header>
                    <p class="sf-p2-crypto-panel__note">These values come from WooCommerce and the Crypto payment service. Use only the amount and receiver address shown by this live invoice.</p>
                    <dl class="sf-p2-crypto-meta">
                        <div><dt>Order</dt><dd data-sf-p2-order-number>#<?php echo esc_html($sf_crypto_order_number); ?></dd></div>
                        <div><dt>Invoice ID</dt><dd data-sf-p2-invoice-id>—</dd></div>
                        <div><dt>Asset</dt><dd data-sf-p2-asset>USDT</dd></div>
                        <div><dt>Network</dt><dd data-sf-p2-network>TRON / TRC20</dd></div>
                        <div><dt>Environment</dt><dd data-sf-p2-environment>—</dd></div>
                        <div><dt>Verification</dt><dd>Transaction hash required</dd></div>
                    </dl>
                </section>

                <section class="sf-p2-crypto-panel">
                    <header class="sf-p2-crypto-panel__head">
                        <span>Transfer · 03</span>
                        <h2>Send the exact <em>amount</em>.</h2>
                    </header>
                    <p class="sf-p2-crypto-panel__note">Open your wallet or exchange account and create a USDT transfer using the TRON / TRC20 network only.</p>

                    <div class="sf-p2-crypto-value">
                        <div>
                            <span>Amount to send</span>
                            <strong data-sf-p2-amount>—</strong>
                            <small>The server is authoritative for this invoice amount.</small>
                        </div>
                        <button type="button" data-sf-p2-copy="amount">Copy amount</button>
                    </div>

                    <div class="sf-p2-crypto-value sf-p2-crypto-value--address">
                        <div>
                            <span>Receiving address</span>
                            <strong data-sf-p2-address>—</strong>
                            <small>Use this address only with the network shown above.</small>
                        </div>
                        <button type="button" data-sf-p2-copy="address">Copy address</button>
                    </div>

                    <div class="sf-p2-crypto-warning" role="note">
                        <strong>TRON / TRC20 only</strong>
                        <p>Do not use Ethereum, Solana, BNB Chain, Bitcoin or another network. Sending through the wrong network may be irreversible.</p>
                    </div>

                    <ol class="sf-p2-crypto-transfer-steps">
                        <li><span>01</span><div><strong>Open your wallet</strong><p>Use a wallet or exchange account that supports USDT withdrawals through TRON / TRC20.</p></div></li>
                        <li><span>02</span><div><strong>Send the exact amount</strong><p>Copy the amount and receiver address exactly as supplied by this invoice.</p></div></li>
                        <li><span>03</span><div><strong>Return with the transaction hash</strong><p>After the transfer is broadcast, copy the TRON transaction hash from your wallet history.</p></div></li>
                    </ol>
                </section>

                <section class="sf-p2-crypto-panel">
                    <header class="sf-p2-crypto-panel__head">
                        <span>Verification · 03</span>
                        <h2>Confirm the <em>transaction</em>.</h2>
                    </header>
                    <p class="sf-p2-crypto-panel__note">This gateway does not automatically monitor the chain. Submitting the TRON transaction hash is required before payment can be confirmed.</p>

                    <button class="sf-p2-crypto-transfer-complete" type="button" aria-expanded="false" data-sf-p2-transfer-complete>
                        <span>I have completed the transfer</span><span aria-hidden="true">＋</span>
                    </button>

                    <form class="sf-p2-crypto-hash-form" data-sf-p2-hash-form hidden novalidate>
                        <label for="sf-p2-crypto-transaction-hash">TRON transaction hash</label>
                        <div class="sf-p2-crypto-hash-control">
                            <input id="sf-p2-crypto-transaction-hash" type="text" inputmode="text" autocomplete="off" spellcheck="false" maxlength="64" placeholder="Enter the 64-character transaction hash" data-sf-p2-hash-input />
                            <button type="submit" data-sf-p2-verify>Verify payment →</button>
                        </div>
                        <p class="sf-p2-crypto-hash-help">Find this value in your wallet or exchange withdrawal history after the transfer has been submitted.</p>
                        <p class="sf-p2-crypto-hash-error" role="alert" data-sf-p2-hash-error hidden></p>
                    </form>
                </section>

                <div class="sf-p2-crypto-tools" aria-label="Payment workspace tools">
                    <button type="button" data-sf-p2-refresh>Refresh status</button>
                    <button type="button" data-sf-p2-copy-recovery>Copy payment recovery link</button>
                    <button type="button" data-sf-p2-sandbox hidden>Simulate successful payment</button>
                </div>
            </div>

            <?php if (!$sf_crypto_workspace_ready) : ?>
                <noscript><p><?php echo esc_html($sf_crypto_workspace_message); ?></p></noscript>
            <?php endif; ?>
        </main>

        <aside class="sf-p2-crypto-side" aria-label="Order and payment summary">
            <section class="sf-p2-crypto-summary">
                <div class="sf-p2-crypto-summary__status">
                    <span>Order #<?php echo esc_html($sf_crypto_order_number); ?></span>
                    <strong data-sf-p2-summary-state><?php echo $sf_crypto_order_received ? 'Payment confirmed' : 'Preparing payment'; ?></strong>
                    <small data-sf-p2-summary-message><?php echo esc_html($sf_crypto_workspace_message); ?></small>
                </div>

                <div class="sf-p2-crypto-summary__head">
                    <h3>Order summary</h3>
                    <span><?php echo esc_html(count($sf_crypto_items)); ?> item<?php echo 1 === count($sf_crypto_items) ? '' : 's'; ?></span>
                </div>

                <?php if ($sf_crypto_items) : ?>
                    <div class="sf-p2-crypto-items">
                        <?php foreach ($sf_crypto_items as $sf_crypto_item) :
                            $sf_crypto_product = is_object($sf_crypto_item) && method_exists($sf_crypto_item, 'get_product') ? $sf_crypto_item->get_product() : null;
                            $sf_crypto_item_name = is_object($sf_crypto_item) && method_exists($sf_crypto_item, 'get_name') ? $sf_crypto_item->get_name() : '';
                            $sf_crypto_item_qty = is_object($sf_crypto_item) && method_exists($sf_crypto_item, 'get_quantity') ? (int) $sf_crypto_item->get_quantity() : 1;
                            $sf_crypto_item_image = $sf_crypto_product && method_exists($sf_crypto_product, 'get_image_id') && $sf_crypto_product->get_image_id()
                                ? wp_get_attachment_image_url($sf_crypto_product->get_image_id(), 'thumbnail')
                                : '';
                            $sf_crypto_line_total = is_object($sf_crypto_item) && method_exists($sf_crypto_item, 'get_total') && function_exists('wc_price')
                                ? wc_price($sf_crypto_item->get_total(), array('currency' => $sf_crypto_currency))
                                : '';
                            ?>
                            <article class="sf-p2-crypto-item">
                                <div class="sf-p2-crypto-item__thumb">
                                    <?php if ($sf_crypto_item_image) : ?><img src="<?php echo esc_url($sf_crypto_item_image); ?>" alt="" loading="lazy" /><?php endif; ?>
                                </div>
                                <div><h4><?php echo esc_html($sf_crypto_item_name); ?></h4><p>Qty <?php echo esc_html((string) $sf_crypto_item_qty); ?></p></div>
                                <div class="sf-p2-crypto-item__price"><?php echo wp_kses_post($sf_crypto_line_total); ?></div>
                            </article>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>

                <div class="sf-p2-crypto-totals">
                    <div><span>Subtotal</span><strong><?php echo wp_kses_post($sf_crypto_subtotal_html); ?></strong></div>
                    <div><span>Shipping</span><strong><?php echo wp_kses_post($sf_crypto_shipping_html); ?></strong></div>
                    <?php if ($sf_crypto_order && (float) $sf_crypto_order->get_total_tax() > 0) : ?><div><span>Tax</span><strong><?php echo wp_kses_post($sf_crypto_tax_html); ?></strong></div><?php endif; ?>
                    <?php if ($sf_crypto_order) : foreach ($sf_crypto_order->get_fees() as $sf_crypto_fee) : ?>
                        <div><span><?php echo esc_html($sf_crypto_fee->get_name()); ?></span><strong><?php echo wp_kses_post(wc_price($sf_crypto_fee->get_total(), array('currency' => $sf_crypto_currency))); ?></strong></div>
                    <?php endforeach; endif; ?>
                    <div class="is-total"><span>Order total</span><strong><?php echo wp_kses_post($sf_crypto_total_html); ?></strong></div>
                </div>

                <dl class="sf-p2-crypto-facts">
                    <div><dt>Payment</dt><dd>USDT</dd></div>
                    <div><dt>Network</dt><dd>TRON / TRC20</dd></div>
                    <div><dt>Status</dt><dd data-sf-p2-summary-fact><?php echo esc_html($sf_crypto_order_status ?: 'on-hold'); ?></dd></div>
                </dl>

                <div class="sf-p2-crypto-trust">
                    <div>The browser cannot mark this order paid</div>
                    <div>Transaction verification is server controlled</div>
                    <div>Step 04 opens only after confirmed payment</div>
                </div>
            </section>
        </aside>
    </div>
</div>

<?php if (!empty($sf_crypto_workspace_bootstrap)) : ?>
<script type="application/json" id="sf-crypto-workspace-bootstrap"><?php
    echo wp_json_encode(
        $sf_crypto_workspace_bootstrap,
        JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
    );
?></script>
<?php endif; ?>
