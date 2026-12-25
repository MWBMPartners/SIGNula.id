<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app.php';

// This address holds the code. Pages sent from here have no forms (see page()).
header('Referrer-Policy: no-referrer');

try {
    $signin = $signula->handleReturn($_GET);
} catch (SignulaException $error) {
    error_log('SIGNula sign-in: ' . $error->errorCode); // never log the query or tokens
    page('<p>Sign-in did not finish.</p><p><a href="/">Try again</a></p>', 400, 'no-referrer');
}

if (str_starts_with($signin['context'], 'link:')) {
    $user = substr($signin['context'], 5);
    if ((currentSession()['user'] ?? null) !== $user) {
        page('<p>Sign in to your account here first, then connect it.</p><p><a href="/">Back</a></p>', 403, 'no-referrer');
    }
    // NOT connected yet. SIGNula may have answered with whoever was already
    // signed in there, so the person is shown who that is and asked.
    holdForConfirmation($user, $signin);
    sendTo('/signula-confirm.php');
}

$user = localUserFor($signin['provider'], $signin['sub']);
if ($user === null) {
    // NOT looked up by $signin['email']. An app may instead offer to create a
    // new, empty account here; it must never attach to an existing one.
    page('<p>This SIGNula.id is not connected to an account here yet.</p>
        <p><a href="/">Sign in with your password</a>, then choose "Connect SIGNula.id".</p>', 403, 'no-referrer');
}
signInBrowser($user, $signin);
sendTo($signin['returnTo']);
