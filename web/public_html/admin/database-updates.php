<?php
/**
 * ============================================================================
 * 🔄 SIGNula - Database updates
 * ============================================================================
 *
 * After new files are uploaded to an installed copy, this applies the database
 * changes (migrations) that came with them. It is how an installation is
 * upgraded from the web; the installer stays locked.
 *
 * Who may use it: an active SIGNula global administrator
 * (tblUsers.isSuperAdmin). Every change is a POST with a CSRF token. Nothing is
 * accepted from the address bar.
 *
 * One exception, for one situation: sign-in itself reads tblUsers.lockedUntil,
 * so an installation from before migration 058 cannot sign anyone in until it
 * is updated. Only while that column is missing, whoever can put files on the
 * server may instead create _private/database-update-code.txt (32 characters or
 * more, random) and type it into this page. Delete the file afterwards.
 *
 * Plain forms; works without JavaScript.
 *
 * URL: /admin/database-updates
 *
 * Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
 *
 * @package    SIGNula
 * @subpackage Admin
 * ============================================================================
 */

require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '_config' . DIRECTORY_SEPARATOR . 'config.php';
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '_backend' . DIRECTORY_SEPARATOR . 'DatabaseUpdates.php';

header('Cache-Control: no-store');

$conn = Database::getConnection();
$e = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$postString = static fn (string $key): string => is_string($_POST[$key] ?? null) ? $_POST[$key] : '';
$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
$csrfOk = $isPost && SecurityUtils::verifyCSRFToken($postString('csrf_token'));

$signInWorks = (int) $conn->query(
    "SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblUsers' AND COLUMN_NAME = 'lockedUntil'"
)->fetch_row()[0] === 1;

$message = null;      // [type, text]
$appliedBy = null;    // set once the visitor is allowed in

if (!$signInWorks) {
    $codeFile = PRIVATE_DIR . DIRECTORY_SEPARATOR . 'database-update-code.txt';
    $code = is_file($codeFile) ? trim((string) file_get_contents($codeFile)) : '';
    $proof = strlen($code) >= 32 ? hash('sha256', $code) : null;

    if ($proof !== null && $csrfOk && $postString('action') === 'use_code') {
        if (hash_equals($code, trim($postString('update_code')))) {
            session_regenerate_id(true);
            $_SESSION['database_update_proof'] = $proof;
        } else {
            sleep(2);
            $message = ['danger', 'That is not the code in the file.'];
        }
    }
    // Removing or changing the file ends the permission at once
    if ($proof !== null && ($_SESSION['database_update_proof'] ?? '') === $proof) {
        $appliedBy = 'update code';
    }
}

if ($appliedBy === null && $signInWorks) {
    unset($_SESSION['database_update_proof']);
    Auth::requireAuth('/admin/database-updates');
    $userID = (int) Auth::getCurrentUserID();
    $admin = Database::fetchOne(
        "SELECT 1 AS ok FROM tblUsers WHERE userID = ? AND isSuperAdmin = 1 AND accountStatus = 'active'",
        [$userID],
        'i'
    );
    if ($admin === null) {
        http_response_code(403);
        die('Access denied: only a SIGNula global administrator can update the database.');
    }
    $appliedBy = 'user ' . $userID;
}

$report = null;
$pending = [];
if ($appliedBy !== null) {
    $action = $postString('action');
    try {
        if ($isPost && !$csrfOk) {
            $message = ['danger', 'Invalid or expired security token. Please refresh and try again.'];
        } elseif ($isPost && $action === 'run') {
            // A large change must not be cut off half way
            set_time_limit(0);
            ignore_user_abort(true);
            $report = DatabaseUpdates::runPending($conn, $appliedBy);
            error_log('[SIGNula] Database update by ' . $appliedBy . ': ' . count($report['applied']) . ' applied'
                . ($report['failed'] === null ? '' : ', failed at ' . $report['failed']));
        } elseif ($isPost && $action === 'mark') {
            $name = $postString('migration');
            $marked = DatabaseUpdates::markApplied($conn, $name, $appliedBy);
            if ($marked > 0) {
                $message = ['success', $marked . ' file(s), up to ' . $name . ', recorded as already applied.'];
                error_log('[SIGNula] ' . $marked . ' migration(s) up to ' . $name . ' marked as applied by ' . $appliedBy);
            }
        }
        $pending = DatabaseUpdates::pending($conn);
    } catch (RuntimeException $ex) {
        $message = ['danger', $ex->getMessage()];
    }
}

