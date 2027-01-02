<?php
/**
 * ============================================================================
 * 💳 SIGNula - Billing (#220 step 6)
 * ============================================================================
 *
 * The customer's plan: price, whether it renews, the next payment or end date,
 * payments made, and turning automatic renewal off and on or cancelling.
 * Every change is a form posted back here; nothing needs JavaScript. A person
 * only ever reaches their own plan.
 *
 * Turning renewal off or cancelling needs only a signed-in session, so that
 * stopping payments is never hard. Turning it on is a new agreement to pay, so
 * it also needs a sign-in within the last few minutes. So does agreeing to a
 * change of plan (PlanChanges); undoing one does not.
 *
 * Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
 *
 * @package SIGNula
 * ============================================================================
 */

require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '_config' . DIRECTORY_SEPARATOR . 'config.php';

requireLogin();

require_once SIGNULA_ROOT . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'payments'
    . DIRECTORY_SEPARATOR . 'SubscriptionBilling.php';
require_once SIGNULA_ROOT . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'payments'
    . DIRECTORY_SEPARATOR . 'Withdrawals.php';
require_once SIGNULA_ROOT . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'payments'
    . DIRECTORY_SEPARATOR . 'PlanChanges.php';
require_once SIGNULA_ROOT . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'payments'
    . DIRECTORY_SEPARATOR . 'CheckoutTerms.php';

$pageTitle = 'Billing';
$userID = (int) $_SESSION['userID'];
$self = '/settings/billing';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['action'] ?? '');
    $subscriptionID = (int) ($_POST['subscriptionID'] ?? 0);

    if (!SecurityUtils::verifyCSRFToken((string) ($_POST['csrf_token'] ?? ''))) {
        $result = ['success' => false, 'message' => 'This page had expired, so nothing was changed. Please try again.'];
    } elseif ($action === 'off' || $action === 'cancel') {
        $result = SubscriptionBilling::stopRenewal($userID, $subscriptionID, $action);
    } elseif ($action === 'on') {
        if (!Auth::signedInRecently($userID)) {
            redirect(Auth::reauthUrl($self));
        }
        $result = SubscriptionBilling::resumeRenewal($userID, $subscriptionID, (string) ($_POST['agreed'] ?? ''));
    } elseif ($action === 'change') {
        [$tierID, $cycle] = [(int) ($_POST['tier'] ?? 0), (string) ($_POST['cycle'] ?? '')];
        if (!Auth::signedInRecently($userID)) {
            redirect(Auth::reauthUrl($self . '?change=' . $tierID . '-' . rawurlencode($cycle)));
        }
        $result = PlanChanges::ask($userID, $subscriptionID, $tierID, $cycle, (string) ($_POST['agreed'] ?? ''));
    } elseif ($action === 'keep') {
        $result = PlanChanges::undo($userID, $subscriptionID);
    } else {
        $result = ['success' => false, 'message' => 'Nothing was changed.'];
    }

    $_SESSION['billing_result'] = $result;
    redirect($self);
}

$result = $_SESSION['billing_result'] ?? null;
unset($_SESSION['billing_result']);

$plan = SubscriptionBilling::current($userID);
$running = $plan !== null && SubscriptionBilling::isRunning($plan);
$provider = $plan === null ? null : SubscriptionBilling::providerOf($plan);
$stopped = $provider !== null && $plan['providerStoppedAt'] !== null;
$view = null;
$paused = $provider !== null && $plan['subscriptionStatus'] === 'paused';
if ($running && $provider !== null && !$stopped) {
    $view = SubscriptionBilling::providerView($plan);
    if ($view !== null && $view['ended']) {
        // Cancelled at the provider and we had not been told
        SubscriptionBilling::providerStopped((int) $plan['subscriptionID']);
        $plan = SubscriptionBilling::plan($userID, (int) $plan['subscriptionID']);
        $running = SubscriptionBilling::isRunning($plan);
        $stopped = $plan['providerStoppedAt'] !== null;
        $view = null;
    }
}

$e = static fn (?string $text): string => htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
$csrfToken = SecurityUtils::generateCSRFToken();

