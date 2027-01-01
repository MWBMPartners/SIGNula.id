<?php
/**
 * ============================================================================
 * 🧰 SIGNula - Is billing set up? (#220, step 10)
 * ============================================================================
 *
 * A list of what is missing before paid plans can be sold, and what only a
 * person can confirm. No key or secret is shown. Stripe and PayPal are asked
 * about their webhooks only when the button is pressed. The block on real
 * payments is switched here and nowhere else.
 *
 * Who may use it: an active SIGNula global administrator
 * (tblUsers.isSuperAdmin), as for the VAT page. Works without JavaScript.
 *
 * URL: /admin/payments/setup
 *
 * Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
 *
 * @package    SIGNula
 * @subpackage Admin
 * ============================================================================
 */

require_once dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . '_config' . DIRECTORY_SEPARATOR . 'config.php';
require_once dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'payments' . DIRECTORY_SEPARATOR . 'BillingSetup.php';

header('Cache-Control: no-store');

$e = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');

Auth::requireAuth('/admin/payments/setup');
$userID = (int) Auth::getCurrentUserID();
if (Database::fetchOne("SELECT 1 AS ok FROM tblUsers WHERE userID = ? AND isSuperAdmin = 1 AND accountStatus = 'active'",
    [$userID], 'i') === null) {
    http_response_code(403);
    die('Access denied: only a SIGNula global administrator can see the billing setup.');
}

$asked = [];
$refused = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : '';
    $action = $_POST['action'] ?? '';
    if (!SecurityUtils::verifyCSRFToken($token)) {
        $refused = 'Invalid or expired security token. Nothing was done. Please try again.';
    } elseif ($action === 'ask') {
        $asked = BillingSetup::ask();
    } elseif ($action === 'allow' || $action === 'block') {
        $why = BillingSetup::allowRealPayments(Database::getConnection(), $action === 'allow', $userID, $asked);
        $refused = $why === '' ? '' : 'Real payments are still blocked. ' . $why;
    }
}
$list = BillingSetup::items(Database::getConnection());
$guard = BillingMode::guardOn();
$items = array_merge($asked, $list);
$whyNot = $guard ? BillingSetup::whyNotAllow($items) : '';
$states = array_count_values(array_column($items, 'state'));
$fix = $states[ReadinessChecks::BLOCKER] ?? 0;
$check = $states[ReadinessChecks::CHECK] ?? 0;
$labels = [
    ReadinessChecks::OK => ['bg-success', 'OK'],
    ReadinessChecks::BLOCKER => ['bg-danger', 'Must be fixed'],
    ReadinessChecks::CHECK => ['bg-warning text-dark', 'Check yourself'],
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title>Billing setup | SIGNula Admin</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet"
          integrity="sha384-T3c6CoIi6uLrA9TneNEoa7RxnatzjcDSCmG1MXxSR1GAsXEV/Dwwykc2MPK8M2HN" crossorigin="anonymous">
</head>
<body class="bg-light">
<main class="container py-4">
    <p><a href="/admin/payments/">&larr; Payments</a></p>
    <h1>Billing setup</h1>

    <div class="alert alert-<?php echo $fix > 0 ? 'danger' : 'warning'; ?>" role="status">
        <strong><?php echo $e($fix > 0
            ? 'Not ready: ' . $fix . ($fix === 1 ? ' thing' : ' things') . ' must be fixed.'
            : 'Nothing the site can detect is missing; ' . $check . ($check === 1 ? ' thing' : ' things') . ' only you can confirm.'); ?></strong>
    </div>

    <?php if ($refused !== ''): ?>
        <div class="alert alert-danger" role="alert"><?php echo $e($refused); ?></div>
    <?php endif; ?>
    <form method="POST" action="/admin/payments/setup" class="card card-body mb-3">
        <input type="hidden" name="csrf_token" value="<?php echo $e(SecurityUtils::generateCSRFToken()); ?>">
        <h2 class="h5">Real payments are <?php echo $guard ? 'blocked' : 'allowed'; ?></h2>
        <?php if (!$guard): ?>
            <p class="mb-2">Blocking them refuses new purchases. Plans already sold still renew at Stripe or PayPal, and
                refunds cannot be sent from here while the block is on.</p>
            <div><button class="btn btn-outline-danger" type="submit" name="action" value="block">Block real payments</button></div>
        <?php elseif ($whyNot === ''): ?>
            <p class="mb-2">Nothing in this list must be fixed. Pressing the button also asks Stripe and PayPal about
                their webhooks. Read the "Check yourself" items first: the site cannot see them, and a live message
                from Stripe or PayPal cannot arrive before the first sale.</p>
            <div><button class="btn btn-danger" type="submit" name="action" value="allow">Allow real payments</button></div>
        <?php else: ?>
            <p class="mb-0">They cannot be allowed yet. <?php echo $e($whyNot); ?></p>
        <?php endif; ?>
    </form>
    <form method="POST" action="/admin/payments/setup" class="mb-3">
        <input type="hidden" name="csrf_token" value="<?php echo $e(SecurityUtils::generateCSRFToken()); ?>">
        <button class="btn btn-outline-primary" type="submit" name="action" value="ask">Ask Stripe and PayPal now</button>
        <?php if ($asked !== []): ?><span class="ms-2">Their answers are at the top of the list.</span><?php endif; ?>
    </form>

    <ul class="list-group">
        <?php foreach ($items as $item): ?>
            <li class="list-group-item">
                <span class="badge <?php echo $labels[$item['state']][0]; ?> me-2"><?php echo $labels[$item['state']][1]; ?></span>
                <strong><?php echo $e($item['title']); ?></strong>
                <div><?php echo $e($item['detail']); ?></div>
            </li>
        <?php endforeach; ?>
    </ul>
</main>
</body>
</html>
