<?php
/**
 * ============================================================================
 * ✅ SIGNula - Payment Success Page
 * ============================================================================
 *
 * Purpose: Display payment confirmation after successful checkout
 * PHP Version: 8.3+
 *
 * This page handles the return redirect from payment providers:
 * - Stripe: Verifies checkout session, captures payment
 * - PayPal: Captures the approved order
 * - Coinbase: Displays pending confirmation (blockchain settlement)
 *
 * Calls PaymentManager::completePayment() and createSubscription()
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

// 🔒 Authentication required
if (!Auth::isAuthenticated()) {
    header('Location: /login');
    exit;
}

$currentUser = Auth::getCurrentUser();
$userID = (int) $currentUser['userID'];
$provider = trim($_GET['provider'] ?? '');

// ========================================================================
// ⚙️ PROVIDER-SPECIFIC POST-PAYMENT PROCESSING
// ========================================================================

$paymentStatus = 'unknown';
$statusMessage = '';
$statusIcon = 'fas fa-question-circle';
$statusColor = 'warning';
$receiptURL = null;
$subscriptionCreated = false;

try {
    switch ($provider) {

        // ==============================================================
        // 🔵 STRIPE — Verify checkout session
        // ==============================================================
        case 'stripe':
            $sessionID = trim($_GET['session_id'] ?? '');

            if (!empty($sessionID)) {
                require_once SIGNULA_ROOT . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'payments' . DIRECTORY_SEPARATOR . 'StripeProvider.php';

                // Stripe is asked, and only about this person's own checkout
                $session = StripeProvider::retrieveCheckoutSession($sessionID)['session'] ?? null;
                if (($session['id'] ?? '') !== $sessionID || (int) ($session['metadata']['signula_user_id'] ?? 0) !== $userID) {
                    $paymentStatus = 'checking';
                    $statusIcon = 'fas fa-hourglass-half';
                    $statusMessage = 'We could not confirm this with Stripe just now. Please do not pay again. '
                        . 'Reload this page in a few minutes, and contact support if it still says this.';
                    break;
                }

                $done = ($session['status'] ?? '') === 'complete' && ($session['payment_status'] ?? '') !== 'unpaid';
                // Dealt with now if Stripe's message has not arrived yet
                $outcome = $done ? StripeProvider::settleCheckout($sessionID) : 'open';
                $renews = ($session['mode'] ?? '') === 'subscription';
                $every = ($session['metadata']['signula_billing_cycle'] ?? '') === 'yearly' ? 'year' : 'month';
                // One payment can be on record with no plan given for it (the
                // person got another in the meantime)
                $intent = $session['payment_intent'] ?? null;
                $intent = (string) (is_array($intent) ? ($intent['id'] ?? '') : $intent);
                $noPlan = $done && !$renews && Database::fetchOne('SELECT paymentID FROM tblPayments WHERE userID = ?
                        AND transactionID IN (?, ?) AND subscriptionID IS NULL LIMIT 1',
                    [$userID, $sessionID, $intent !== '' ? $intent : $sessionID], 'iss') !== null;

                if ($noPlan && $outcome === 'paid') {
                    $paymentStatus = 'received';
                    $statusIcon = 'fas fa-info-circle';
                    $statusMessage = 'Stripe has taken your payment, but your plan is not switched on. '
                        . 'Please do not pay again: contact support.';
                } elseif ($done && $outcome === 'paid') {
                    // A free trial, or a code for the whole first payment
                    $paymentStatus = $renews && (int) ($session['amount_total'] ?? 0) === 0 ? 'started' : 'success';
                    $statusIcon = 'fas fa-check-circle';
                    $statusColor = 'success';
                    $statusMessage = match (true) {
                        !$renews => "Your payment has been received. It pays for one {$every} and does not renew automatically.",
                        (int) ($session['amount_total'] ?? 0) === 0 => 'Your plan has started and nothing has been charged yet. '
                            . 'It renews automatically until it is cancelled. You can turn renewal off, or cancel, on the '
                            . 'Billing page of your account.',
                        default => 'Your payment has been received. Your plan renews automatically until it is cancelled. '
                            . 'You can turn renewal off, or cancel, on the Billing page of your account.',
                    };
                } elseif ($done) {
                    $paymentStatus = 'received';
                    $statusIcon = 'fas fa-info-circle';
                    $statusMessage = 'Stripe has your checkout, but your plan is not switched on yet. '
                        . 'Please do not pay again: contact support if it is not on within an hour.';
                } else {
                    $paymentStatus = 'pending';
                    $statusIcon = 'fas fa-hourglass-half';
                    $statusColor = 'info';
                    $statusMessage = 'Stripe has not confirmed this payment yet. Please do not pay again.';
                }
            }
            break;

        // ==============================================================
        // 🟡 PAYPAL — Capture approved order
        // ==============================================================
        case 'paypal':
            // A subscription comes back with its id in the address. It is only
            // looked at when this buyer started it, and PayPal is asked
            $paypalSubID = is_string($_GET['subscription_id'] ?? null) ? $_GET['subscription_id'] : '';
            if ($paypalSubID === '') {
                // Should PayPal not add the id, the one just started is looked at
                $paypalSubID = (string) ($_SESSION['paypal_subscription_id'] ?? '');
            }
            if ($paypalSubID !== '') {
                require_once SIGNULA_ROOT . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'payments' . DIRECTORY_SEPARATOR . 'PayPalProvider.php';

                $result = PayPalProvider::finishSubscription($userID, $paypalSubID);
                $subscriptionCreated = $result['outcome'] === 'active';

                [$paymentStatus, $statusIcon, $statusColor, $statusMessage] = match ($result['outcome']) {
                    'active' => ['success', 'fas fa-check-circle', 'success', match ($result['renews']) {
                        true => 'Your PayPal subscription is on. It renews automatically until it is cancelled; '
                            . 'the next payment is about ' . date('j F Y', (int) strtotime($result['until'])) . '. '
                            . 'You can turn renewal off, or cancel, on the Billing page of your account.',
                        false => 'Your plan is on until ' . date('j F Y', (int) strtotime($result['until'])) . '. '
                            . 'The PayPal subscription has been cancelled or paused, so as things stand it will not renew.',
                        null => 'Your PayPal subscription is on. We could not ask PayPal just now whether it will renew.',
                    }],
                    'unapproved' => ['stopped', 'fas fa-info-circle', 'warning',
                        'This subscription has not been approved at PayPal, so PayPal has not taken the first payment.'],
                    'ended' => ['received', 'fas fa-info-circle', 'info',
                        'The plan this PayPal subscription paid for is no longer active.'],
                    'duplicate' => ['received', 'fas fa-info-circle', 'warning',
                        'This subscription was not needed (you had a plan, or had chosen again), so PayPal has been '
                            . 'asked to cancel it. It has taken a payment: contact support, and do not pay again.'],
                    'replaced' => ['stopped', 'fas fa-info-circle', 'warning',
                        'This PayPal subscription was replaced or cancelled. No payment has been taken for it.'],
                    'refused' => ['received', 'fas fa-info-circle', 'warning',
                        'We could not switch this subscription on. Please do not pay again: contact support.'],
                    'waiting' => ['pending', 'fas fa-hourglass-half', 'info',
                        'PayPal has not taken the first payment yet. Your plan is switched on when it does. '
                            . 'Please do not pay again.'],
                    default => ['checking', 'fas fa-hourglass-half', 'warning',
                        'We could not yet confirm this with PayPal. Please do not pay again. '
                            . 'Reload this page in a few minutes, and contact support if it still says this.'],
                };
                break;
            }

            $paypalOrderID = $_SESSION['paypal_order_id'] ?? '';

            if (!empty($paypalOrderID)) {
                require_once SIGNULA_ROOT . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'payments' . DIRECTORY_SEPARATOR . 'PayPalProvider.php';

                // 💰 Capture it, or find out what already happened to it. The
                // order stays in the session so a reload asks again
                $result = PayPalProvider::finishCheckout($userID, $paypalOrderID);
                $subscriptionCreated = $result['outcome'] === 'done';

                [$paymentStatus, $statusIcon, $statusColor, $statusMessage] = match ($result['outcome']) {
                    'done' => ['success', 'fas fa-check-circle', 'success',
                        'Your PayPal payment has been received. It pays for one '
                            . ($result['cycle'] === 'yearly' ? 'year' : 'month') . ' and does not renew automatically.'],
                    'paid_no_plan' => ['received', 'fas fa-hourglass-half', 'info',
                        'PayPal has taken your payment, but your plan is not switched on. Please do not pay again: contact support.'],
                    'ended' => ['received', 'fas fa-info-circle', 'info',
                        'Your PayPal payment was received. The plan it paid for is no longer active.'],
                    'refunded' => ['refunded', 'fas fa-undo', 'info', 'This PayPal payment has been refunded.'],
                    'pending' => ['pending', 'fas fa-hourglass-half', 'info',
                        'PayPal is still processing your payment. Your plan is switched on when PayPal confirms it. '
                            . 'Please do not pay again.'],
                    'stopped' => ['stopped', 'fas fa-info-circle', 'warning',
                        $result['message'] . ' No payment has been taken for this order.'],
                    'declined' => ['failed', 'fas fa-times-circle', 'danger',
                        'PayPal did not take your payment. No money has left your account.'],
                    default => ['checking', 'fas fa-hourglass-half', 'warning',
                        'We could not yet confirm with PayPal whether your payment was taken. Please do not pay again. '
                            . 'Reload this page in a few minutes, and contact support if it still says this.'],
                };

                ActivityLogger::log(
                    $userID,
                    'checkout_paypal_completed',
                    'payment',
                    'info',
                    'Returned from PayPal: ' . $result['outcome'],
                    ['orderID' => $paypalOrderID, 'outcome' => $result['outcome']]
                );
            }
            break;

        // ==============================================================
        // 🟠 COINBASE — Display pending (blockchain confirmation needed)
        // ==============================================================
        case 'coinbase':
            $paymentStatus = 'pending';
            $statusMessage = 'Your cryptocurrency payment has been initiated. '
                . 'It may take a few minutes for the blockchain to confirm the transaction. '
                . 'You will receive an email once your payment is confirmed.';
            $statusIcon = 'fas fa-hourglass-half';
            $statusColor = 'info';

            // 🧹 Clean up session
            unset($_SESSION['coinbase_charge_id'], $_SESSION['coinbase_tier_id'],
                  $_SESSION['coinbase_billing_cycle']);

            ActivityLogger::log(
                $userID,
                'checkout_crypto_returned',
                'payment',
                'info',
                'User returned from Coinbase Commerce checkout (awaiting blockchain confirmation)',
                []
            );
            break;

        default:
            $paymentStatus = 'unknown';
            $statusMessage = 'Payment status could not be determined. If you were charged, your subscription will be activated shortly.';
            $statusIcon = 'fas fa-question-circle';
            $statusColor = 'warning';
    }

} catch (\Throwable $e) {
    $paymentStatus = 'error';
    $statusMessage = 'An error occurred verifying your payment. If you were charged, please contact support.';
    $statusIcon = 'fas fa-exclamation-triangle';
    $statusColor = 'danger';

    ActivityLogger::log(
        $userID,
        'checkout_success_error',
        'payment',
        'error',
        'Error on payment success page: ' . $e->getMessage(),
        ['provider' => $provider, 'file' => $e->getFile(), 'line' => $e->getLine()]
    );
}

// 🎨 Page metadata
$pageTitle = ($paymentStatus === 'started' ? 'Plan Started' : 'Payment ' . ucfirst($paymentStatus)) . ' - SIGNula';
$metaDescription = 'Your SIGNula payment status.';
$currentPage = 'pricing';

require_once SIGNULA_ROOT . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'layout' . DIRECTORY_SEPARATOR . 'public-header.php';
?>

<!-- ✅ Payment Status Section -->
<section class="payment-status py-5">
    <div class="container">
        <div class="row justify-content-center">
            <div class="col-md-8 col-lg-6 text-center">

                <!-- 🎯 Status Icon -->
                <div class="mb-4">
                    <div class="d-inline-flex align-items-center justify-content-center rounded-circle bg-<?php echo $statusColor; ?> bg-opacity-10"
                         style="width: 120px; height: 120px;">
                        <i class="<?php echo $statusIcon; ?> text-<?php echo $statusColor; ?>" style="font-size: 3rem;"></i>
                    </div>
                </div>

                <!-- 📋 Status Message -->
                <h1 class="h2 fw-bold mb-3">
                    <?php
                    switch ($paymentStatus) {
                        case 'success':
                            echo 'Payment Successful!';
                            break;
                        case 'started':
                            echo 'Your Plan Has Started';
                            break;
                        case 'pending':
                            echo 'Payment Processing';
                            break;
                        case 'failed':
                            echo 'Payment Failed';
                            break;
                        case 'received':
                            echo 'Payment Received';
                            break;
                        case 'refunded':
                            echo 'Payment Refunded';
                            break;
                        case 'stopped':
                            echo 'No Payment Taken';
                            break;
                        case 'checking':
                            echo 'Checking Your Payment';
                            break;
                        default:
                            echo 'Payment Status';
                    }
                    ?>
                </h1>

                <p class="text-muted lead mb-4">
                    <?php echo htmlspecialchars($statusMessage); ?>
                </p>

                <?php if ($subscriptionCreated): ?>
                    <div class="alert alert-success border-0" role="alert">
                        <i class="fas fa-crown me-2"></i>
                        <strong>Your subscription is now active!</strong>
                    </div>
                <?php endif; ?>

                <?php if ($receiptURL): ?>
                    <a href="<?php echo htmlspecialchars($receiptURL); ?>" target="_blank" rel="noopener noreferrer"
                       class="btn btn-outline-primary mb-3">
                        <i class="fas fa-receipt me-2"></i>View Receipt
                    </a>
                <?php endif; ?>

                <!-- 🔗 Action Buttons -->
                <div class="d-flex justify-content-center gap-3 mt-4">
                    <a href="/dashboard" class="btn btn-primary btn-lg rounded-pill">
                        <i class="fas fa-tachometer-alt me-2"></i>Go to Dashboard
                    </a>
                    <a href="/settings" class="btn btn-outline-secondary btn-lg rounded-pill">
                        <i class="fas fa-cog me-2"></i>Account Settings
                    </a>
                </div>

                <?php if ($paymentStatus === 'failed'): ?>
                    <div class="mt-4">
                        <a href="/pricing" class="btn btn-warning rounded-pill">
                            <i class="fas fa-redo me-2"></i>Try Again
                        </a>
                    </div>
                <?php endif; ?>

            </div>
        </div>
    </div>
</section>

<?php
require_once SIGNULA_ROOT . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'layout' . DIRECTORY_SEPARATOR . 'public-footer.php';
?>
