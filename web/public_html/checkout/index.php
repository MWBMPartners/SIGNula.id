<?php
/**
 * ============================================================================
 * 🛒 SIGNula - Checkout Page
 * ============================================================================
 *
 * Purpose: Subscription checkout with payment method selection
 * PHP Version: 8.3+
 *
 * Features:
 * - Tier selection and pricing summary
 * - Multiple payment provider tabs (Stripe/Link, PayPal, Crypto)
 * - Stripe Payment Element for card/Link/Apple Pay/Google Pay
 * - PayPal JS SDK buttons
 * - Coinbase Commerce redirect for crypto
 * - Discount code application (AJAX)
 * - Order summary with real-time total updates
 * - CSRF protection on all forms
 *
 * URL: /checkout?tier=basic&cycle=monthly&discount=CODE
 *
 * @see https://docs.stripe.com/payments/payment-element (Stripe Payment Element)
 * @see https://developer.paypal.com/sdk/js/ (PayPal JS SDK)
 * @see https://docs.cdp.coinbase.com/commerce-onchain/docs/welcome (Coinbase Commerce)
 *
 * @package    SIGNula
 * @subpackage Public
 * @version    1.0.0
 * @since      2.3.0-beta
 *
 * Copyright (c) 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
 * ============================================================================
 */

// 🚀 Bootstrap the application
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '_config' . DIRECTORY_SEPARATOR . 'config.php';

// 📚 Load required classes
require_once SIGNULA_ROOT . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'payments' . DIRECTORY_SEPARATOR . 'PaymentManager.php';
require_once SIGNULA_ROOT . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'payments' . DIRECTORY_SEPARATOR . 'CheckoutTerms.php';

// 🔒 Authentication required for checkout
if (!Auth::isAuthenticated()) {
    // 🔗 Redirect to login with return URL
    $returnURL = '/checkout?' . http_build_query($_GET);
    header('Location: /login?redirect=' . urlencode($returnURL));
    exit;
}
Auth::stopIfSignInHeld(); // 🎂 nothing is sold before the age check (#170)

// 👤 Get current user
$currentUser = Auth::getCurrentUser();

// ========================================================================
// 📋 VALIDATE REQUEST PARAMETERS
// ========================================================================

$tierSlug = trim($_GET['tier'] ?? '');
$billingCycle = trim($_GET['cycle'] ?? 'monthly');
$discountCode = trim($_GET['discount'] ?? '');

// 🔍 Validate billing cycle
$validCycles = ['monthly', 'yearly'];
if (!in_array($billingCycle, $validCycles, true)) {
    $billingCycle = 'monthly';
}

// 🔍 Validate and fetch tier
if (empty($tierSlug)) {
    header('Location: /pricing');
    exit;
}

$tier = PaymentManager::getTier($tierSlug);

if ($tier === null || (int) $tier['isActive'] !== 1) { // not on sale
    header('Location: /pricing');
    exit;
}

// 🆓 Free tier doesn't need checkout
if (floatval($tier['monthlyPrice']) <= 0 && floatval($tier['yearlyPrice']) <= 0) {
    header('Location: /pricing');
    exit;
}

// ========================================================================
// 💰 CALCULATE PRICING
// ========================================================================

$currency = $tier['currency'] ?? 'GBP';
$currencySymbols = ['GBP' => '£', 'USD' => '$', 'EUR' => '€'];
$currencySymbol = $currencySymbols[$currency] ?? $currency . ' ';

// Earlier PayPal orders are settled before the price is worked out: one given up
// gives its discount code back
$taken = null; // set when one of them turns out to have been paid
$userID = (int) $currentUser['userID'];
if (PaymentManager::unsettledPayPal($userID) !== null) {
    try {
        require_once SIGNULA_ROOT . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'payments' . DIRECTORY_SEPARATOR . 'PayPalProvider.php';
        $taken = PayPalProvider::settleEarlierOrders($userID);
    } catch (\Throwable $e) {
        app_log('[checkout] earlier PayPal orders: ' . $e->getMessage());
    }
}

