<?php
/**
 * ============================================================================
 * 🚪 SIGNula - Logout Handler
 * ============================================================================
 *
 * Purpose: User logout and session termination
 * PHP Version: 8.3+
 *
 * Signing out also ends the person's sessions in connected apps, so another
 * website must not be able to do it: a request is obeyed only with our form
 * token (SecurityUtils::logoutUrl() puts it on the site's own links). Anything
 * else is asked to confirm.
 *
 * @package    SIGNula
 * @version    1.0.0
 * ============================================================================
 */

// 🚀 Bootstrap the application
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . '_config' . DIRECTORY_SEPARATOR . 'config.php';

header('Cache-Control: no-store');
header('X-Frame-Options: DENY');
header("Content-Security-Policy: frame-ancestors 'none'");

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$source = $method === 'POST' ? $_POST : $_GET;
$redirect = sanitizeRedirectUrl($source['redirect'] ?? null, '/?logout=success');
$token = is_string($source['csrf_token'] ?? null) ? $source['csrf_token'] : '';

// A POST from another site arrives without our SameSite=Lax cookie. Answering
// it would replace the person's cookie with an empty session (which signs them
// out), so come back as a top-level GET, which does carry it.
if ($method === 'POST' && empty($_COOKIE[session_name()]) && empty($_COOKIE['signula_session'])) {
    header_remove('Set-Cookie');
    header('Location: /logout', true, 303);
    exit;
}

// Nothing to sign out of: leave whatever is in the session alone
if (Auth::getCurrentUserID() === null && empty($_SESSION['user_id'])) {
    redirect($redirect);
}

if ($token !== '' && SecurityUtils::verifyCSRFToken($token)) {
    // 🔐 Logout user
    Auth::logout();
    redirect($redirect);
}

require_once SIGNULA_ROOT . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'layout' . DIRECTORY_SEPARATOR . 'signout-page.php';

$e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
$user = Auth::getCurrentUser();
logoutPage('Sign out of SIGNula?', '<p>You are signed in as <strong>' . $e((string) ($user['email'] ?? '')) . '</strong>.</p>'
    . '<form method="POST" action="/logout">'
    . '<input type="hidden" name="csrf_token" value="' . $e(SecurityUtils::generateCSRFToken()) . '">'
    . '<input type="hidden" name="redirect" value="' . $e($redirect) . '">'
    . '<div class="d-flex" style="gap: 0.75rem;">'
    . '<a class="btn btn-secondary btn-block" href="/dashboard" style="min-height: 44px;">Stay signed in</a>'
    . '<button class="btn btn-primary btn-block" type="submit" style="min-height: 44px;">Sign out</button>'
    . '</div></form>');
