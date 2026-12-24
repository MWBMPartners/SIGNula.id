<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app.php';

requireSameSitePost();
$session = currentSession();
// Your own session first, whatever happens next.
if (isset($_COOKIE[SESSION_COOKIE])) {
    endSession((string) $_COOKIE[SESSION_COOKIE]);
}
setcookie(SESSION_COOKIE, '', ['expires' => 1, 'path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax']);

if (($session['idToken'] ?? null) !== null && ($_POST['everywhere'] ?? '') === '1') {
    sendTo($signula->signOutUrl($session['idToken']));
}
sendTo('/');
