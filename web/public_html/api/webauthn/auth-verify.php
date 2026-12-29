<?php
/**
 * ============================================================================
 * 🔐 SIGNula - WebAuthn Authentication Verification API
 * ============================================================================
 *
 * Purpose: Verify WebAuthn authentication assertion
 * PHP Version: 8.3+
 *
 * @package    SIGNula
 * @version    1.0.0
 * ============================================================================
 */

// 🚀 Bootstrap the application
require_once dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . '_config' . DIRECTORY_SEPARATOR . 'config.php';

// 📚 Load required classes
require_once SIGNULA_ROOT . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'auth' . DIRECTORY_SEPARATOR . 'WebAuthnHandler.php';

// 🔒 Set JSON header
header('Content-Type: application/json');

// 🛡️ CAP-API Bucket B (#3): this is the UNAUTHENTICATED login surface — it
// previously bypassed the central rate limiter entirely. Assertion
// verification is cryptographically strong (a forged assertion cannot
// succeed), but the endpoint could still be hammered for resource
// exhaustion / timing probing without a throttle. Apply the SAME central
// limiter the /api/v1 router enforces. Fails OPEN on any internal limiter
// error; a genuine over-limit request still gets HTTP 429 exactly like a
// router-handled endpoint.
require_once SIGNULA_ROOT . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'api' . DIRECTORY_SEPARATOR . 'RateLimitMiddleware.php';
RateLimitMiddleware::enforceStandalone();

try {
    Auth::refuseIfPasskeysOff();

    // 📝 Get request data
    $rawInput = file_get_contents('php://input');
    $input = json_decode((string) $rawInput, true);
    $input = is_array($input) ? $input : [];

    if (!WebAuthnHandler::isWellFormedCredential($input['credential'] ?? null)) {
        http_response_code(400);
        // 🛡️ CAP-API Bucket B (#1): canonical keys ADDED alongside the
        // pre-existing `error` string.
        echo json_encode([
            'success' => false,
            'error' => 'Missing credential data',
            'message' => 'Missing credential data',
            'errors' => ['Missing credential data'],
            'meta' => [
                'timestamp' => gmdate('c'),
                'version' => 'v1',
                'request_id' => bin2hex(random_bytes(16)),
            ],
        ]);
        exit;
    }

    $credentialData = $input['credential'];

    // ✅ Verify authentication
    $handler = new WebAuthnHandler();
    $result = WebAuthnHandler::answersThisBrowser('authentication', $credentialData)
        ? $handler->verifyAuthentication($credentialData)
        : ['success' => false, 'error' => 'Invalid or expired challenge'];

    if ($result['success']) {
        // 🔐 A verified passkey is only the first step: account status, MFA and
        //    the real session all come from the shared sign-in path.
        $redirectTo = sanitizeRedirectUrl($input['redirect'] ?? null);
        $signIn = Auth::signIn((int) $result['userID'], false, $redirectTo);

        if ($signIn['success']) {
            echo json_encode([
                'success' => true,
                'message' => $signIn['requiresMFA'] ? $signIn['message'] : 'Authentication successful',
                'requiresMFA' => $signIn['requiresMFA'],
                'redirectUrl' => $signIn['requiresMFA'] ? '/mfa/verify' : $redirectTo
            ]);
        } else {
            http_response_code(403);
            echo json_encode([
                'success' => false,
                'error' => $signIn['message'],
                'message' => $signIn['message'],
                'errors' => [$signIn['message']],
                'meta' => [
                    'timestamp' => gmdate('c'),
                    'version' => 'v1',
                    'request_id' => bin2hex(random_bytes(16)),
                ],
            ]);
        }
    } else {
        http_response_code(401);
        // 🛡️ CAP-API Bucket B (#1): $result is the handler's own
        // {success:false, error: "..."} shape — augment it with the
        // canonical keys as a superset without altering its existing keys.
        $failureMessage = is_array($result) && isset($result['error']) && is_string($result['error'])
            ? $result['error']
            : 'Authentication verification failed';
        echo json_encode(array_merge($result, [
            'message' => $failureMessage,
            'errors' => [$failureMessage],
            'meta' => [
                'timestamp' => gmdate('c'),
                'version' => 'v1',
                'request_id' => bin2hex(random_bytes(16)),
            ],
        ]));
    }

} catch (Exception $e) {
    app_log("WebAuthn authentication verification error: " . $e->getMessage());
    http_response_code(500);
    // 🛡️ CAP-API Bucket B (#1): canonical keys ADDED alongside the
    // pre-existing `error` string.
    echo json_encode([
        'success' => false,
        'error' => 'Authentication verification failed',
        'message' => 'Authentication verification failed',
        'errors' => ['Authentication verification failed'],
        'meta' => [
            'timestamp' => gmdate('c'),
            'version' => 'v1',
            'request_id' => bin2hex(random_bytes(16)),
        ],
    ]);
}