if ($plan !== null) {
    $name = $provider === null ? '' : SubscriptionBilling::providerName($provider);
    $free = (bool) Database::fetchOne(
        'SELECT 1 AS x FROM tblSubscriptionTiers WHERE tierID = ? AND tierID IN (' . SubscriptionRenewals::FREE_TIERS_SQL . ')',
        [(int) $plan['tierID']],
        'i'
    );
    // A change of plan may be in force at Stripe before its payment is recorded
    $billed = $view === null ? $plan : PlanChanges::asBilled($plan, $view['priceID']);
    $planName = $billed === $plan ? $plan['tierName'] : $billed['tierName'] . ' (' . match (true) {
        // A payment arrived that did not fit the change: it will not settle itself
        (PlanChanges::latest((int) $plan['subscriptionID'])['problem'] ?? null) !== null => 'the change is being checked',
        $billed['tierName'] === $plan['tierName'] => 'the change to paying ' . $billed['billingCycle'] . ' is taking effect',
        default => 'the change from ' . $plan['tierName'] . ' is taking effect',
    } . ')';
    $every = $billed['billingCycle'] === 'yearly' ? 'year' : 'month';
    $price = CheckoutTerms::money($view['price'] ?? $plan['amount'], (string) ($view['currency'] ?? $plan['currency']));
    $until = SubscriptionBilling::paidUntil($plan);
    $untilWords = $until === '9999-12-31' ? '' : SubscriptionBilling::day($until);
    // What the provider says, when it can be asked; else what we hold
    $renews = $view !== null ? $view['renews']
        : ($provider !== null && !$stopped && (int) $plan['autoRenew'] === 1);
    $asked = $provider !== null && !$stopped ? $plan['providerStopAsked'] : null;
    $overdue = $running && SubscriptionBilling::overdue($plan);
    $next = max($view['next'] ?? '', $until);
    $stoppable = ($running || $paused) && $provider !== null && !$stopped;
    $status = match (true) {
        $paused => 'Paused',
        !$running => 'Ended',
        $plan['subscriptionStatus'] === 'trial' => 'Free trial',
        in_array($plan['subscriptionStatus'], ['past_due', 'grace'], true) => 'Payment overdue',
        default => 'Active',
    };
    $confirming = ($_GET['confirm'] ?? '') === 'cancel' && $stoppable;
    $deleting = PaymentManager::deletionPending($userID);
    $terms = $running && !$deleting && $view !== null && $view['paused'] ? SubscriptionBilling::resumeTerms($plan, $view) : null;

    // A change of plan: the one waiting, one that lately failed, or the choice of one
    $change = PlanChanges::open((int) $plan['subscriptionID']);
    $last = $change === null ? PlanChanges::latest((int) $plan['subscriptionID']) : null;
    $failed = $last !== null && $last['status'] === 'failed'
        && $last['settledAt'] >= gmdate('Y-m-d H:i:s', time() - 14 * 86400) ? $last : null;
    $changeable = $change === null && $stoppable && PlanChanges::whyNotHere($plan) === null;
    $choosing = $change === null && isset($_GET['change']);
    $options = [];
    $chosen = null;
    $why = null;
    if ($choosing) {
        $there = PlanChanges::whyNotHere($plan) === null
            ? StripeProvider::readSubscription((string) $plan['paymentProviderSubscriptionID']) : null;
        $why = PlanChanges::whyNot($plan, $there);
        if ($why === null) {
            $options = PlanChanges::options($plan, $there);
            if (preg_match('/^(\d+)-(monthly|yearly)$/', (string) $_GET['change'], $m) === 1) {
                $chosen = PlanChanges::terms($plan, $there, (int) $m[1], $m[2]);
                $picked = [(int) $m[1], $m[2]];
            }
        }
    }
}

// A paused plan behind the one shown may still be charged by its provider
$hiddenPaused = $plan === null ? null : Database::fetchOne(
    "SELECT t.tierName, s.paymentMethod FROM tblSubscriptions s JOIN tblSubscriptionTiers t ON t.tierID = s.tierID
      WHERE s.userID = ? AND s.subscriptionID <> ? AND s.subscriptionStatus = 'paused' AND s.providerStoppedAt IS NULL
        AND s.paymentProviderSubscriptionID <> '' AND s.paymentMethod IN ('paypal', 'stripe') LIMIT 1",
    [$userID, (int) $plan['subscriptionID']], 'ii');

// Plans the customer may still withdraw from, ended ones included
$withdrawable = Withdrawals::open($userID);