// A code held by a card checkout left open is freed before prices are shown
if ($discountCode !== '') {
    try {
        require_once SIGNULA_ROOT . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'payments' . DIRECTORY_SEPARATOR . 'StripeProvider.php';
        $taken ??= StripeProvider::closeOpenCheckouts($userID);
    } catch (\Throwable $e) {
        app_log('[checkout] earlier card checkouts: ' . $e->getMessage());
    }
}

// 🔧 Payment provider availability
$stripeEnabled = getSetting('payment.stripe.enabled', '0') === '1';
$paypalEnabled = getSetting('payment.paypal.enabled', '0') === '1';
$cryptoEnabled = getSetting('payment.crypto.enabled', '0') === '1';
$cryptoDiscount = floatval(getSetting('payment.crypto.discount_percent', '0'));
$stripePublishableKey = getSetting('payment.stripe.publishable_key', '');

// 🔐 CSRF token for forms
$csrfToken = SecurityUtils::generateCSRFToken();

// Why the last try went nowhere: shown once
$checkoutError = (string) ($_SESSION['checkout_error'] ?? '');
unset($_SESSION['checkout_error']);
if ($taken !== null) {
    $checkoutError = $taken;
}

// Nothing is offered to somebody who already has a paid plan running
$planRunning = PaymentManager::deletionBlocker($userID)
    ?? PaymentManager::runningPlanBlocker($userID, 'this checkout');
if ($checkoutError === '') {
    $checkoutError = (string) $planRunning;
}

// 🔁 The "Renew automatically" box: as the buyer left it, else the setting
$renewTicked = isset($_GET['renew']) ? $_GET['renew'] === '1' : CheckoutTerms::renewsByDefault();
$codeGiven = $discountCode !== '';

// One pay button with the words beside it, for one way of paying
$payBlock = static function (string $provider, bool $renews, string $class, string $icon) use ($tier, $billingCycle, $discountCode): void {
    $terms = CheckoutTerms::build($tier, $billingCycle, $renews, $provider, $discountCode);
    // The key facts, in one block directly above the button
    echo '<ul class="small border rounded py-2 pe-2 ps-4 mb-2">';
    foreach ($terms['lines'] as $line) {
        echo '<li class="mb-1">' . htmlspecialchars($line) . '</li>';
    }
    echo '</ul><button type="submit" class="btn ' . $class . ' btn-lg w-100 rounded-pill" name="pay" value="'
        . htmlspecialchars($provider . ':' . $terms['token']) . '"><i class="' . $icon . ' me-2"></i>'
        . htmlspecialchars($terms['button']) . '</button>';
};
$withoutCode = static fn (bool $renews): string => '/checkout?' . http_build_query(
    ['tier' => $tierSlug, 'cycle' => $billingCycle, 'renew' => $renews ? '1' : '0']);

// 📋 Order Summary: what each way of paying offered here would charge, and no
// other figure. There is no single total: a code or a discount can make them differ
$rows = [];
$vatNote = static function (string $charged) use ($currency): string {
    $vat = Vat::split((float) $charged);
    return (float) $vat['taxAmount'] > 0
        ? 'includes ' . CheckoutTerms::money($vat['taxAmount'], $currency) . ' VAT (' . rtrim(rtrim($vat['taxRate'], '0'), '.') . '%)'
        : 'no VAT added';
};
$offNote = static fn (float $off): string => $off > 0
    ? ', after ' . CheckoutTerms::money($off, $currency) . ' off with ' . $discountCode : '';
