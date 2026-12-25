<?php
/**
 * The last step of connecting: show WHICH SIGNula.id was answered and wait for a
 * press. Without this, whoever happened to be signed in to SIGNula on this
 * browser (a shared computer) would be connected, and could then open this
 * account from their own.
 */
declare(strict_types=1);
require dirname(__DIR__) . '/app.php';

$session = currentSession();
$held = $session === null ? null : heldConfirmation();
if ($held === null || $held['user'] !== $session['user']) {
    sendTo('/');
}
$signin = $held['signin'];

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $name = trim(($signin['name'] ?? '') . (($signin['email'] ?? null) === null ? '' : ' <' . $signin['email'] . '>'));
    page('<h1>Connect this SIGNula.id?</h1>
        <p>SIGNula.id: <strong>' . e($name !== '' ? $name : $signin['sub']) . '</strong></p>
        <p>Account here: <strong>' . e($session['user']) . '</strong></p>
        <p>Whoever can use that SIGNula.id will be able to open this account.</p>
        <form method="post" action="/signula-confirm.php">
            <input type="hidden" name="ref" value="' . e($held['ref']) . '">
            <button name="decision" value="connect">Connect</button>
            <button name="decision" value="cancel">Cancel</button>
            <button name="decision" value="other">That is not me: sign that person out of SIGNula.id</button>
        </form>');
}
requireSameSitePost();
if (($_POST['ref'] ?? '') !== $held['ref']) {
    page('<p>Something changed. Please check again.</p><p><a href="/signula-confirm.php">Back</a></p>', 409);
}
$decision = $_POST['decision'] ?? '';
if ($decision !== 'connect') {
    dropConfirmation(); // one use, whatever was pressed
    sendTo($decision === 'other' ? $signula->signOutUrl($signin['id_token']) : '/');
}
$token = connectHeld($session['user'], $held['ref']);
if ($token === false) {
    page('<p>That SIGNula.id is already connected to another account here.</p><p><a href="/">Back</a></p>', 409);
}
if ($token !== null) { // null: SIGNula ended that sign-in a moment ago
    useSession($token);
}
sendTo('/');
