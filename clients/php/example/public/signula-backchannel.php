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
    // Only what SIGNula started. Password sessions are the app's own.
    $ends = static function (array $signin, ?string $clientId) use ($notice): bool {
        if (($signin['provider'] ?? null) !== $notice['provider']) {
            return false;
        }

        return $notice['sid'] !== null
            ? ($signin['sid'] ?? null) === $notice['sid'] && ($notice['sub'] === null || $signin['sub'] === $notice['sub'])
            // No "sid": everything of theirs through THAT client only. The
            // website and the phone app each get a notice of their own.
            : $signin['sub'] === $notice['sub'] && $clientId === $notice['clientId'];
    };
    $data['sessions'] = array_filter($data['sessions'], static fn (array $s): bool => !$ends($s, $s['clientId']));
    // A sign-in still waiting for "Connect" ends too, or pressing it would start
    // a session that no later notice could end.
    $data['pending'] = array_filter($data['pending'], static fn (array $p): bool => !$ends($p['signin'], $p['signin']['client_id']));
    // Their SIGNula account was deleted: forget the link. The local account and
    // its password stay, and stay usable.
    if ($notice['accountDeleted'] && $notice['sub'] !== null) {
        unset($data['links'][$notice['provider'] . '|' . $notice['sub']]);
    }
});
http_response_code(200);