$trialDays = max(0, (int) ($tier['trialDays'] ?? 0));
$cardCodeNotTaken = false;
if ($stripeEnabled) {
    $card = CheckoutTerms::build($tier, $billingCycle, true, 'stripe', $discountCode);
    $cardOnce = CheckoutTerms::build($tier, $billingCycle, false, 'stripe', $discountCode);
    $cardCodeNotTaken = $codeGiven && $cardOnce['discountAmount'] <= 0;
    if ($card['firstPrice'] === $cardOnce['price']) {
        $rows[] = ['By card', $cardOnce['price'], $vatNote($cardOnce['price']) . $offNote($cardOnce['discountAmount'])];
    } else {
        $rows[] = ['By card, renewing', $card['firstPrice'], $vatNote($card['firstPrice']) . $offNote($card['discountAmount'])
            . ($card['firstPrice'] !== $card['price'] ? ', then ' . CheckoutTerms::money($card['price'], $currency) : '')];
        $rows[] = ['By card, once', $cardOnce['price'], $vatNote($cardOnce['price']) . $offNote($cardOnce['discountAmount'])];
    }
}
$codeNotTaken = false;
if ($paypalEnabled) {
    $renewing = CheckoutTerms::build($tier, $billingCycle, true, 'paypal', $discountCode);
    $once = CheckoutTerms::build($tier, $billingCycle, false, 'paypal', $discountCode);
    $codeNotTaken = $codeGiven && $once['discountAmount'] <= 0;
    if ($once['price'] === $renewing['price']) {
        $rows[] = ['With PayPal', $once['price'], $vatNote($once['price'])];
    } else {
        $rows[] = ['With PayPal, renewing', $renewing['price'], $vatNote($renewing['price'])];
        $rows[] = ['With PayPal, once', $once['price'], $vatNote($once['price']) . $offNote($once['discountAmount'])];
    }
}
if ($cryptoEnabled) {
    $crypto = CheckoutTerms::build($tier, $billingCycle, false, 'coinbase', $discountCode);
    $cryptoTotal = (float) $crypto['price'];
    $rows[] = ['With cryptocurrency, once', $crypto['price'],
        $vatNote($crypto['price']) . $offNote($crypto['discountAmount'])
        . ($cryptoDiscount > 0 ? ', less the cryptocurrency discount' : '')];
}

// 🎨 Page metadata
$pageTitle = 'Checkout - ' . htmlspecialchars($tier['tierName']) . ' Plan - SIGNula';
$metaDescription = 'Complete your subscription to SIGNula ' . htmlspecialchars($tier['tierName']) . ' plan.';
$currentPage = 'pricing';

// 📄 Include header
require_once SIGNULA_ROOT . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'layout' . DIRECTORY_SEPARATOR . 'public-header.php';
?>

<!-- 🛒 Checkout Header -->
<section class="checkout-header py-4" style="background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);">
    <div class="container text-white">
        <h1 class="h3 fw-bold mb-1">
            <i class="fas fa-shopping-cart me-2"></i>Checkout
        </h1>
        <p class="mb-0 opacity-75">
            <a href="/pricing" class="text-white text-decoration-none">
                <i class="fas fa-arrow-left me-1"></i>Back to pricing
            </a>
        </p>
    </div>
</section>

