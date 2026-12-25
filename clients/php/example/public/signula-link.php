<?php
/** Connect or disconnect SIGNula: the password is asked for again. */
declare(strict_types=1);
require dirname(__DIR__) . '/app.php';

$session = currentSession();
if ($session === null) {
    sendTo('/');
}
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    page('<h1>Connect SIGNula.id</h1>
        <form method="post" action="/signula-link.php">
            <label>Your password here <input name="password" type="password" autocomplete="current-password"></label>
            <button>Continue to SIGNula.id</button>'
            . (isConnected($session['user']) ? ' <button name="disconnect" value="1">Disconnect SIGNula.id</button>' : '') . '
        </form>');
}
requireSameSitePost();
if (!passwordIsRight($session['user'], is_string($_POST['password'] ?? null) ? $_POST['password'] : '')) {
    page('<p>Wrong password.</p><p><a href="/signula-link.php">Back</a></p>', 401);
}
if (($_POST['disconnect'] ?? '') === '1') {
    disconnectAccount($session['user']);
    signInBrowser($session['user']); // their password was just checked
    sendTo('/');
}
// The note says who asked. The callback checks it is still that person.
sendTo($signula->startSignIn('/', 'link:' . $session['user']));
