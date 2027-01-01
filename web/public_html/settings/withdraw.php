<?php
/**
 * ============================================================================
 * ↩️ SIGNula - Withdraw from contract (#220 step 9)
 * ============================================================================
 *
 * The second step: what is being withdrawn from, and "Confirm withdrawal". No
 * reason is asked for and nothing is offered to stay. It needs a signed-in
 * session only, and no JavaScript. A person only ever reaches their own plans.
 *
 * Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
 *
 * @package SIGNula
 * ============================================================================
 */

require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '_config' . DIRECTORY_SEPARATOR . 'config.php';

requireLogin();

require_once SIGNULA_ROOT . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'payments'
    . DIRECTORY_SEPARATOR . 'Withdrawals.php';

$pageTitle = 'Withdraw from contract';
$userID = (int) $_SESSION['userID'];
$self = '/settings/withdraw';
$posted = static fn (string $key): string => is_string($_POST[$key] ?? null) ? $_POST[$key] : '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $result = SecurityUtils::verifyCSRFToken($posted('csrf_token'))
        ? Withdrawals::confirm($userID, (int) $posted('plan'), $posted('name'), $posted('email'))
        : ['success' => false, 'message' => 'This page had expired, so nothing was changed. Please try again.'];
    $_SESSION['billing_result'] = $result;
    // Success is shown on the Billing page; anything else here, to try again
    redirect($result['success'] ? '/settings/billing' : $self . '?plan=' . (int) $posted('plan'));
}

$result = $_SESSION['billing_result'] ?? null;
unset($_SESSION['billing_result']);

$asked = is_string($_GET['plan'] ?? null) ? (int) $_GET['plan'] : 0;
$open = Withdrawals::open($userID);
$right = null;
foreach ($open as $one) {
    if ((int) $one['plan']['subscriptionID'] === $asked || ($asked === 0 && count($open) === 1)) {
        $right = $one;
    }
}
$user = Database::fetchOne('SELECT email, displayName, firstName, lastName FROM tblUsers WHERE userID = ?', [$userID], 'i');
$e = static fn (?string $text): string => htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
$csrfToken = SecurityUtils::generateCSRFToken();

include SIGNULA_ROOT . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'layout' . DIRECTORY_SEPARATOR . 'header.php';
?>

<div class="container mt-5">
    <div class="row">
        <div class="col-md-3 mb-4">
            <?php include SIGNULA_ROOT . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'layout' . DIRECTORY_SEPARATOR . 'settings-sidebar.php'; ?>
        </div>
        <div class="col-md-9">
            <div class="card shadow mb-4">
                <div class="card-body p-4">
                    <h1 class="h3 mb-4">Withdraw from contract</h1>

                    <?php if ($result !== null): ?>
                        <div class="alert alert-<?php echo $result['success'] ? 'success' : 'warning'; ?>" role="alert"><?php echo $e($result['message']); ?></div>
                    <?php endif; ?>

                    <?php if ($right !== null):
                        $plan = $right['plan'];
                        $back = Withdrawals::amountWords(Withdrawals::covered((int) $plan['subscriptionID'], $right['window'])); ?>
                        <dl class="row">
                            <dt class="col-sm-4">Plan</dt>
                            <dd class="col-sm-8"><?php echo $e($plan['tierName']); ?></dd>
                            <dt class="col-sm-4">Bought on</dt>
                            <dd class="col-sm-8"><?php echo $e(SubscriptionBilling::day(substr((string) $plan['createdAt'], 0, 10))); ?></dd>
                            <dt class="col-sm-4">Refund</dt>
                            <dd class="col-sm-8"><?php echo $back !== ''
                                ? $e($back . ', within ' . Withdrawals::DAYS_PROMISED . ' days, to the way you paid.')
                                : (Withdrawals::awaiting((int) $plan['subscriptionID'], $right['window'])
                                    ? 'Any payment taken for this plan, in full, within ' . Withdrawals::DAYS_PROMISED . ' days.'
                                    : 'Nothing has been paid that is not already refunded.'); ?></dd>
                        </dl>
                        <p>The plan ends as soon as you confirm, and nothing more is taken.<?php if ($right['window']['changed']): ?>
                            This ends the whole plan: you do not go back to the plan you had before the change.<?php endif; ?></p>
                        <form method="post" action="<?php echo $self; ?>">
                            <input type="hidden" name="csrf_token" value="<?php echo $e($csrfToken); ?>">
                            <input type="hidden" name="plan" value="<?php echo (int) $plan['subscriptionID']; ?>">
                            <div class="mb-3">
                                <label class="form-label" for="name">Your name</label>
                                <input class="form-control" type="text" id="name" name="name" maxlength="255" required
                                       value="<?php echo $e(trim($user['firstName'] . ' ' . $user['lastName']) ?: $user['displayName']); ?>">
                            </div>
                            <div class="mb-3">
                                <label class="form-label" for="email">E-mail address for the receipt</label>
                                <input class="form-control" type="email" id="email" name="email" maxlength="255" required
                                       value="<?php echo $e($user['email']); ?>">
                            </div>
                            <button type="submit" class="btn btn-danger">Confirm withdrawal</button>
                            <a class="btn btn-outline-secondary" href="/settings/billing">Back to Billing</a>
                        </form>
                    <?php elseif ($open !== []): ?>
                        <p>Choose the contract to withdraw from:</p>
                        <?php foreach ($open as $one): ?>
                            <p><a href="<?php echo $self; ?>?plan=<?php echo (int) $one['plan']['subscriptionID']; ?>"><?php
                                echo $e($one['plan']['tierName'] . ', bought on '
                                    . SubscriptionBilling::day(substr((string) $one['plan']['createdAt'], 0, 10))); ?></a></p>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <p>There is nothing you can withdraw from online just now. To stop future payments, use the
                            <a href="/settings/billing">Billing page</a>. If you think this is wrong, write to
                            <?php echo $e(CheckoutTerms::seller()['email']); ?>.</p>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</div>

<?php
include SIGNULA_ROOT . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'layout' . DIRECTORY_SEPARATOR . 'footer.php';