<!-- 🛒 Checkout Content -->
<section class="checkout-content py-5">
    <div class="container">
        <?php if ($checkoutError !== ''): ?>
            <div class="alert alert-danger" role="alert">
                <i class="fas fa-exclamation-circle me-2"></i><?php echo htmlspecialchars($checkoutError); ?>
            </div>
        <?php endif; ?>

        <div class="row g-4">

            <!-- ========================================================== -->
            <!-- 💳 Payment Methods (Left Column) -->
            <!-- ========================================================== -->
            <div class="col-lg-8">
                <div class="card border-0 shadow-sm">
                    <div class="card-header bg-white border-bottom">
                        <h5 class="fw-bold mb-0">
                            <i class="fas fa-credit-card me-2 text-primary"></i>Payment Method
                        </h5>
                    </div>
                    <div class="card-body p-4">

                        <?php if ($taken !== null || $planRunning !== null): ?>
                            <!-- A payment just found, or a plan already running -->
                            <a href="/dashboard" class="btn btn-primary rounded-pill">Go to Dashboard</a>
                        <?php elseif (!$stripeEnabled && !$paypalEnabled && !$cryptoEnabled): ?>
                            <!-- 🚫 No payment methods available -->
                            <div class="alert alert-warning" role="alert">
                                <i class="fas fa-exclamation-triangle me-2"></i>
                                Payment processing is currently unavailable. Please try again later or contact support.
                            </div>
                        <?php else: ?>

                            <!-- One form, so one box covers every way of paying. Each
                                 button names the way of paying and the words beside it.
                                 The box changes what is shown with CSS alone -->
                            <form id="checkoutForm" method="POST" action="/checkout/process">
                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken); ?>">
                                <input type="hidden" name="tier" value="<?php echo htmlspecialchars($tierSlug); ?>">
                                <input type="hidden" name="cycle" value="<?php echo htmlspecialchars($billingCycle); ?>">
                                <input type="hidden" name="discount_code" value="<?php echo htmlspecialchars($discountCode); ?>">
                                <!-- Enter presses the first button of a form. This one chooses
                                     no way of paying, so Enter buys nothing -->
                                <button type="submit" name="pay" value="" hidden aria-hidden="true" tabindex="-1"></button>

                                <input type="checkbox" class="form-check-input renew-box me-2" id="autoRenew" name="auto_renew"
                                       value="1" autocomplete="off"<?php echo $renewTicked ? ' checked' : ''; ?>>
                                <label class="form-check-label fw-bold mb-3" for="autoRenew">Renew automatically</label>

                            <!-- 📑 Payment Method Tabs -->
                            <ul class="nav nav-pills nav-fill mb-4" id="paymentTabs" role="tablist">
                                <?php if ($stripeEnabled): ?>
                                    <li class="nav-item" role="presentation">
                                        <button class="nav-link active" id="stripe-tab" data-bs-toggle="pill"
                                                data-bs-target="#stripe-pane" type="button" role="tab"
                                                aria-controls="stripe-pane" aria-selected="true">
                                            <i class="fab fa-cc-stripe me-1"></i>Card / Link
                                        </button>
                                    </li>
                                <?php endif; ?>
                                <?php if ($paypalEnabled): ?>
                                    <li class="nav-item" role="presentation">
                                        <button class="nav-link <?php echo !$stripeEnabled ? 'active' : ''; ?>"
                                                id="paypal-tab" data-bs-toggle="pill"
                                                data-bs-target="#paypal-pane" type="button" role="tab"
                                                aria-controls="paypal-pane"
                                                aria-selected="<?php echo !$stripeEnabled ? 'true' : 'false'; ?>">
                                            <i class="fab fa-paypal me-1"></i>PayPal
                                        </button>
                                    </li>
                                <?php endif; ?>
                                <?php if ($cryptoEnabled): ?>
                                    <li class="nav-item" role="presentation">
                                        <button class="nav-link <?php echo (!$stripeEnabled && !$paypalEnabled) ? 'active' : ''; ?>"
                                                id="crypto-tab" data-bs-toggle="pill"
                                                data-bs-target="#crypto-pane" type="button" role="tab"
                                                aria-controls="crypto-pane"
                                                aria-selected="<?php echo (!$stripeEnabled && !$paypalEnabled) ? 'true' : 'false'; ?>">
                                            <i class="fab fa-bitcoin me-1"></i>Crypto
                                            <?php if ($cryptoDiscount > 0): ?>
                                                <span class="badge bg-success ms-1">-<?php echo number_format($cryptoDiscount, 0); ?>%</span>
                                            <?php endif; ?>
                                        </button>
                                    </li>
                                <?php endif; ?>
                            </ul>

                            <!-- 📑 Payment Method Tab Content -->
                            <div class="tab-content" id="paymentTabContent">

                                <?php if ($stripeEnabled): ?>
                                    <!-- 🔵 Stripe / Card / Link -->
                                    <div class="tab-pane fade show active" id="stripe-pane" role="tabpanel"
                                         aria-labelledby="stripe-tab">
                                        <p class="text-muted mb-3">
                                            <i class="fas fa-lock me-1"></i>
                                            Pay securely with your credit/debit card, Stripe Link, Apple Pay, or Google Pay.
                                        </p>

                                        <div class="when-on">
                                            <?php if ($codeGiven && $trialDays > 0): ?>
                                                <p class="text-danger">
                                                    A discount code cannot be used together with the free trial.
                                                    <a href="<?php echo htmlspecialchars($withoutCode(true)); ?>">Remove the code</a>,
                                                    or untick the box to use it for one payment.
                                                </p>
                                            <?php else: ?>
                                                <?php if ($cardCodeNotTaken): ?>
                                                    <p class="text-danger">
                                                        The code <?php echo htmlspecialchars($discountCode); ?> cannot be used
                                                        with this payment.
                                                        <a href="<?php echo htmlspecialchars($withoutCode(true)); ?>">Remove the code</a>.
                                                    </p>
                                                <?php endif; ?>
                                                <?php $payBlock('stripe', true, 'btn-primary', 'fas fa-lock'); ?>
                                            <?php endif; ?>
                                        </div>
                                        <div class="when-off">
                                            <?php if ($cardCodeNotTaken): ?>
                                                <p class="text-danger">
                                                    The code <?php echo htmlspecialchars($discountCode); ?> cannot be used
                                                    with this payment.
                                                    <a href="<?php echo htmlspecialchars($withoutCode(false)); ?>">Remove the code</a>.
                                                </p>
                                            <?php endif; ?>
                                            <?php $payBlock('stripe', false, 'btn-primary', 'fas fa-lock'); ?>
                                        </div>

                                        <div class="text-center mt-3">
                                            <small class="text-muted">
                                                <i class="fas fa-shield-alt me-1"></i>
                                                Powered by Stripe — PCI DSS Level 1 certified
                                            </small>
                                        </div>
                                    </div>
                                <?php endif; ?>

                                <?php if ($paypalEnabled): ?>
                                    <!-- 🟡 PayPal -->
                                    <div class="tab-pane fade <?php echo !$stripeEnabled ? 'show active' : ''; ?>"
                                         id="paypal-pane" role="tabpanel" aria-labelledby="paypal-tab">
                                        <p class="text-muted mb-3">
                                            <i class="fas fa-lock me-1"></i>
                                            Pay securely with your PayPal account.
                                        </p>

                                        <div class="when-on">
                                            <?php if ($codeGiven): ?>
                                                <p class="text-danger">
                                                    Discount codes cannot be used with automatic renewal yet.
                                                    <a href="<?php echo htmlspecialchars($withoutCode(true)); ?>">Remove the code</a>,
                                                    or untick the box to use it for one payment.
                                                </p>
                                            <?php else: ?>
                                                <?php $payBlock('paypal', true, 'btn-warning', 'fab fa-paypal'); ?>
                                            <?php endif; ?>
                                        </div>
                                        <div class="when-off">
                                            <?php if ($codeNotTaken): ?>
                                                <p class="text-danger">
                                                    The code <?php echo htmlspecialchars($discountCode); ?> cannot be used
                                                    with this payment.
                                                    <a href="<?php echo htmlspecialchars($withoutCode(false)); ?>">Remove the code</a>.
                                                </p>
                                            <?php endif; ?>
                                            <?php $payBlock('paypal', false, 'btn-warning', 'fab fa-paypal'); ?>
                                        </div>

                                        <div class="text-center mt-3">
                                            <small class="text-muted">
                                                <i class="fas fa-shield-alt me-1"></i>
                                                You will be redirected to PayPal to complete payment
                                            </small>
                                        </div>
                                    </div>
                                <?php endif; ?>

                                <?php if ($cryptoEnabled): ?>
                                    <!-- 🟠 Cryptocurrency -->
                                    <div class="tab-pane fade <?php echo (!$stripeEnabled && !$paypalEnabled) ? 'show active' : ''; ?>"
                                         id="crypto-pane" role="tabpanel" aria-labelledby="crypto-tab">
                                        <p class="text-muted mb-3">
                                            <i class="fas fa-lock me-1"></i>
                                            Pay with Bitcoin, Ethereum, USDT, or USDC. It pays once and does not renew.
                                        </p>

                                        <div class="when-on alert alert-warning">
                                            Cryptocurrency cannot renew automatically. Untick "Renew automatically" to use it.
                                        </div>
                                        <div class="when-off">
                                            <?php if ($cryptoDiscount > 0): ?>
                                                <div class="alert alert-success border-0" role="alert">
                                                    <i class="fas fa-tag me-2"></i>
                                                    <strong><?php echo number_format($cryptoDiscount, 0); ?>% crypto discount applied!</strong>
                                                    <span class="text-decoration-line-through ms-2">
                                                        <?php echo $currencySymbol . number_format((float) PaymentManager::quote($tier, $billingCycle)['price'], 2); ?>
                                                    </span>
                                                    <strong class="ms-1">
                                                        <?php echo $currencySymbol . number_format($cryptoTotal, 2); ?>
                                                    </strong>
                                                </div>
                                            <?php endif; ?>

                                            <ul class="small border rounded py-2 pe-2 ps-4 mb-2">
                                                <?php foreach ($crypto['lines'] as $line): ?>
                                                    <li class="mb-1"><?php echo htmlspecialchars($line); ?></li>
                                                <?php endforeach; ?>
                                            </ul>
                                            <button type="submit" class="btn btn-dark btn-lg w-100 rounded-pill" name="pay" value="<?php echo htmlspecialchars('coinbase:' . $crypto['token']); ?>">
                                                <i class="fab fa-bitcoin me-2"></i>
                                                Pay with Crypto — <?php echo $currencySymbol . number_format($cryptoTotal, 2); ?>
                                            </button>
                                        </div>

                                        <div class="text-center mt-3">
                                            <small class="text-muted">
                                                <i class="fas fa-shield-alt me-1"></i>
                                                Powered by Coinbase Commerce — you will be redirected to complete payment
                                            </small>
                                        </div>
                                    </div>
                                <?php endif; ?>

                            </div>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- 🎁 Discount Code -->
                <div class="card border-0 shadow-sm mt-4">
                    <div class="card-body p-4">
                        <h6 class="fw-bold mb-3">
                            <i class="fas fa-gift text-primary me-2"></i>Discount Code
                        </h6>
                        <div class="input-group">
                            <input type="text" class="form-control" id="checkoutDiscountCode"
                                   placeholder="Enter promo code" maxlength="50"
                                   value="<?php echo htmlspecialchars($discountCode); ?>"
                                   aria-label="Discount code">
                            <button class="btn btn-outline-primary" type="button" id="applyDiscountBtn">
                                <i class="fas fa-check me-1"></i>Apply
                            </button>
                        </div>
                        <div id="discountMessage" class="mt-2 small" style="display: none;"></div>
                        <?php if ($codeGiven): ?>
                            <div class="mt-2 small">
                                <a href="<?php echo htmlspecialchars($withoutCode($renewTicked)); ?>">Remove the code</a>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <!-- ========================================================== -->
            <!-- 📋 Order Summary (Right Column) -->
            <!-- ========================================================== -->
            <div class="col-lg-4">
                <div class="card border-0 shadow-sm sticky-top" style="top: 5rem;">
                    <div class="card-header bg-primary text-white">
                        <h5 class="fw-bold mb-0">
                            <i class="fas fa-receipt me-2"></i>Order Summary
                        </h5>
                    </div>
                    <div class="card-body p-4">

                        <!-- 📦 Plan Details -->
                        <div class="d-flex justify-content-between align-items-start mb-3">
                            <div>
                                <h6 class="fw-bold mb-0"><?php echo htmlspecialchars($tier['tierName']); ?> Plan</h6>
                                <small class="text-muted">
                                    One <?php echo $billingCycle === 'yearly' ? 'year' : 'month'; ?> of the plan
                                </small>
                            </div>
                        </div>

                        <hr>

                        <!-- 💰 What each way of paying charges -->
                        <div id="orderTotals" class="mb-3">
                            <?php foreach ($rows as [$way, $amount, $note]): ?>
                                <div class="d-flex justify-content-between mb-2">
                                    <span>
                                        <span class="fw-bold"><?php echo htmlspecialchars(count($rows) > 1 ? $way : 'Total'); ?></span><br>
                                        <small class="text-muted"><?php echo htmlspecialchars($note); ?></small>
                                    </span>
                                    <span class="fw-bold fs-5 text-primary">
                                        <?php echo htmlspecialchars(CheckoutTerms::money($amount, $currency)); ?>
                                    </span>
                                </div>
                            <?php endforeach; ?>
                        </div>

                        <?php /* No trial is promised to someone this page has just refused to sell to. */ ?>
                        <?php if ($stripeEnabled && $taken === null && $planRunning === null && !empty($tier['trialDays']) && $tier['trialDays'] > 0): ?>
                            <div class="alert alert-info border-0 py-2 mb-3" role="alert">
                                <small>
                                    <i class="fas fa-clock me-1"></i>
                                    <?php echo ($paypalEnabled || $cryptoEnabled) ? 'Paying by Card / Link with automatic renewal on: your' : 'With automatic renewal on: your'; ?>
                                    <?php echo intval($tier['trialDays']); ?>-day free trial starts today.
                                    You will not be charged until the trial ends.
                                </small>
                            </div>
                        <?php endif; ?>

                        <!-- ✅ Features Preview -->
                        <div class="mt-3">
                            <h6 class="fw-bold small text-muted mb-2">WHAT YOU GET</h6>
                            <?php
                            $features = json_decode($tier['features'] ?? '[]', true) ?: [];
                            $showFeatures = array_slice($features, 0, 5);
                            ?>
                            <ul class="list-unstyled small">
                                <?php foreach ($showFeatures as $feature): ?>
                                    <li class="mb-1">
                                        <i class="fas fa-check text-success me-2"></i>
                                        <?php echo htmlspecialchars($feature); ?>
                                    </li>
                                <?php endforeach; ?>
                                <?php if (count($features) > 5): ?>
                                    <li class="text-muted">
                                        <i class="fas fa-ellipsis-h me-2"></i>
                                        and <?php echo count($features) - 5; ?> more features
                                    </li>
                                <?php endif; ?>
                            </ul>
                        </div>

                        <!-- 🔒 Trust Signals -->
                        <div class="text-center mt-4 pt-3 border-top">
                            <div class="d-flex justify-content-center gap-3 text-muted small">
                                <span><i class="fas fa-lock me-1"></i>Secure</span>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

        </div>
    </div>
