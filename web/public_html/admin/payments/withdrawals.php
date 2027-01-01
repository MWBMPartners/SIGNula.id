<?php
/**
 * ============================================================================
 * ↩️ SIGNula - Withdrawals to deal with (#220 step 9)
 * ============================================================================
 *
 * Lists the withdrawals still needing work, with the date 14 days after each,
 * and records one a customer sent by e-mail or post. SIGNula global
 * administrators only.
 *
 * Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
 *
 * @package SIGNula
 * ============================================================================
 */

require_once dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . '_config' . DIRECTORY_SEPARATOR . 'config.php';
require_once SIGNULA_ROOT . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'payments'
    . DIRECTORY_SEPARATOR . 'Withdrawals.php';

$posted = static fn (string $key): string => is_string($_POST[$key] ?? null) ? trim($_POST[$key]) : '';
$asked = static fn (string $key): string => is_string($_GET[$key] ?? null) ? trim($_GET[$key]) : '';
$e = static fn (?string $text): string => htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');

Auth::requireAuth('/admin/payments/withdrawals');
$userID = (int) Auth::getCurrentUserID();
if (Database::fetchOne("SELECT 1 AS ok FROM tblUsers WHERE userID = ? AND isSuperAdmin = 1 AND accountStatus = 'active'",
    [$userID], 'i') === null) {
    http_response_code(403);
    die('Access denied: only a SIGNula global administrator can deal with withdrawals.');
}

$message = null; // [type, text]
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!SecurityUtils::verifyCSRFToken($posted('csrf_token'))) {
        $message = ['danger', 'Invalid or expired security token. Nothing was changed.'];
    } elseif ($posted('action') === 'dealt') {
        Database::query("UPDATE tblWithdrawals SET refundState = 'done', finishedAt = NOW()
                          WHERE withdrawalID = ? AND refundState = 'manual'", [(int) $posted('withdrawalID')], 'i');
        ActivityLogger::log($userID, 'withdrawal_marked_refunded', 'admin', 'warning',
            'Marked withdrawal ' . (int) $posted('withdrawalID') . ' as refunded by hand');
        $message = ['success', 'Marked as refunded.'];
    } elseif ($posted('action') === 'record') {
        // The day it reached us decides whether it was in time
        $day = $posted('received');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) || $day > gmdate('Y-m-d')) {
            $message = ['danger', 'Enter the day it was received, not in the future.'];
        } else {
            $done = Withdrawals::confirm((int) $posted('customer'), (int) $posted('plan'), $posted('name'),
                $posted('email'), $userID, $day . ' 12:00:00');
            $message = [$done['success'] ? 'success' : 'danger', $done['message']];
        }
    }
}

$rows = Database::fetchAll("SELECT w.*, u.email AS account FROM tblWithdrawals w LEFT JOIN tblUsers u ON u.userID = w.userID
      WHERE w.refundState IN ('pending', 'manual') ORDER BY w.receivedAt");
$find = $asked('email');
$on = preg_match('/^\d{4}-\d{2}-\d{2}$/', $asked('received')) ? $asked('received') : gmdate('Y-m-d');
$customer = $find === '' ? null
    : Database::fetchOne('SELECT userID, email, displayName FROM tblUsers WHERE email = ?', [$find], 's');
$csrfToken = SecurityUtils::generateCSRFToken();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title>Withdrawals | SIGNula Admin</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet"
          integrity="sha384-T3c6CoIi6uLrA9TneNEoa7RxnatzjcDSCmG1MXxSR1GAsXEV/Dwwykc2MPK8M2HN" crossorigin="anonymous">
</head>
<body class="bg-light">
<main class="container py-4">
    <p><a href="/admin/payments/">&larr; Payments</a></p>
    <h1>Withdrawals</h1>
    <?php if ($message !== null): ?>
        <div class="alert alert-<?php echo $e($message[0]); ?>" role="alert"><?php echo $e($message[1]); ?></div>
    <?php endif; ?>

    <h2 class="h4">Still to finish</h2>
    <p>"By hand" means the money must be sent back where it was paid. "Refund by" is 14 days after we received it.</p>
    <?php if ($rows === []): ?><p>None.</p><?php else: ?>
    <div class="table-responsive"><table class="table table-sm bg-white">
        <tr><th>Reference</th><th>Customer</th><th>Received (UTC)</th><th>Refund by</th><th>State</th><th></th></tr>
        <?php foreach ($rows as $row): ?>
            <tr>
                <td><?php echo $e($row['reference']); ?></td>
                <td><?php echo $e($row['account']); ?></td>
                <td><?php echo $e($row['receivedAt']); ?></td>
                <td><?php echo $e(gmdate('Y-m-d', strtotime($row['receivedAt'] . ' UTC') + Withdrawals::DAYS_PROMISED * 86400)); ?></td>
                <td><?php echo $row['refundState'] === 'manual' ? 'By hand: ' . $e($row['note']) : 'Being refunded, or waiting for the payment to reach us'; ?></td>
                <td><?php if ($row['refundState'] === 'manual'): ?>
                    <form method="post" action="/admin/payments/withdrawals">
                        <input type="hidden" name="csrf_token" value="<?php echo $e($csrfToken); ?>">
                        <input type="hidden" name="action" value="dealt">
                        <input type="hidden" name="withdrawalID" value="<?php echo (int) $row['withdrawalID']; ?>">
                        <button class="btn btn-sm btn-outline-primary">I have refunded it</button>
                    </form>
                <?php endif; ?></td>
            </tr>
        <?php endforeach; ?>
    </table></div>
    <?php endif; ?>

    <h2 class="h4 mt-4">Record one sent by e-mail or post</h2>
    <form method="get" action="/admin/payments/withdrawals" class="row g-2 mb-3">
        <div class="col-md-5"><label class="form-label" for="email">Customer's account e-mail</label>
            <input class="form-control" type="email" id="email" name="email" value="<?php echo $e($find); ?>" required></div>
        <div class="col-md-3"><label class="form-label" for="received">Day received</label>
            <input class="form-control" type="date" id="received" name="received" value="<?php echo $e($on); ?>" required></div>
        <div class="col-md-2 align-self-end"><button class="btn btn-primary">Find</button></div>
    </form>
    <?php if ($find !== ''): ?>
        <?php $open = $customer === null ? [] : Withdrawals::open((int) $customer['userID'], $on); ?>
        <?php if ($open === []): ?><p>No contract could be withdrawn from on that day.</p><?php endif; ?>
        <?php foreach ($open as $one): ?>
            <form method="post" action="/admin/payments/withdrawals" class="mb-2">
                <input type="hidden" name="csrf_token" value="<?php echo $e($csrfToken); ?>">
                <input type="hidden" name="action" value="record">
                <input type="hidden" name="customer" value="<?php echo (int) $customer['userID']; ?>">
                <input type="hidden" name="plan" value="<?php echo (int) $one['plan']['subscriptionID']; ?>">
                <input type="hidden" name="name" value="<?php echo $e($customer['displayName']); ?>">
                <input type="hidden" name="email" value="<?php echo $e($customer['email']); ?>">
                <input type="hidden" name="received" value="<?php echo $e($on); ?>">
                <button class="btn btn-outline-danger">Record withdrawal: <?php echo $e($one['plan']['tierName']); ?>,
                    bought <?php echo $e(substr((string) $one['plan']['createdAt'], 0, 10)); ?></button>
            </form>
        <?php endforeach; ?>
    <?php endif; ?>
</main>
</body>
</html>