$leftOut = $appliedBy === null ? [] : SqlScript::recordedSkipped($conn);
$csrfToken = SecurityUtils::generateCSRFToken();
$cronFile = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'cron' . DIRECTORY_SEPARATOR . 'maintenance.php';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title>Database updates | SIGNula Admin</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet"
          integrity="sha384-T3c6CoIi6uLrA9TneNEoa7RxnatzjcDSCmG1MXxSR1GAsXEV/Dwwykc2MPK8M2HN" crossorigin="anonymous">
</head>
<body class="bg-light">
<main class="container py-4">
    <p><a href="/admin/">&larr; Admin</a></p>
    <h1>Database updates</h1>

    <?php if ($message !== null): ?>
        <div class="alert alert-<?php echo $e($message[0]); ?>" role="alert"><?php echo $e($message[1]); ?></div>
    <?php endif; ?>

<?php if ($appliedBy === null): ?>
    <p>This database is too old for anyone to sign in until it is updated. To show that the server is yours,
       create the file <code>_private/database-update-code.txt</code> containing a long random code
       (32 characters or more), then type the same code here.</p>
    <form method="POST" action="/admin/database-updates">
        <input type="hidden" name="csrf_token" value="<?php echo $e($csrfToken); ?>">
        <input type="hidden" name="action" value="use_code">
        <label class="form-label" for="update_code">Code from the file</label>
        <input class="form-control mb-3" type="password" name="update_code" id="update_code" autocomplete="off" required>
        <button class="btn btn-primary" type="submit">Continue</button>
    </form>
<?php else: ?>
    <?php if ($report !== null): ?>
        <?php if ($report['applied'] !== []): ?>
            <div class="alert alert-success">Applied: <?php echo $e(implode(', ', $report['applied'])); ?></div>
        <?php endif; ?>
        <?php if ($report['failed'] !== null): ?>
            <div class="alert alert-danger">
                <p><strong><?php echo $e($report['failed']); ?></strong> failed, and nothing after it was run.</p>
                <p class="mb-0"><?php echo $e($report['error']); ?></p>
            </div>
        <?php endif; ?>
    <?php endif; ?>

    <?php if ($pending === [] && $message === null): ?>
        <div class="alert alert-success">The database is up to date.</div>
    <?php elseif ($pending !== []): ?>
        <p><strong><?php echo count($pending); ?></strong> update(s) waiting.
           <strong>Back up the database first</strong> (your host's control panel can usually do this).</p>
        <form method="POST" action="/admin/database-updates" class="mb-4">
            <input type="hidden" name="csrf_token" value="<?php echo $e($csrfToken); ?>">
            <input type="hidden" name="action" value="run">
            <button class="btn btn-primary" type="submit">Run the waiting updates</button>
        </form>
        <ul class="list-group mb-3">
            <?php foreach ($pending as $name): ?>
                <li class="list-group-item d-flex justify-content-between align-items-center">
                    <code><?php echo $e($name); ?></code>
                    <form method="POST" action="/admin/database-updates">
                        <input type="hidden" name="csrf_token" value="<?php echo $e($csrfToken); ?>">
                        <input type="hidden" name="action" value="mark">
                        <input type="hidden" name="migration" value="<?php echo $e($name); ?>">
                        <button class="btn btn-outline-secondary btn-sm" type="submit">Already applied (this and all above)</button>
                    </form>
                </li>
            <?php endforeach; ?>
        </ul>
        <p class="small text-muted">If you loaded database files by hand, say so first with "Already applied":
           it only records them and runs nothing. Running a file a second time can stop with a "Duplicate" error,
           or switch settings back to what the file sets.</p>
    <?php endif; ?>

    <?php if ($leftOut !== []): ?>
        <div class="alert alert-warning">
            <p>The database user may not create these, so they were left out:
               <code><?php echo $e(implode(', ', $leftOut)); ?></code></p>
            <p class="mb-0">The scheduled events are tidy-up jobs. Run them with an hourly cron job instead:
               <code>php <?php echo $e($cronFile); ?></code></p>
        </div>
    <?php endif; ?>
<?php endif; ?>
</main>
</body>
</html>
