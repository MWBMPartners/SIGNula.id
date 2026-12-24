<?php
/**
 * ============================================================================
 * 🚨 SIGNula - Admin help: emergency access
 * ============================================================================
 *
 * Explains emergency recovery and warns when it is likely to be needed, or when
 * a recovery file is lying on the server. Global administrators only.
 *
 * URL: /admin/emergency-access
 *
 * Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
 *
 * @package    SIGNula
 * @subpackage Admin
 * ============================================================================
 */

require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '_config' . DIRECTORY_SEPARATOR . 'config.php';

header('Cache-Control: no-store');

Auth::requireAuth('/admin/emergency-access');
$admin = Database::fetchOne(
    "SELECT 1 AS ok FROM tblUsers WHERE userID = ? AND isSuperAdmin = 1 AND accountStatus = 'active'",
    [(int) Auth::getCurrentUserID()],
    'i'
);
if ($admin === null) {
    http_response_code(403);
    die('Access denied: only a SIGNula global administrator can see this page.');
}
$count = (int) Database::fetchOne(
    "SELECT COUNT(*) AS c FROM tblUsers WHERE isSuperAdmin = 1 AND accountStatus = 'active' AND deletedAt IS NULL"
)['c'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title>Emergency access | SIGNula Admin</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet"
          integrity="sha384-T3c6CoIi6uLrA9TneNEoa7RxnatzjcDSCmG1MXxSR1GAsXEV/Dwwykc2MPK8M2HN" crossorigin="anonymous">
</head>
<body class="bg-light">
<main class="container py-4" style="max-width: 46rem">
    <p><a href="/admin/">&larr; Admin</a></p>
    <h1>Emergency access</h1>

    <?php if (BreakGlassRecovery::filePresent()): ?>
        <div class="alert alert-danger">A recovery file is on the server
            (<code>web/_private/break-glass.txt</code>). Delete it unless someone is recovering an account right now.</div>
    <?php endif; ?>
    <?php if ($count < 2): ?>
        <div class="alert alert-warning">There is only one active global administrator. Add a second one.</div>
    <?php endif; ?>

    <h2 class="h5">Avoid needing it</h2>
    <p><strong>Keep at least two global administrators, each with passkeys and recovery codes</strong>
       (stored somewhere safe, away from the computer).</p>

    <h2 class="h5">If you are locked out</h2>
    <ol>
        <li>Wait if it is only the temporary lock after wrong passwords, or ask another global administrator.</li>
        <li>Otherwise open <a href="/recover">/recover</a> and follow the two steps there. You need to be able to
            add a file on the server.</li>
        <li>The account gets a new password and <strong>loses its second factors, passkeys and linked
            sign-ins</strong>; it is signed out everywhere. Sign in and set them up again.</li>
    </ol>
    <p>It only works for an account that is already an active global administrator. A suspended or deleted account
       stays that way. Organisation administrators have no emergency route. Every use, and every refused attempt
       while a file is present, is logged and emailed to the global administrators (refusals at most once every
       15 minutes).</p>
</main>
</body>
</html>
