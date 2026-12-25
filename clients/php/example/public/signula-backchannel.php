<?php
/** SIGNula POSTs here when somebody's sign-in ends. No cookies, no session. */
declare(strict_types=1);
require dirname(__DIR__) . '/app.php';

header('Cache-Control: no-store');
try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !is_string($_POST['logout_token'] ?? null)) {
        throw new SignulaException('bad_request', 'No logout token');
    }
    $notice = $signula->validateLogoutToken($_POST['logout_token']);
} catch (SignulaException $error) {
    error_log('SIGNula logout: ' . $error->errorCode);
    http_response_code(400);
    exit;
}

store(static function (array &$data) use ($notice): void {
    $data['seen'] = array_filter($data['seen'], static fn ($expires) => $expires > time());
    if (isset($data['seen'][$notice['jti']])) {
        return; // already done
    }
    $data['seen'][$notice['jti']] = $notice['expires'];
    // Only sessions SIGNula started. Password sessions are the app's own.
    $data['sessions'] = array_filter($data['sessions'], static function (array $session) use ($notice): bool {
        if ($session['provider'] !== $notice['provider']) {
            return true;
        }
        $ends = $notice['sid'] !== null
            ? $session['sid'] === $notice['sid'] && ($notice['sub'] === null || $session['sub'] === $notice['sub'])
            // No "sid": everything of theirs through THAT client only. The
            // website and the phone app each get a notice of their own.
            : $session['sub'] === $notice['sub'] && $session['clientId'] === $notice['clientId'];

        return !$ends;
    });
});
http_response_code(200);
