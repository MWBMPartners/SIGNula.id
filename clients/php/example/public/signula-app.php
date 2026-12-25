<?php
/**
 * The phone app sends what it got from SIGNula: {code, codeVerifier, nonce}.
 *
 * Without an Authorization header: sign in as the connected local account.
 * With the app's own token AND "password": connect SIGNula to that account.
 */
declare(strict_types=1);
require dirname(__DIR__) . '/app.php';

$body = jsonBody();
// A "password" means they meant to connect. Without this, a web server that drops
// the Authorization header would turn "connect" into "sign in".
$linking = isset($_SERVER['HTTP_AUTHORIZATION']) || isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])
    || array_key_exists('password', $body);
$session = $linking ? bearerSession() : null;
// Check who is asking BEFORE the code is used: it works only once.
if ($linking && ($session === null || !passwordIsRight($session['user'], $body['password'] ?? ''))) {
    json(['error' => 'wrong_password'], 401);
}
try {
    $signin = $signula->exchangeAppCode(
        $body['code'] ?? '',
        $body['codeVerifier'] ?? '',
        $body['nonce'] ?? '',
        ($body['redirectUri'] ?? '') ?: null
    );
} catch (SignulaException $error) {
    error_log('SIGNula app sign-in: ' . $error->errorCode);
    json(['error' => 'signin_failed'], 400);
}

if ($linking) {
    if (!connectAccount($signin['provider'], $signin['sub'], $session['user'])) {
        json(['error' => 'connected_elsewhere'], 409);
    }
    $user = $session['user'];
} else {
    $user = localUserFor($signin['provider'], $signin['sub']);
    if ($user === null) {
        json(['error' => 'not_connected'], 403);
    }
}
json(['token' => newSession($user, $signin), 'user' => $user]);
