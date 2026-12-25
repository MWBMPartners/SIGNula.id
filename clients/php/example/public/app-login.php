<?php
/** The phone app's ordinary sign-in with a local account. */
declare(strict_types=1);
require dirname(__DIR__) . '/app.php';

$body = jsonBody();
if (!passwordIsRight($body['user'] ?? '', $body['password'] ?? '')) {
    json(['error' => 'wrong_password'], 401);
}
json(['token' => newSession($body['user'])]);
