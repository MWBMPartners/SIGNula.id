<?php
/**
 * ============================================================================
 * ☕ SIGNula - Ko-fi Inbound Webhook Receiver
 * ============================================================================
 *
 * Purpose: Receive and process webhook events from Ko-fi
 * PHP Version: 8.3+
 *
 * This endpoint is publicly accessible (no auth required) — Ko-fi
 * sends POST requests here when donation, subscription, and shop order
 * events occur. All requests are verified using the verification_token
 * field inside the decoded JSON data payload.
 *
 * Webhook URL: https://account.signula.id/webhooks/kofi
 *
 * Ko-fi sends a POST request with Content-Type: application/x-www-form-urlencoded
 * The body contains a `data` parameter with a JSON-encoded string.
 *
 * Handled Events:
 * - Donation         → One-time donation received
 * - Subscription     → Recurring subscription payment received
 * - Shop Order       → Shop item purchased
 *
 * @see https://ko-fi.com/manage/webhooks (Ko-fi Webhooks)
 * @see https://help.ko-fi.com/hc/en-us/articles/Webhooks (Webhook Documentation)
 *
 * @package    SIGNula
 * @subpackage Payments
 * @version    1.0.0
 * @since      2.3.0-beta
 *
 * Copyright (c) 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
 * ============================================================================
 */

// ⏱️ Track processing time for performance monitoring
$webhookStartTime = hrtime(true);

// 🚀 Bootstrap the application
$configPath = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '_config' . DIRECTORY_SEPARATOR . 'config.php';
if (!file_exists($configPath)) {
    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'Configuration unavailable']);
    exit;
}
require_once $configPath;

// 📚 Load required classes
require_once SIGNULA_ROOT . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'payments' . DIRECTORY_SEPARATOR . 'KofiProvider.php';
require_once SIGNULA_ROOT . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'payments' . DIRECTORY_SEPARATOR . 'InboundWebhook.php';

// 🔒 Only accept POST requests (Ko-fi always sends POST)
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Content-Type: application/json');
    header('Allow: POST');
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}

// 📦 Read raw POST data — Ko-fi sends form-encoded data with a 'data' field
// The 'data' field contains a JSON string that needs to be decoded
$rawPayload = file_get_contents('php://input');

// 🔍 Also check $_POST['data'] as Ko-fi sends form-encoded data
// (application/x-www-form-urlencoded with a `data` parameter containing JSON)
$kofiDataJson = $_POST['data'] ?? '';
$kofiDataJson = is_string($kofiDataJson) ? $kofiDataJson : '';

// 🌐 Capture request metadata for logging
$requestIP = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
$requestUserAgent = $_SERVER['HTTP_USER_AGENT'] ?? 'Ko-fi-Webhook';


try {
    // ========================================================================
    // 🔐 STEP 1: Validate request has required data
    // ========================================================================

    if (empty($rawPayload) && empty($kofiDataJson)) {
        http_response_code(400);
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Empty request body']);
        exit;
    }

    if (empty($kofiDataJson)) {
        // 📝 If $_POST['data'] is empty, attempt to parse the raw payload manually
        // This handles edge cases where PHP may not populate $_POST correctly
        parse_str($rawPayload, $parsedBody);
        $kofiDataJson = is_string($parsedBody['data'] ?? null) ? $parsedBody['data'] : '';
    }

    if (empty($kofiDataJson)) {
        InboundWebhook::record('kofi', 'unknown', 'missing_data_' . time(), '', '', false, 'failed', 'Missing data field in Ko-fi webhook payload', 400, $webhookStartTime);

        http_response_code(400);
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Missing data field']);
        exit;
    }

    // ========================================================================
    // 📦 STEP 2: Decode the Ko-fi data JSON string
    // ========================================================================

    $kofiData = json_decode($kofiDataJson, true);

    if (json_last_error() !== JSON_ERROR_NONE || !is_array($kofiData)) {
        InboundWebhook::record('kofi', 'unknown', 'invalid_json_' . time(), '', '', false, 'failed', 'Invalid JSON in data field: ' . json_last_error_msg(), 400, $webhookStartTime);

        http_response_code(400);
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Invalid JSON payload']);
        exit;
    }

    // 🔍 Extract event metadata from the decoded Ko-fi data
    // Ko-fi provides: type (Donation, Subscription, Shop Order),
    // kofi_transaction_id, verification_token, and other fields
    $eventType = $kofiData['type'] ?? 'unknown';
    $eventID = $kofiData['kofi_transaction_id'] ?? null;
    $verificationToken = $kofiData['verification_token'] ?? '';
    $verificationToken = is_string($verificationToken) ? $verificationToken : '';

    // The token is a shared secret: it is never written to the log
    $loggedPayload = (string) json_encode(array_diff_key($kofiData, ['verification_token' => true]),
        JSON_INVALID_UTF8_SUBSTITUTE);

    // ========================================================================
    // 🔐 STEP 3: Verify the verification_token
    // ========================================================================
    // Ko-fi includes a verification_token in the data payload that must match
    // the token configured in your Ko-fi webhook settings. This is used instead
    // of an HMAC signature to authenticate that the request came from Ko-fi.
    // @see https://help.ko-fi.com/hc/en-us/articles/Webhooks

    if (empty($verificationToken)) {
        InboundWebhook::record('kofi', $eventType, 'missing_token_' . time(), $loggedPayload, '', false, 'failed', 'Missing verification_token in Ko-fi data payload', 400, $webhookStartTime);

        http_response_code(400);
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Missing verification token']);
        exit;
    }

    $tokenValid = KofiProvider::verifyWebhookToken(['verification_token' => $verificationToken]);

    if (!$tokenValid) {
        InboundWebhook::record('kofi', $eventType, 'invalid_token_' . time(), $loggedPayload, '', false, 'failed', 'Ko-fi webhook verification token mismatch', 401, $webhookStartTime);

        ActivityLogger::log(
            null,
            'webhook_signature_failed',
            'security',
            'warning',
            'Ko-fi webhook verification token mismatch from IP: ' . $requestIP,
            [
                'ip_address' => $requestIP,
                'user_agent' => $requestUserAgent,
                'provider' => 'kofi'
            ]
        );

        http_response_code(401);
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Invalid verification token']);
        exit;
    }

    if (!is_string($eventID) || $eventID === '' || !is_string($eventType)) {
        InboundWebhook::record('kofi', 'unknown', 'missing_id', $loggedPayload, '', true, 'failed', 'Event identifier or type missing', 400, $webhookStartTime);

        http_response_code(400);
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Invalid event']);
        exit;
    }

    // ========================================================================
    // ⚙️ Act on the event once (see InboundWebhook)
    // ========================================================================

    InboundWebhook::process('kofi', $eventType, $eventID, $loggedPayload, '',
        static fn (): array => KofiProvider::handleWebhookEvent($kofiData),
        $webhookStartTime
    );

} catch (\Throwable $e) {
    // ========================================================================
    // 🚨 STEP 8: Handle unexpected errors
    // ========================================================================

    $processingTimeMs = (int) ((hrtime(true) - $webhookStartTime) / 1_000_000);

    ActivityLogger::log(
        null,
        'webhook_exception',
        'payment',
        'critical',
        'Ko-fi webhook endpoint exception: ' . $e->getMessage(),
        [
            'exception' => get_class($e),
            'file' => $e->getFile(),
            'line' => $e->getLine(),
            'provider' => 'kofi'
        ]
    );

    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'Internal server error']);
}

