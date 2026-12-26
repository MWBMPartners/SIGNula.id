<?php
/**
 * ============================================================================
 * 🎂 SIGNula - Turn the age rule on or off (#170)
 * ============================================================================
 *
 * Who may use it: an active SIGNula global administrator
 * (tblUsers.isSuperAdmin). Every change is a POST with a CSRF token, and is
 * logged. Shows what the server can check before the rule is turned on.
 *
 * Plain forms; works without JavaScript.
 *
 * URL: /admin/age-rule
 *
 * Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
 *
 * @package    SIGNula
 * @subpackage Admin
 * ============================================================================
 */

require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '_config' . DIRECTORY_SEPARATOR . 'config.php';

header('Cache-Control: no-store');

$e = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$postString = static fn (string $key): string => is_string($_POST[$key] ?? null) ? $_POST[$key] : '';

Auth::requireAuth('/admin/age-rule');
$userID = (int) Auth::getCurrentUserID();
$admin = Database::fetchOne(
    "SELECT 1 AS ok FROM tblUsers WHERE userID = ? AND isSuperAdmin = 1 AND accountStatus = 'active'",
    [$userID],
    'i'
);
if ($admin === null) {
    http_response_code(403);
    die('Access denied: only a SIGNula global administrator can turn the age rule on or off.');
}

$conn = Database::getConnection();
$message = null; // [type, text]
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $postString('action');
    try {
        if (!SecurityUtils::verifyCSRFToken($postString('csrf_token'))) {
            $message = ['danger', 'Invalid or expired security token. Nothing was changed. Please try again.'];
        } elseif ($action === 'on') {
            $why = AgeRuleSwitch::turnOn($conn, $userID, $postString('confirmed') === 'yes');
            $message = $why === null ? ['success', 'The age rule is now on.'] : ['danger', $why];
        } elseif ($action === 'off') {
            AgeRuleSwitch::turnOff($userID);
            $message = ['success', 'The age rule is now off.'];
        }
    } catch (\Throwable $ex) {
        error_log('[SIGNula] /admin/age-rule: ' . $ex->getMessage());
        $message = ['danger', 'That did not work. Nothing was changed. See the error log.'];
    }
}

$on = AgeRule::isOn();
$items = AgeRuleSwitch::readiness($conn);
$blocked = in_array(AgeRuleSwitch::BLOCKER, array_column($items, 'state'), true);
$dated = AgeRuleSwitch::datedForDeletion();
$csrfToken = SecurityUtils::generateCSRFToken();
$labels = [
    AgeRuleSwitch::OK => ['success', 'OK'],
    AgeRuleSwitch::BLOCKER => ['danger', 'Must be fixed'],
    AgeRuleSwitch::CHECK => ['warning', 'Check yourself'],
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title>Age rule | SIGNula Admin</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet"
          integrity="sha384-T3c6CoIi6uLrA9TneNEoa7RxnatzjcDSCmG1MXxSR1GAsXEV/Dwwykc2MPK8M2HN" crossorigin="anonymous">
</head>
<body class="bg-light">
<main class="container py-4">
    <p><a href="/admin/">&larr; Admin</a></p>
    <h1>Age rule</h1>

    <?php if ($message !== null): ?>
        <div class="alert alert-<?php echo $e($message[0]); ?>" role="alert"><?php echo $e($message[1]); ?></div>
    <?php endif; ?>

    <p class="lead">The age rule is <strong><?php echo $on ? 'ON' : 'OFF'; ?></strong>.</p>
    <p>When it is on, nobody under <?php echo (int) AgeRule::minimumAge(); ?> can have an account, some countries need
       a parent's approval, and existing accounts are asked their age once (including yours, the next time you open a page).
       The plain checklist is in <code>_docs/setup/AGE_RULE_GO_LIVE.md</code>.</p>

    <h2 class="h4 mt-4">Before turning it on</h2>
    <ul class="list-group mb-4">
        <?php foreach ($items as $item): ?>
            <li class="list-group-item" data-state="<?php echo $e($item['state']); ?>">
                <span class="badge bg-<?php echo $labels[$item['state']][0]; ?> text-<?php echo $item['state'] === AgeRuleSwitch::CHECK ? 'dark' : 'white'; ?> me-2"><?php echo $labels[$item['state']][1]; ?></span>
                <strong><?php echo $e($item['title']); ?></strong>
                <div class="small text-muted"><?php echo $e($item['detail']); ?></div>
            </li>
        <?php endforeach; ?>
    </ul>

    <?php if ($on): ?>
        <h2 class="h4">Turn it off</h2>
        <p>New accounts and existing ones are no longer asked, and nothing is held back for an unanswered or refused age.
           Answers already given are kept. <strong><?php echo $dated; ?></strong> account(s) have a deletion date set by the
           rule: turning it off does <strong>not</strong> cancel those dates.</p>
        <form method="POST" action="/admin/age-rule">
            <input type="hidden" name="csrf_token" value="<?php echo $e($csrfToken); ?>">
            <input type="hidden" name="action" value="off">
            <button class="btn btn-danger" type="submit">Turn the age rule off</button>
        </form>
    <?php else: ?>
        <h2 class="h4">Turn it on</h2>
        <?php if ($blocked): ?>
            <div class="alert alert-danger">It cannot be turned on until the items marked "Must be fixed" are put right.</div>
        <?php endif; ?>
        <form method="POST" action="/admin/age-rule">
            <input type="hidden" name="csrf_token" value="<?php echo $e($csrfToken); ?>">
            <input type="hidden" name="action" value="on">
            <div class="form-check mb-3">
                <input class="form-check-input" type="checkbox" name="confirmed" value="yes" id="confirmed" required>
                <label class="form-check-label" for="confirmed">I have checked every point marked "Check yourself".</label>
            </div>
            <button class="btn btn-primary" type="submit"<?php echo $blocked ? ' disabled' : ''; ?>>Turn the age rule on</button>
        </form>
        <?php if ($dated > 0): ?>
            <p class="small text-muted mt-3"><?php echo $dated; ?> account(s) still have a deletion date set by the rule from before.</p>
        <?php endif; ?>
    <?php endif; ?>
</main>
</body>
</html>
