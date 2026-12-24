<?php
/** Who the phone app's token belongs to. 401 once the sign-in has ended. */
declare(strict_types=1);
require dirname(__DIR__) . '/app.php';

$session = bearerSession();
if ($session === null) {
    json(['error' => 'signed_out'], 401);
}
json(['user' => $session['user'], 'signula' => $session['sub'] !== null]);
