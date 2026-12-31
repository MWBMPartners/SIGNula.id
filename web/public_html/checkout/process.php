<?php
/**
 * ============================================================================
 * ⚙️ SIGNula - Payment Processor
 * ============================================================================
 *
 * Purpose: Route checkout form submissions to the appropriate payment provider
 * PHP Version: 8.3+
 *
 * This endpoint receives POST requests from the checkout page and:
 * 1. Validates CSRF token and request parameters
 * 2. Records a pending payment in tblPayments
 * 3. Creates a checkout session/order with the selected provider
 *
 * The button pressed ('pay') and the box ('auto_renew') decide: PayPal with the
 * box ticked is a subscription, without it one order. A card is the same: the
 * box decides between a Stripe subscription and one payment. See
 * payments/CheckoutTerms.php.
 * 4. Redirects the user to the provider's hosted checkout
 *
 * Supported Providers:
 * - stripe → StripeProvider::createCheckoutSession()
 * - paypal → PayPalProvider::createSubscription() or createOrder()
 * - coinbase → CoinbaseProvider::createCharge()
 *
 * @package    SIGNula
 * @subpackage Payments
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

// 🔒 POST only
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: /pricing');
    exit;
}

// 🔒 Authentication required
if (!Auth::isAuthenticated()) {
    header('Location: /login');
    exit;
}
Auth::stopIfSignInHeld(); // 🎂 nothing is sold before the age check (#170)

// 🔐 CSRF validation
$csrfToken = $_POST['csrf_token'] ?? '';
if (!SecurityUtils::verifyCSRFToken($csrfToken)) {
    $_SESSION['checkout_error'] = 'Security validation failed. Please try again.';
    header('Location: /checkout?' . http_build_query(['tier' => $_POST['tier'] ?? '', 'cycle' => $_POST['cycle'] ?? '',
        'renew' => ($_POST['auto_renew'] ?? '') === '1' ? '1' : '0']));
    exit;
}

// 👤 Current user
$currentUser = Auth::getCurrentUser();
$userID = (int) $currentUser['userID'];
$userEmail = $currentUser['email'] ?? '';

// ========================================================================
// 📋 VALIDATE PARAMETERS
// ========================================================================

// The button pressed says how to pay and which words were beside it
[$provider, $agreed] = array_pad(explode(':', is_string($_POST['pay'] ?? null) ? $_POST['pay'] : '', 2), 2, '');
// The "Renew automatically" box: sent only when it is ticked
$autoRenew = ($_POST['auto_renew'] ?? '') === '1';
$tierSlug = trim($_POST['tier'] ?? '');
$billingCycle = trim($_POST['cycle'] ?? 'monthly');
$discountCode = trim($_POST['discount_code'] ?? '');

// Enter in the form presses a button that chooses no way of paying
if ($provider === '' && isset($_POST['pay'])) {
    $_SESSION['checkout_error'] = 'Press one of the pay buttons to choose how to pay. No new payment has been taken.';
    header('Location: /checkout?' . http_build_query(['tier' => $tierSlug, 'cycle' => $billingCycle,
        'discount' => $discountCode, 'renew' => $autoRenew ? '1' : '0']));
    exit;
}

// 🔍 Validate provider
$validProviders = ['stripe', 'paypal', 'coinbase'];
if (!in_array($provider, $validProviders, true)) {
    $_SESSION['checkout_error'] = 'Invalid payment provider selected.';
    header('Location: /pricing');
    exit;
}

// 🔍 Validate billing cycle
if (!in_array($billingCycle, ['monthly', 'yearly'], true)) {
    $billingCycle = 'monthly';
}

// 🔍 Fetch tier
$tier = PaymentManager::getTier($tierSlug);
if ($tier === null) {
    $_SESSION['checkout_error'] = 'Invalid subscription plan selected.';
    header('Location: /pricing');
    exit;
}

// ========================================================================
// 💰 CALCULATE AMOUNTS
// ========================================================================

$price = ($billingCycle === 'yearly')
    ? floatval($tier['yearlyPrice'])
    : floatval($tier['monthlyPrice']);

$currency = $tier['currency'] ?? 'GBP';
$discountAmount = 0;

// Earlier PayPal orders with no known outcome are looked up first: one given up
// gives its discount code back, and one still open stops a card payment too
$taken = null; // set when one of them turns out to have been paid
if ($provider === 'paypal' || ($provider === 'stripe' && PaymentManager::unsettledPayPal($userID) !== null)) {
    try {
        require_once SIGNULA_ROOT . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'payments' . DIRECTORY_SEPARATOR . 'PayPalProvider.php';
        $taken = PayPalProvider::settleEarlierOrders($userID);
    } catch (\Throwable $e) {
        // Whatever could not be settled is still open, and still stops the payment
        app_log('[checkout] earlier PayPal orders: ' . $e->getMessage());
    }
}

// An earlier card checkout is closed before another payment is started, so
// that two cannot both be paid, and a code it held is free again
try {
    require_once SIGNULA_ROOT . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'payments' . DIRECTORY_SEPARATOR . 'StripeProvider.php';
    $taken ??= StripeProvider::closeOpenCheckouts($userID);
} catch (\Throwable $e) {
    app_log('[checkout] earlier card checkouts: ' . $e->getMessage());
    $taken ??= 'An earlier card payment of yours could not be checked. Please try again in a few minutes.';
}

$turnBack = static function (string $why) use ($tierSlug, $billingCycle, $discountCode, $autoRenew): never {
    $_SESSION['checkout_error'] = $why . ' No new payment has been taken.';
    // The box stays as the buyer left it
    header('Location: /checkout?' . http_build_query(array_filter(['tier' => $tierSlug, 'cycle' => $billingCycle,
        'discount' => $discountCode], 'strlen') + ['renew' => $autoRenew ? '1' : '0']));
    exit;
};

// 🎁 Validate discount code
if (!empty($discountCode)) {
    $discountResult = PaymentManager::validateDiscountCode($discountCode, $tierSlug, $provider, $price);
    if ($discountResult['valid'] ?? false) {
        $discountAmount = floatval($discountResult['discountAmount'] ?? 0);
    }
}

// 💵 Tax
$taxEnabled = getSetting('payment.tax_enabled', '1') === '1';
$taxRate = floatval(getSetting('payment.tax_rate', '20.00'));
$subtotal = $price - $discountAmount;
$taxAmount = $taxEnabled ? round($subtotal * ($taxRate / 100), 2) : 0;
$total = round($subtotal + $taxAmount, 2);

// 🪙 Apply crypto discount if applicable
if ($provider === 'coinbase') {
    $cryptoDiscount = floatval(getSetting('payment.crypto.discount_percent', '0'));
    if ($cryptoDiscount > 0) {
        $total = round($total * (1 - $cryptoDiscount / 100), 2);
    }
}

// 🔍 Determine base URLs for callbacks
$baseURL = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https' : 'http')
    . '://' . ($_SERVER['HTTP_HOST'] ?? 'account.signula.id');

$successURL = $baseURL . '/checkout/success';
$cancelURL = $baseURL . '/checkout/cancel';

// The words the buyer saw must be the words for what is about to happen
$agreedTerms = static function () use ($tier, $billingCycle, $autoRenew, $provider, $discountCode, $agreed, $turnBack): array {
    $terms = CheckoutTerms::build($tier, $billingCycle, $autoRenew, $provider, $discountCode);
    if (!hash_equals($terms['token'], $agreed)) {
        $turnBack('The price or the terms did not match what you chose. Please check "Renew automatically" and the '
            . 'wording, then press the button again.');
    }
    return $terms;
};

// A PayPal subscription started and not finished is dealt with before money is
// taken another way. createSubscription() does this itself
$earlierSubscription = static function () use ($userID): ?string {
    if (!Database::fetchOne("SELECT choiceID FROM tblRenewalChoices WHERE userID = ? AND provider = 'paypal'
            AND subscriptionID IS NULL AND closedAt IS NULL AND providerSubscriptionID IS NOT NULL LIMIT 1", [$userID], 'i')) {
        return null;
    }
    require_once SIGNULA_ROOT . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'payments' . DIRECTORY_SEPARATOR . 'PayPalProvider.php';
    return PayPalProvider::settleEarlierSubscriptions($userID);
};

// ========================================================================
// ⚙️ ROUTE TO PROVIDER
// ========================================================================

try {
    // Nothing is bought by an account waiting to be deleted
    $deleting = PaymentManager::deletionBlocker($userID);
    if ($deleting !== null) {
        $turnBack($deleting);
    }

    switch ($provider) {

        // ==============================================================
        // 🔵 STRIPE
        // ==============================================================
        case 'stripe':
            require_once SIGNULA_ROOT . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'payments' . DIRECTORY_SEPARATOR . 'StripeProvider.php';

            if (!StripeProvider::isEnabled()) {
                throw new \RuntimeException('Stripe payments are not currently available.');
            }

            $stop = $taken;
            if ($stop === null && $discountCode !== '' && !($discountResult['valid'] ?? false)) {
                $stop = ($discountResult['message'] ?? 'That discount code cannot be used') . '.';
            }
            if ($stop === null && $discountCode !== '' && $discountAmount <= 0) {
                $stop = 'That discount code does not reduce the price of a card payment.';
            }
            if ($stop === null && $discountCode !== '' && $autoRenew && (int) ($tier['trialDays'] ?? 0) > 0) {
                $stop = 'A discount code cannot be used together with the free trial. Remove the code to start the '
                    . 'trial, or untick "Renew automatically" to use the code on one payment.';
            }
            $stop ??= PaymentManager::runningPlanBlocker($userID, 'a card')
                ?? PaymentManager::unsettledPayPal($userID) ?? $earlierSubscription();
            if ($stop !== null) {
                $turnBack($stop);
            }
            $terms = $agreedTerms();
            if ((float) $terms['price'] <= 0) {
                $turnBack('There is nothing to pay by card for this choice.');
            }
            if ($autoRenew && CheckoutTerms::tooSmallToTake($terms['firstPrice'], $terms['currency'])) {
                $turnBack('With that code the first payment would be ' . CheckoutTerms::money($terms['firstPrice'], $terms['currency'])
                    . ', which is too small for a card payment. Remove the code to go on.');
            }
            $choiceID = CheckoutTerms::record($userID, (int) $tier['tierID'], $billingCycle, $autoRenew, 'stripe', $terms);
            $total = (float) $terms['firstPrice'];

            $result = StripeProvider::createCheckoutSession(
                $userID,
                (int) $tier['tierID'],
                $billingCycle,
                [
                    // createCheckoutSession() adds the session id to successURL
                    'customerEmail' => $userEmail,
                    'successURL' => $successURL . '?provider=stripe',
                    'cancelURL' => $cancelURL . '?provider=stripe',
                    'renews' => $autoRenew,
                    'terms' => $terms,
                    'trialDays' => $terms['trialDays'],
                    'discountCode' => $discountCode,
                    'choiceID' => $choiceID,
                ]
            );

            if ($result['success'] ?? false) {
                // 📊 Log checkout initiation
                ActivityLogger::log(
                    $userID,
                    'checkout_stripe_initiated',
                    'payment',
                    'info',
                    'Stripe checkout session created for ' . $tier['tierName'] . ' (' . $billingCycle . ')',
                    [
                        'sessionID' => $result['sessionID'] ?? '',
                        'tierSlug' => $tierSlug,
                        'amount' => $total,
                    ]
                );

                // 🔗 Redirect to Stripe Checkout
                header('Location: ' . $result['url']);
                exit;
            }

            throw new \RuntimeException($result['error'] ?? 'Failed to create Stripe checkout session.');

        // ==============================================================
        // 🟡 PAYPAL
        // ==============================================================
        case 'paypal':
            require_once SIGNULA_ROOT . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'payments' . DIRECTORY_SEPARATOR . 'PayPalProvider.php';

            if (!PayPalProvider::isEnabled()) {
                throw new \RuntimeException('PayPal payments are not currently available.');
            }

            // Money is not taken for a plan that could not then be switched on
            $stop = $taken;
            if ($stop === null && $autoRenew && $discountCode !== '') {
                $stop = 'Discount codes cannot be used with automatic renewal yet. Remove the code, or untick "Renew automatically".';
            }
            if ($stop === null && !$autoRenew) {
                $stop = $earlierSubscription();
            }
            $stop ??= PaymentManager::purchaseBlocker($userID, (int) $tier['tierID']);
            if ($stop === null && $discountCode !== '' && !($discountResult['valid'] ?? false)) {
                // Better said here than charging the full price without a word
                $stop = ($discountResult['message'] ?? 'That discount code cannot be used') . '.';
            }
            if ($stop === null && $discountCode !== '' && $discountAmount <= 0) {
                // e.g. a free trial code, which a PayPal purchase does not have
                $stop = 'That discount code does not reduce the price of a PayPal payment.';
            }
            if ($stop !== null) {
                $turnBack($stop);
            }

            $terms = $agreedTerms();
            $description = 'SIGNula ' . $tier['tierName'] . ' Plan (' . ucfirst($billingCycle) . ')';

            if ($autoRenew) {
                // A PayPal subscription; it records the choice itself
                $result = PayPalProvider::createSubscription(
                    (int) $tier['tierID'],
                    $billingCycle,
                    $successURL . '?provider=paypal',
                    $cancelURL . '?provider=paypal',
                    ['userID' => $userID, 'autoRenew' => true, 'wording' => $terms['wording'], 'price' => $terms['price']]
                );
                if (!($result['success'] ?? false)) {
                    $turnBack(rtrim((string) $result['message'], '.') . '.');
                }
                $_SESSION['paypal_subscription_id'] = $result['subscriptionID'];
                unset($_SESSION['paypal_order_id']);
                ActivityLogger::log($userID, 'checkout_paypal_initiated', 'payment', 'info',
                    'PayPal subscription started for ' . $tier['tierName'] . ' (' . $billingCycle . ')',
                    ['subscriptionID' => $result['subscriptionID'], 'tierSlug' => $tierSlug, 'amount' => $terms['price']]);
                header('Location: ' . $result['approvalURL']);
                exit;
            }

            $choiceID = CheckoutTerms::record($userID, (int) $tier['tierID'], $billingCycle, false, 'paypal', $terms);
            $total = (float) $terms['price'];
            $taxAmount = (float) $terms['taxAmount'];
            $discountAmount = $terms['discountAmount'];

            $result = PayPalProvider::createOrder(
                $total,
                $currency,
                $description,
                [
                    'userID' => $userID,
                    'taxAmount' => $taxAmount,
                    'taxRate' => $taxEnabled ? $taxRate : 0,
                    'discountCode' => $discountAmount > 0 ? $discountCode : null,
                    'discountAmount' => $discountAmount,
                    // What was ordered, read back when the money is captured
                    'metadata' => [
                        'tier_id' => (int) $tier['tierID'],
                        'billing_cycle' => $billingCycle,
                        'renewal_choice_id' => $choiceID,
                    ],
                    'return_url' => $successURL . '?provider=paypal',
                    'cancel_url' => $cancelURL . '?provider=paypal',
                ]
            );

            if ($result['success'] ?? false) {
                // 💾 Store order ID in session for capture on return
                $_SESSION['paypal_order_id'] = $result['orderID'];
                unset($_SESSION['paypal_subscription_id']);
                $_SESSION['paypal_tier_id'] = (int) $tier['tierID'];
                $_SESSION['paypal_billing_cycle'] = $billingCycle;
                $_SESSION['paypal_amount'] = $total;

                ActivityLogger::log(
                    $userID,
                    'checkout_paypal_initiated',
                    'payment',
                    'info',
                    'PayPal order created for ' . $tier['tierName'] . ' (' . $billingCycle . ')',
                    [
                        'orderID' => $result['orderID'] ?? '',
                        'tierSlug' => $tierSlug,
                        'amount' => $total,
                    ]
                );

                // 🔗 Redirect to PayPal approval page
                header('Location: ' . $result['approvalURL']);
                exit;
            }

            throw new \RuntimeException($result['error'] ?? 'Failed to create PayPal order.');

        // ==============================================================
        // 🟠 COINBASE (Crypto)
        // ==============================================================
        case 'coinbase':
            require_once SIGNULA_ROOT . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'payments' . DIRECTORY_SEPARATOR . 'CoinbaseProvider.php';

            // A cryptocurrency payment pays once: a ticked box is not ignored
            if ($autoRenew) {
                $turnBack('Cryptocurrency cannot renew automatically. To use it, untick "Renew automatically".');
            }

            if (!CoinbaseProvider::isEnabled()) {
                throw new \RuntimeException('Cryptocurrency payments are not currently available.');
            }

            $stop = $taken ?? PaymentManager::runningPlanBlocker($userID, 'cryptocurrency') ?? $earlierSubscription();
            if ($stop !== null) {
                $turnBack($stop);
            }

            $description = 'SIGNula ' . $tier['tierName'] . ' Plan (' . ucfirst($billingCycle) . ')';

            $result = CoinbaseProvider::createCharge(
                $total,
                $currency,
                $description,
                $userID,
                [
                    'tier_id' => (int) $tier['tierID'],
                    'tier_slug' => $tierSlug,
                    'billing_cycle' => $billingCycle,
                    'discount_code' => $discountCode,
                    'redirect_url' => $successURL . '?provider=coinbase',
                    'cancel_url' => $cancelURL . '?provider=coinbase',
                ]
            );

            if ($result['success'] ?? false) {
                $_SESSION['coinbase_charge_id'] = $result['chargeID'];
                $_SESSION['coinbase_tier_id'] = (int) $tier['tierID'];
                $_SESSION['coinbase_billing_cycle'] = $billingCycle;

                ActivityLogger::log(
                    $userID,
                    'checkout_crypto_initiated',
                    'payment',
                    'info',
                    'Coinbase charge created for ' . $tier['tierName'] . ' (' . $billingCycle . ')',
                    [
                        'chargeID' => $result['chargeID'] ?? '',
                        'chargeCode' => $result['chargeCode'] ?? '',
                        'tierSlug' => $tierSlug,
                        'amount' => $total,
                    ]
                );

                // 🔗 Redirect to Coinbase Commerce hosted checkout
                header('Location: ' . $result['hostedURL']);
                exit;
            }

            throw new \RuntimeException($result['error'] ?? 'Failed to create crypto charge.');

        default:
            throw new \RuntimeException('Unsupported payment provider: ' . $provider);
    }

} catch (\Throwable $e) {
    // ========================================================================
    // 🚨 ERROR HANDLING
    // ========================================================================

    // 📊 Log the error
    ActivityLogger::log(
        $userID,
        'checkout_error',
        'payment',
        'error',
        'Checkout processing error: ' . $e->getMessage(),
        [
            'provider' => $provider,
            'tierSlug' => $tierSlug,
            'billingCycle' => $billingCycle,
            'amount' => $total,
            'file' => $e->getFile(),
            'line' => $e->getLine(),
        ]
    );

    // 🔙 Redirect back to checkout with error
    // Starting a checkout takes no money, whatever went wrong
    $_SESSION['checkout_error'] = 'We could not start your payment. No payment has been taken. Please try again.';
    header('Location: /checkout?' . http_build_query([
        'tier' => $tierSlug,
        'cycle' => $billingCycle,
        'discount' => $discountCode,
        'renew' => $autoRenew ? '1' : '0',
    ]));
    exit;
}