$history = PaymentManager::getPaymentHistory($userID, 25);
// The invoice each payment has, to link to
$invoices = array_column(Database::fetchAll(
    "SELECT paymentID, MAX(invoiceID) AS invoiceID FROM tblInvoices
      WHERE userID = ? AND status NOT IN ('void', 'cancelled') AND invoiceType <> 'credit_note' GROUP BY paymentID",
    [$userID], 'i'), 'invoiceID', 'paymentID');
$credits = [];
foreach (Database::fetchAll("SELECT paymentID, invoiceID, invoiceNumber FROM tblInvoices
      WHERE userID = ? AND status <> 'void' AND invoiceType = 'credit_note' ORDER BY invoiceID", [$userID], 'i') as $note) {
    $credits[$note['paymentID']][] = $note;
}

require_once SIGNULA_ROOT . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'billing' . DIRECTORY_SEPARATOR . 'Entitlements.php';

include SIGNULA_ROOT . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'layout' . DIRECTORY_SEPARATOR . 'header.php';

// One small form per button, so each works without JavaScript
$button = static function (string $action, string $label, string $class, array $extra = []) use (&$plan, $csrfToken, $self, $e): void {
    ?>
    <form method="post" action="<?php echo $self; ?>" class="d-inline-block me-2 mb-2">
        <input type="hidden" name="csrf_token" value="<?php echo $e($csrfToken); ?>">
        <input type="hidden" name="action" value="<?php echo $e($action); ?>">
        <input type="hidden" name="subscriptionID" value="<?php echo (int) $plan['subscriptionID']; ?>">
        <?php foreach ($extra as $field => $value): ?>
            <input type="hidden" name="<?php echo $e($field); ?>" value="<?php echo $e($value); ?>">
        <?php endforeach; ?>
        <button type="submit" class="btn <?php echo $e($class); ?>"><?php echo $e($label); ?></button>
    </form>
    <?php
};
?>

<div class="container mt-5">
    <div class="row">
        <div class="col-md-3 mb-4">
            <?php include SIGNULA_ROOT . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'layout' . DIRECTORY_SEPARATOR . 'settings-sidebar.php'; ?>
        </div>

        <div class="col-md-9">
            <div class="card shadow mb-4">
                <div class="card-body p-4">
                    <h1 class="h3 mb-4">Billing</h1>

                    <?php if ($result !== null): ?>
                        <div class="alert alert-<?php echo $result['success'] ? 'success' : 'warning'; ?>" role="alert">
                            <?php echo $e($result['message']); ?>
                        </div>
                    <?php endif; ?>

                    <?php foreach ($withdrawable as $right): ?>
                        <div class="border rounded p-3 mb-3">
                            <p class="mb-2">You can withdraw from your <?php echo $e($right['plan']['tierName']); ?> contract until
                                <?php echo $e(SubscriptionBilling::day($right['window']['lastDay'])); ?> and be refunded. Withdrawing
                                ends the plan now and gives the money back; cancelling keeps the plan until the end of the time
                                paid for, with nothing returned.</p>
                            <a class="btn btn-outline-danger" href="/settings/withdraw?plan=<?php echo (int) $right['plan']['subscriptionID']; ?>">Withdraw from contract here</a>
                        </div>
                    <?php endforeach; ?>

                    <?php if ($plan === null): ?>
                        <p>You do not have a paid plan. <a href="/pricing">See the plans</a>.</p>
                    <?php else: ?>
                        <dl class="row">
                            <dt class="col-sm-4">Plan</dt>
                            <dd class="col-sm-8"><?php echo $e($planName); ?></dd>
                            <dt class="col-sm-4">Price</dt>
                            <dd class="col-sm-8"><?php echo $free ? 'Free' : $e($price . ' every ' . $every); ?></dd>
                            <dt class="col-sm-4">Status</dt>
                            <dd class="col-sm-8"><?php echo $e($status); ?></dd>
                        </dl>

                        <?php if ($hiddenPaused !== null): ?>
                            <div class="alert alert-warning">You also have a paused <?php echo $e($hiddenPaused['tierName']); ?>
                                plan. <?php echo $e(SubscriptionBilling::providerName((string) $hiddenPaused['paymentMethod'])); ?> has
                                not been told to stop it, so it may still take payments. Please
                                <?php echo CheckoutTerms::supportLink(); ?>.</div>
                        <?php endif; ?>

                        <?php if ($free && $running): ?>
                            <p>A free plan: nothing is charged.</p>
                        <?php elseif ($paused && !$stopped): ?>
                            <p><strong>This plan is paused.</strong> <?php echo $e($name); ?> has not been told to stop, so it
                                may still take payments. Cancel the subscription to stop them<?php echo $deleting ? '' : '; you can then buy again'; ?>.</p>
                        <?php elseif ($paused): ?>
                            <p><strong>Cancelled.</strong> <?php echo $e($name); ?> will take nothing more.
                                <?php if (!$deleting): ?><a href="/pricing">You can buy again</a>.<?php endif; ?></p>
                        <?php elseif (!$running): ?>
                            <p>This plan has ended.<?php if (!$deleting): ?> <a href="/pricing">You can buy again</a>.<?php endif; ?></p>
                        <?php elseif ($renews): ?>
                            <p><strong>Renews automatically.</strong>
                                <?php if ($next >= gmdate('Y-m-d')): ?>
                                    The next payment<?php echo $provider === null ? '' : ' with ' . $e($name); ?> is about
                                    <?php echo $e(SubscriptionBilling::day($next)); ?>.
                                <?php else: ?>
                                    A payment is due and we have not had it.
                                <?php endif; ?></p>
                        <?php elseif ($stopped): ?>
                            <p><strong>Cancelled.</strong> <?php echo $e($name); ?> will take nothing more. Your plan stays on until
                                <?php echo $e($untilWords); ?>.<?php echo $deleting ? '' : ' You can buy again after that.'; ?></p>
                        <?php elseif ($provider !== null && $overdue): ?>
                            <p><strong>Does not renew at present.</strong> Your paid time ended on <?php echo $e($untilWords); ?>.</p>
                        <?php elseif ($provider !== null): ?>
                            <p><strong>Does not renew at present.</strong> Your plan stays on until <?php echo $e($untilWords); ?>.</p>
                        <?php elseif ((int) $plan['autoRenew'] === 1): ?>
                            <p>No automatic payment is set up for this plan. Please <?php echo CheckoutTerms::supportLink(); ?>.</p>
                        <?php else: ?>
                            <p><strong>Does not renew.</strong> This plan was paid for once and stays on until
                                <?php echo $e($untilWords); ?>. It cannot be switched to renew without a new agreement<?php echo $deleting ? '' : ': you can buy again when it ends'; ?>.</p>
                        <?php endif; ?>

                        <?php if ($running && $provider !== null && !$stopped && $view === null): ?>
                            <div class="alert alert-info">We could not ask <?php echo $e($name); ?> just now, so this shows what
                                we last recorded.</div>
                        <?php endif; ?>

                        <?php if ($deleting): ?>
                            <div class="alert alert-info">Your account is due to be deleted, so renewal cannot be turned on and you
                                cannot buy a plan. To do either, cancel the deletion request in
                                <a href="/settings/privacy">Privacy settings</a> first.</div>
                        <?php endif; ?>

                        <?php if ($asked !== null): ?>
                            <div class="alert alert-danger" role="alert">We are stopping automatic renewal, but <?php echo $e($name); ?>
                                has not confirmed it, so a payment may still be taken. We keep trying. Please
                                <?php echo CheckoutTerms::supportLink(); ?>.</div>
                        <?php endif; ?>

                        <?php
                        // A stop that was confirmed leaves nothing to warn about
                        if (!$running && !$paused && $provider !== null && !$stopped
                            && ($plan['providerStopAsked'] !== null || (int) $plan['providerStopAttempts'] > 0
                                || $plan['cancellationReason'] !== SubscriptionRenewals::STOPPED_REASON)): ?>
                            <div class="alert alert-warning">We have not yet had confirmation from <?php echo $e($name); ?> that
                                it will take no more payments. We keep asking. If you are charged, please
                                <?php echo CheckoutTerms::supportLink(); ?>.</div>
                        <?php endif; ?>

                        <?php if ($change !== null):
                            $now = PlanChanges::priceWords($view['price'] ?? $change['fromPrice'], (string) $change['currency'], (string) $change['fromCycle']);
                            $then = PlanChanges::priceWords($change['price'], (string) $change['currency'], (string) $change['toCycle']);
                            $passed = $change['effectiveAt'] <= gmdate('Y-m-d H:i:s'); ?>
                            <div class="border rounded p-3 mb-3">
                                <?php if ($passed && $overdue): ?>
                                    <p class="mb-2"><strong>The first payment for <?php echo $e($change['toName']); ?> has not been
                                        made.</strong> <?php echo $e($change['fromName']); ?> stays on for up to
                                        <?php echo SubscriptionRenewals::GRACE_DAYS; ?> days after
                                        <?php echo $e(PlanChanges::day($change)); ?> and then ends.</p>
                                <?php elseif ($passed && $change['problem'] !== null): ?>
                                    <p class="mb-2">A payment for the change to <?php echo $e($change['toName']); ?> arrived
                                        that did not match what was expected, so the plan recorded here has not changed.
                                        Please <?php echo CheckoutTerms::supportLink(); ?>.</p>
                                <?php elseif ($passed): ?>
                                    <p class="mb-2">The change to <?php echo $e($change['toName']); ?> (<?php echo $e($then); ?>)
                                        is taking effect. It was due on <?php echo $e(PlanChanges::day($change)); ?> and we
                                        have not had the first payment yet.</p>
                                <?php else: ?>
                                    <p class="mb-2"><?php echo $e($change['fromName'] . ', ' . $now . ', until ' . PlanChanges::day($change)
                                        . '. Then ' . $change['toName'] . ', ' . $then . '.'); ?></p>
                                    <?php if ($change['status'] === 'asked'): ?>
                                        <p class="mb-2">Stripe has not confirmed this change yet, so we cannot tell whether it
                                            was made. We will check, and e-mail you either way.</p>
                                    <?php endif; ?>
                                    <?php $button('keep', 'Keep ' . $change['fromName'] . ', ' . $change['fromCycle'], 'btn-outline-primary'); ?>
                                <?php endif; ?>
                            </div>
                        <?php elseif ($failed !== null): ?>
                            <div class="alert alert-warning">The change to <?php echo $e($failed['toName']); ?> was not made. Your
                                plan and what you pay for it are as shown above.</div>
                        <?php endif; ?>

                        <?php if ($choosing): ?>
                            <div class="border rounded p-3 mb-3">
                                <h2 class="h5">Change plan</h2>
                                <?php if ($why !== null): ?>
                                    <p><?php echo $e($why); ?></p>
                                <?php elseif ($chosen !== null): ?>
                                    <?php foreach ($chosen['lines'] as $line): ?>
                                        <p class="small mb-1"><?php echo $e($line); ?></p>
                                    <?php endforeach; ?>
                                    <?php $button('change', $chosen['button'], 'btn-primary',
                                        ['tier' => $picked[0], 'cycle' => $picked[1], 'agreed' => $chosen['token']]); ?>
                                <?php elseif ($options === []): ?>
                                    <p>There is no other plan to change to.</p>
                                <?php else: ?>
                                    <p>Your plan changes when the time you have paid for ends. Choose one to see what it means:</p>
                                    <ul>
                                        <?php foreach ($options as $option): ?>
                                            <li><a href="<?php echo $self; ?>?change=<?php echo (int) $option['tier']['tierID'] . '-' . $e($option['cycle']); ?>"><?php
                                                echo $e($option['tier']['tierName'] . ', '
                                                    . PlanChanges::priceWords($option['price'], (string) $option['tier']['currency'], $option['cycle'])); ?></a></li>
                                        <?php endforeach; ?>
                                    </ul>
                                <?php endif; ?>
                                <a href="<?php echo $self; ?>">Leave my plan as it is</a>
                            </div>
                        <?php elseif ($changeable): ?>
                            <p><a href="<?php echo $self; ?>?change=1" class="btn btn-outline-primary">Change plan</a></p>
                        <?php endif; ?>

                        <?php if ($confirming): ?>
                            <div class="alert alert-warning">
                                <p class="mb-2">Cancel your <?php echo $e($plan['tierName']); ?> subscription? Nothing more will be
                                    taken<?php if ($paused): ?>.<?php elseif ($overdue): ?>, and the plan ends now, because your
                                    paid time ended on <?php echo $e($untilWords); ?>.<?php else: ?>, and your plan stays on until
                                    <?php echo $e($untilWords); ?>.<?php endif; ?> A cancelled subscription
                                    cannot be started again: you would have to buy again.</p>
                                <?php foreach (Entitlements::afterwards($userID, (int) $plan['tierID']) as $line): ?>
                                    <p class="mb-2"><?php echo $e($line); ?></p>
                                <?php endforeach; ?>
                                <?php $button('cancel', 'Yes, cancel my subscription', 'btn-danger'); ?>
                                <a href="<?php echo $self; ?>" class="btn btn-outline-secondary mb-2">Keep it</a>
                            </div>
                        <?php elseif ($stoppable): ?>
                            <?php if ($overdue): ?>
                                <div class="alert alert-warning">Your paid time ended on <?php echo $e($untilWords); ?>. A plan
                                    that renews stays on for up to <?php echo SubscriptionRenewals::GRACE_DAYS; ?> days after that.
                                    Stopping payments now ends it at once.</div>
                            <?php elseif ($view !== null && $view['collecting']): ?>
                                <div class="alert alert-warning"><?php echo $e($name); ?> is still collecting a payment, so turning
                                    renewal off cancels the subscription for good.</div>
                            <?php endif; ?>
                            <?php if ($terms !== null): ?>
                                <div class="border rounded p-3 mb-3">
                                    <?php foreach ($terms['lines'] as $line): ?>
                                        <p class="small mb-1"><?php echo $e($line); ?></p>
                                    <?php endforeach; ?>
                                    <?php $button('on', $terms['button'], 'btn-primary', ['agreed' => $terms['token']]); ?>
                                </div>
                            <?php endif; ?>
                            <?php if (!$paused && ($renews || $asked !== null)): ?>
                                <?php $button('off', 'Turn automatic renewal off', 'btn-outline-primary'); ?>
                            <?php endif; ?>
                            <a href="<?php echo $self; ?>?confirm=cancel" class="btn btn-outline-danger mb-2">Cancel subscription</a>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>
            </div>

            <?php $usage = Entitlements::usage($userID); ?>
            <?php if ($usage !== []): ?>
                <div class="card shadow mb-4">
                    <div class="card-body p-4">
                        <h2 class="h5">What you are using</h2>
                        <?php foreach ($usage as $line): ?>
                            <p class="mb-1"><?php echo $e($line); ?></p>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endif; ?>

            <?php if ($history !== []): ?>
                <div class="card shadow">
                    <div class="card-body p-4">
                        <h2 class="h5">Payments</h2>
                        <div class="table-responsive">
                            <table class="table table-sm">
                                <thead>
                                    <tr><th>Date</th><th>For</th><th>Amount</th><th>Status</th><th>Invoice</th></tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($history as $payment): ?>
                                        <tr>
                                            <td><?php echo $e(SubscriptionBilling::day(substr((string) ($payment['paidAt'] ?? $payment['createdAt']), 0, 10))); ?></td>
                                            <td><?php echo $e($payment['description']); ?></td>
                                            <td>
                                                <?php echo $e(CheckoutTerms::money($payment['amount'], (string) $payment['currency'])); ?>
                                                <?php if ((float) $payment['taxAmount'] > 0): ?>
                                                    <div class="small text-muted">includes <?php echo $e(CheckoutTerms::money($payment['taxAmount'], (string) $payment['currency'])); ?> VAT</div>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <?php echo $e(ucfirst(str_replace('_', ' ', (string) $payment['status']))); ?>
                                                <?php if ((float) ($payment['refundAmount'] ?? 0) > 0): ?>
                                                    <div class="small text-muted"><?php echo $e(CheckoutTerms::money($payment['refundAmount'], (string) $payment['currency'])); ?> refunded</div>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <?php if (isset($invoices[$payment['paymentID']])): ?>
                                                    <a href="/invoices/view/?id=<?php echo (int) $invoices[$payment['paymentID']]; ?>"><?php echo $e($payment['invoiceNumber']); ?></a>
                                                <?php else: ?>
                                                    <?php echo $e($payment['invoiceNumber']); ?>
                                                <?php endif; ?>
                                                <?php foreach ($credits[$payment['paymentID']] ?? [] as $note): ?>
                                                    <div class="small"><a href="/invoices/view/?id=<?php echo (int) $note['invoiceID']; ?>">Credit note <?php echo $e($note['invoiceNumber']); ?></a></div>
                                                <?php endforeach; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php
include SIGNULA_ROOT . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'layout' . DIRECTORY_SEPARATOR . 'footer.php';
?>
