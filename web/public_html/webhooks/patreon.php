<?php
/**
 * ============================================================================
 * 🎨 SIGNula - Patreon Inbound Webhook Receiver
 * ============================================================================
 *
 * Purpose: Receive and process webhook events from Patreon
 * PHP Version: 8.3+
 *
 * This endpoint is publicly accessible (no auth required) — Patreon
 * sends POST requests here when membership and pledge events occur. All
 * requests are verified using HMAC-MD5 signature before processing.
 *
 * Webhook URL: https://account.signula.id/webhooks/patreon
 *
 * Patreon sends POST with JSON body, signed with HMAC-MD5 using the
 * webhook secret. The signature is provided in the X-Patreon-Signature
 * header and the event type in the X-Patreon-Event header.
 *
 * Handled Events:
 * - members:pledge:create  → New pledge/membership created
 * - members:pledge:update  → Existing pledge/membership updated
 * - members:pledge:delete  → Pledge/membership cancelled or removed
 * - members:create         → New member added to campaign
 * - members:update         → Member details updated
 * - members:delete         → Member removed from campaign
 *
 * @see https://docs.patreon.com/#webhooks (Patreon Webhooks)
 * @see https://docs.patreon.com/#webhook-signatures (Webhook Signatures)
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
require_once SIGNULA_ROOT . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'payments' . DIRECTORY_SEPARATOR . 'PatreonProvider.php';
require_once SIGNULA_ROOT . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'payments' . DIRECTORY_SEPARATOR . 'InboundWebhook.php';

// 🔒 Only accept POST requests (Patreon always sends POST)
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Content-Type: application/json');
    header('Allow: POST');
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}

// 📦 Read raw request body
$rawPayload = file_get_contents('php://input');

// 🔍 Get the Patreon signature and event type headers
// @see https://docs.patreon.com/#webhook-signatures
$signatureHeader = $_SERVER['HTTP_X_PATREON_SIGNATURE'] ?? '';
$eventType = $_SERVER['HTTP_X_PATREON_EVENT'] ?? 'unknown';

// 🌐 Capture request metadata for logging
$requestIP = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
$requestUserAgent = $_SERVER['HTTP_USER_AGENT'] ?? 'Patreon-Webhook';


try {
    // ========================================================================
    // 🔐 STEP 1: Validate request has required data
    // ========================================================================

    if (empty($rawPayload)) {
        http_response_code(400);
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Empty request body']);
        exit;
    }

    if (empty($signatureHeader)) {
        InboundWebhook::record('patreon', $eventType, 'missing_signature_' . time(), $rawPayload, '', false, 'failed', 'Missing X-Patreon-Signature header', 400, $webhookStartTime);

        http_response_code(400);
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Missing signature header']);
        exit;
    }

    // ========================================================================
    // 🔐 STEP 2: Verify webhook signature (HMAC-MD5)
    // ========================================================================
    // Patreon signs the raw JSON body with HMAC-MD5 using the webhook secret.
    // The resulting hex digest is placed in the X-Patreon-Signature header.
    // @see https://docs.patreon.com/#webhook-signatures

    $signatureValid = PatreonProvider::verifyWebhookSignature($rawPayload, $signatureHeader);

    if (!$signatureValid) {
        InboundWebhook::record('patreon', $eventType, 'invalid_signature_' . time(), $rawPayload, $signatureHeader, false, 'failed', 'Patreon webhook signature verification failed', 401, $webhookStartTime);

        ActivityLogger::log(
            null,
            'webhook_signature_failed',
            'security',
            'warning',
            'Patreon webhook signature verification failed from IP: ' . $requestIP,
            [
                'ip_address' => $requestIP,
                'user_agent' => $requestUserAgent,
                'provider' => 'patreon'
            ]
        );

        http_response_code(401);
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Invalid signature']);
        exit;
    }

    // ========================================================================
    // 📦 STEP 3: Parse the event payload
    // ========================================================================
    // Patreon sends JSON: { "data": { "id": "...", ... }, "included": [...] }

    $event = json_decode($rawPayload, true);

    if (json_last_error() !== JSON_ERROR_NONE || !is_array($event)) {
        InboundWebhook::record('patreon', $eventType, 'invalid_json_' . time(), $rawPayload, $signatureHeader, true, 'failed', 'Invalid JSON: ' . json_last_error_msg(), 400, $webhookStartTime);

        http_response_code(400);
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Invalid JSON payload']);
        exit;
    }

    // 🔍 Extract event metadata
    // Patreon uses: { "data": { "id": "...", "type": "member", ... }, "included": [...] }
    // Event type comes from the X-Patreon-Event header (e.g., 'members:pledge:create')
    // Patreon sends no event identifier, and data.id is the MEMBER, who has
    // many events. A repeat delivery is the same type and the same signed body.
    $eventID = hash('sha256', $eventType . "\n" . $rawPayload);

    // ========================================================================
    // ⚙️ Act on the event once (see InboundWebhook)
    // ========================================================================

    InboundWebhook::process('patreon', $eventType, $eventID, $rawPayload, $signatureHeader,
        static fn (): array => PatreonProvider::handleWebhookEvent($event, $eventType),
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
        'Patreon webhook endpoint exception: ' . $e->getMessage(),
        [
            'exception' => get_class($e),
            'file' => $e->getFile(),
            'line' => $e->getLine(),
            'provider' => 'patreon'
        ]
    );

    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'Internal server error']);
}

