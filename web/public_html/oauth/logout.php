<?php
/**
 * ============================================================================
 * 🚪 SIGNula - End session endpoint (OpenID Connect RP-Initiated Logout 1.0)
 * ============================================================================
 *
 * An app sends the person here to sign out of SIGNula.
 *
 * URL: /oauth/logout   Method: GET or POST
 * Parameters: id_token_hint, client_id, post_logout_redirect_uri, state
 *
 * The person is signed out without being asked only when the hint is an ID
 * token we signed, for this app, for this person and this session. Anything
 * less (no hint, a bad or old one, somebody else's) asks first, so another
 * website cannot sign people out. The browser is sent on only to an address
 * registered for the app, compared exactly.
 *
 * Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
 *
 * @package    SIGNula
 * @subpackage OAuth
 * ============================================================================
 */

require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '_config' . DIRECTORY_SEPARATOR . 'config.php';

header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer'); // the address can carry an ID token
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header("Content-Security-Policy: frame-ancestors 'none'");

if (!class_exists('OidcDiscoveryService') || !OidcDiscoveryService::isProviderEnabled()) {
    http_response_code(404);
    die('Not found');
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method !== 'GET' && $method !== 'POST') {
    header('Allow: GET, POST');
    http_response_code(405);
    die('Method not allowed');
}

$source = $method === 'POST' ? $_POST : $_GET;
$params = [];
foreach (['id_token_hint', 'client_id', 'post_logout_redirect_uri', 'state'] as $name) {
    $params[$name] = is_string($source[$name] ?? null) ? $source[$name] : '';
}

// A POST from another site arrives without our SameSite=Lax cookie. Answering
// it would replace the person's cookie with an empty session, so come back as
// a top-level GET, which does carry it.
if ($method === 'POST' && empty($_COOKIE[session_name()]) && empty($_COOKIE['signula_session'])) {
    header_remove('Set-Cookie');
    header('Location: /oauth/logout?' . http_build_query(array_filter($params, 'strlen')), true, 303);
    exit;
}

/** A small self-contained page */
function logoutPage(string $title, string $body): never
{
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title><?php echo htmlspecialchars($title, ENT_QUOTES, 'UTF-8'); ?> - SIGNula</title>
    <link rel="icon" type="image/svg+xml" href="/assets/images/favicon.svg">
    <link rel="stylesheet" href="/assets/css/main.css">
</head>
<body>
<div class="auth-layout"><div class="auth-container"><div class="auth-card">
    <div class="auth-card-header"><h1><?php echo htmlspecialchars($title, ENT_QUOTES, 'UTF-8'); ?></h1></div>
    <?php echo $body; ?>
</div></div></div>
</body>
</html>
    <?php
    exit;
}

// ----------------------------------------------------------------------------
// What the request can prove
// ----------------------------------------------------------------------------
$claims = $params['id_token_hint'] !== '' ? Jwt::readIdTokenHint($params['id_token_hint']) : null;
if ($claims !== null && $claims['exp'] < time() - (int) getSetting('oidc.logout.hint_max_age', 2592000)) {
    $claims = null;
}
$clientIdentifier = $params['client_id'] !== '' ? $params['client_id'] : (string) ($claims['aud'] ?? '');
$mismatch = $claims !== null && $params['client_id'] !== '' && !hash_equals($claims['aud'], $params['client_id']);
if ($mismatch) {
    $claims = null;
}
$client = $clientIdentifier !== '' ? OAuthClientManager::getClient($clientIdentifier) : null;
if ($client === null || empty($client['isActive'])) {
    $client = null;
    $claims = null;
}

$target = null;
if ($client !== null && !$mismatch && $params['post_logout_redirect_uri'] !== ''
    && OAuthClientManager::isExactRedirectMatch(
        $params['post_logout_redirect_uri'],
        OAuthClientManager::logoutRedirectUris((int) $client['clientID'])
    )
) {
    $target = OAuthAuthorizeService::buildRedirectUrl($params['post_logout_redirect_uri'], ['state' => $params['state']]);
}

$finish = static function () use ($target): never {
    if ($target !== null) {
        header('Location: ' . $target, true, 303);
        exit;
    }
    logoutPage('Signed out', '<p>You are signed out of SIGNula.</p><p><a href="/login">Sign in</a></p>');
};

// ----------------------------------------------------------------------------
// Sign out, or ask first
// ----------------------------------------------------------------------------
$userID = Auth::getCurrentUserID();
if ($userID === null) {
    $finish();
}

$action = $method === 'POST' && is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
if ($action !== ''
    && SecurityUtils::verifyCSRFToken(is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : '')
) {
    if ($action === 'confirm') {
        Auth::logout();
        $finish();
    }
    logoutPage('Still signed in', '<p>Nothing was changed.</p><p><a href="/dashboard">Go to your dashboard</a></p>');
}

$proven = false;
if ($claims !== null && hash_equals(OAuthClientManager::computeSubject($userID, $client), $claims['sub'])) {
    if (is_string($claims['sid'] ?? null)) {
        // The token must come from this very session
        $proven = LogoutService::ready() && Database::fetchOne(
            "SELECT 1 AS x FROM tblOAuthSessions WHERE sid = ? AND userSessionID = ? AND clientID = ?",
            [$claims['sid'], (int) ($_SESSION['session_id'] ?? 0), (int) $client['clientID']],
            'sii'
        ) !== null;
    } else {
        $proven = $claims['exp'] >= time();
    }
}
if ($proven) {
    Auth::logout();
    $finish();
}

$e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
$user = Auth::getCurrentUser();
$form = '<form method="POST" action="/oauth/logout">';
foreach (array_filter($params, 'strlen') + ['csrf_token' => SecurityUtils::generateCSRFToken()] as $name => $value) {
    $form .= '<input type="hidden" name="' . $e($name) . '" value="' . $e($value) . '">';
}
$form .= '<div class="d-flex" style="gap: 0.75rem;">'
    . '<button class="btn btn-secondary btn-block" type="submit" name="action" value="cancel" style="min-height: 44px;">Stay signed in</button>'
    . '<button class="btn btn-primary btn-block" type="submit" name="action" value="confirm" style="min-height: 44px;">Sign out</button>'
    . '</div></form>';

logoutPage('Sign out of SIGNula?', '<p>'
    . ($client !== null ? $e((string) $client['clientName']) : 'A website')
    . ' asked to sign you out. You are signed in as <strong>' . $e((string) ($user['email'] ?? '')) . '</strong>.</p>' . $form);