</section>

<!-- 🎨 Custom Styles -->
<style>
    .nav-pills .nav-link {
        border-radius: 0.5rem;
        padding: 0.75rem 1rem;
        font-weight: 500;
    }

    .nav-pills .nav-link:not(.active) {
        background: #f8f9fa;
        color: #495057;
    }

    .nav-pills .nav-link:not(.active):hover {
        background: #e9ecef;
    }

    /* "Renew automatically": only the words and button that match the box */
    .renew-box:checked ~ .tab-content .when-off,
    .renew-box:not(:checked) ~ .tab-content .when-on {
        display: none;
    }

    .checkout-content .card {
        border-radius: 1rem;
        overflow: hidden;
    }
</style>

<!-- Without JavaScript the tabs cannot be switched, so every way of paying is shown -->
<noscript>
    <style>
        #paymentTabs { display: none; }
        #paymentTabContent > .tab-pane { display: block; opacity: 1; margin-bottom: 2rem; }
    </style>
</noscript>

<!-- ⚡ JavaScript: Discount Code & Form Handling -->
<script>
document.addEventListener('DOMContentLoaded', function() {
    'use strict';

    // ========================================================================
    // 🎁 Discount Code Application
    // ========================================================================

    var applyBtn = document.getElementById('applyDiscountBtn');
    var discountInput = document.getElementById('checkoutDiscountCode');
    var discountMsg = document.getElementById('discountMessage');

    if (applyBtn && discountInput) {
        applyBtn.addEventListener('click', function() {
            var code = discountInput.value.trim();
            var url = new URL(window.location.href);
            if (code.length === 0 && !url.searchParams.has('discount')) {
                return;
            }

            // 🔄 Reload page with discount code
            if (code.length === 0) {
                // An emptied box takes the code off again
                url.searchParams.delete('discount');
            } else {
                url.searchParams.set('discount', code);
            }
            var box = document.getElementById('autoRenew');
            if (box) {
                url.searchParams.set('renew', box.checked ? '1' : '0');
            }
            window.location.href = url.toString();
        });

        discountInput.addEventListener('keypress', function(e) {
            if (e.key === 'Enter') {
                applyBtn.click();
            }
        });
    }

    // ========================================================================
    // 🔄 Show that the pay button was pressed
    // ========================================================================

    var form = document.getElementById('checkoutForm');
    if (form) {
        form.addEventListener('submit', function(e) {
            var btn = e.submitter;
            if (btn) {
                // Afterwards: a button disabled now would not send its value
                setTimeout(function() {
                    btn.disabled = true;
                    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Redirecting...';
                }, 0);
            }
        });
    }
});
</script>

<?php
// 📄 Include footer
require_once SIGNULA_ROOT . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'layout' . DIRECTORY_SEPARATOR . 'public-footer.php';
?>
