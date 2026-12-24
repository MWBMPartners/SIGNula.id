<?php
/**
 * ============================================================================
 * 🚨 SIGNula - Emergency recovery for global administrators
 * ============================================================================
 *
 * See web/private_html/auth/BreakGlassRecovery.php and
 * _docs/BREAK_GLASS_RECOVERY.md. The code is only ever read from a POST.
 *
 * Deliberately skips the login session, session fingerprint and security
 * middleware (IP blocklist, bot rules): any of those may be why nobody can get
 * in. The form token is therefore a cookie that the form must repeat.
 *
 * URL: /recover
 *
 * Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
 *
 * @package    SIGNula
 * ============================================================================
 */

define('SIGNULA_BREAK_GLASS', true);
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . '_config' . DIRECTORY_SEPARATOR . 'config.php';

header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');

const BREAK_GLASS_COOKIE = 'SIGNULA_RECOVER';

$token = $_COOKIE[BREAK_GLASS_COOKIE] ?? '';
$token = is_string($token) && preg_match('/^[0-9a-f]{64}$/', $token) === 1 ? $token : '';

$result = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $field = static fn (string $key): string => is_string($_POST[$key] ?? null) ? $_POST[$key] : '';
    $sent = $field('csrf_token');
    $code = $field('code');
    $password = $field('password');
    $confirm = $field('confirm_password');
    // The error logger records POST data; keep the code and password out of it
    $_POST = $_REQUEST = [];

    $result = $token !== '' && hash_equals($token, $sent)
        ? BreakGlassRecovery::attempt($code, $password, $confirm, getClientIP())
        : BreakGlassRecovery::refuseForgedRequest(getClientIP());

    // Every refusal takes at least this long, whatever the reason
    if (!$result['ok']) {
        $spent = microtime(true) - $_SERVER['REQUEST_TIME_FLOAT'];
        usleep((int) max(0, (1.5 - $spent) * 1000000));
    }
}

if ($token === '') {
    $token = bin2hex(random_bytes(32));
    setcookie(BREAK_GLASS_COOKIE, $token, [
        'path' => '/',
        'secure' => ENVIRONMENT === 'production',
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
}

$e = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title>Emergency recovery | SIGNula</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet"
          integrity="sha384-T3c6CoIi6uLrA9TneNEoa7RxnatzjcDSCmG1MXxSR1GAsXEV/Dwwykc2MPK8M2HN" crossorigin="anonymous">
</head>
<body class="bg-light">
<main class="container py-4" style="max-width: 42rem">
    <h1>Emergency recovery</h1>

<?php if ($result !== null && $result['ok']): ?>
    <div class="alert alert-success" role="status">
        <p><strong>The password has been changed.</strong> You are not signed in yet.</p>
        <p class="mb-0">All second factors, passkeys and linked sign-ins were removed, and every session and app
           sign-in was ended. <a href="/login">Sign in</a> with the new password, then set them up again.</p>
    </div>
    <?php if (!$result['fileRemoved']): ?>
        <div class="alert alert-warning">The recovery file could not be deleted. Delete
            <code>web/_private/break-glass.txt</code> yourself. Its code will not work again.</div>
    <?php endif; ?>
<?php else: ?>
    <?php if ($result !== null): ?>
        <div class="alert alert-danger" role="alert">
            <?php foreach ($result['errors'] as $error): ?><div><?php echo $e($error); ?></div><?php endforeach; ?>
        </div>
    <?php endif; ?>

    <p>For a SIGNula <strong>global administrator</strong> who cannot sign in. You need to be able to add a file
       on the server (SFTP or your host's file manager). Organisation administrators: ask a global administrator.</p>
    <div class="alert alert-warning">
        This replaces the password and <strong>removes all second factors (authenticator app, email codes, backup
        codes), passkeys and linked sign-ins</strong>, and signs the account out everywhere, including apps.
        You will need to set them up again. Every global administrator is emailed.
    </div>

    <h2 class="h5">1. Make the recovery file</h2>
    <p>Put this in <code>web/_private/break-glass.txt</code>, with the administrator's email address. It works
       until the <code>expires</code> time (15 minutes) and only once. Upload it straight away.
       Server time now: <strong><?php echo $e(gmdate('Y-m-d H:i')); ?> UTC</strong>.</p>
    <pre class="bg-white border p-3" id="fileText">email: you@example.org
code: PASTE-A-LONG-RANDOM-CODE-HERE
expires: <?php echo $e(gmdate('Y-m-d H:i', time() + BreakGlassRecovery::LIFETIME)); ?> UTC</pre>
    <p><button type="button" class="btn btn-outline-secondary btn-sm" id="makeCode" hidden>Put a new random code in the box above</button>
       <span class="small text-muted">Or use a password manager: 40 letters and numbers.</span></p>

    <h2 class="h5">2. Enter the same code and a new password</h2>
    <form method="POST" action="/recover" autocomplete="off">
        <input type="hidden" name="csrf_token" value="<?php echo $e($token); ?>">
        <label class="form-label" for="code">Code from the file</label>
        <input class="form-control mb-3" type="password" id="code" name="code" minlength="32" maxlength="200" required autocomplete="off">
        <label class="form-label" for="password">New password</label>
        <input class="form-control mb-3" type="password" id="password" name="password" required autocomplete="new-password">
        <label class="form-label" for="confirm_password">New password again</label>
        <input class="form-control mb-3" type="password" id="confirm_password" name="confirm_password" required autocomplete="new-password">
        <button class="btn btn-danger" type="submit">Recover the account</button>
    </form>
<?php endif; ?>
</main>
<script>
// Makes the code in this browser; it is not sent anywhere until the form is posted
(function () {
    var button = document.getElementById('makeCode');
    if (!button || !window.crypto) { return; }
    button.hidden = false;
    button.addEventListener('click', function () {
        var bytes = crypto.getRandomValues(new Uint8Array(32));
        var code = Array.from(bytes, function (b) { return b.toString(16).padStart(2, '0'); }).join('');
        var box = document.getElementById('fileText');
        box.textContent = box.textContent.replace(/^code: .*$/m, 'code: ' + code);
    });
}());
</script>
</body>
</html>
