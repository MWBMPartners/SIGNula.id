<?php
/**
 * ============================================================================
 * 🟡 SIGNula - PayPal Inbound Webhook Receiver
 * ============================================================================
 *
 * Purpose: Receive and process webhook events from PayPal
 * PHP Version: 8.3+
 *
 * This endpoint is publicly accessible (no auth required) — PayPal sends
 * POST requests here when payment events occur. All requests are verified
 * using PayPal's webhook signature verification API before processing.
 *
 * Webhook URL: https://account.signula.id/webhooks/paypal
 *
 * Handled Events:
 * - PAYMENT.CAPTURE.COMPLETED → Complete payment
 * - PAYMENT.CAPTURE.DENIED → Mark payment as failed
 * - PAYMENT.CAPTURE.REFUNDED → Process refund
 * - PAYMENT.SALE.REFUNDED    → Refund of a subscription payment
 * - BILLING.SUBSCRIPTION.ACTIVATED → Activate subscription
 * - BILLING.SUBSCRIPTION.CANCELLED → Cancel subscription
 * - BILLING.SUBSCRIPTION.SUSPENDED → Pause subscription
 * - BILLING.SUBSCRIPTION.PAYMENT.FAILED → Mark subscription past_due
 *
 * @see https://developer.paypal.com/docs/api-basics/notifications/webhooks/ (PayPal Webhooks)
 * @see https://developer.paypal.com/docs/api/webhooks/v1/#verify-webhook-signature_post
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
require_once SIGNULA_ROOT . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'payments' . DIRECTORY_SEPARATOR . 'PayPalProvider.php';
require_once SIGNULA_ROOT . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'payments' . DIRECTORY_SEPARATOR . 'InboundWebhook.php';

// 🔒 Only accept POST requests (PayPal always sends POST)
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Content-Type: application/json');
    header('Allow: POST');
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}

// 📦 Read raw request body
$rawPayload = file_get_contents('php://input');

// 🌐 Capture request metadata for logging
$requestIP = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
$requestUserAgent = $_SERVER['HTTP_USER_AGENT'] ?? 'PayPal-Webhook';

// 📝 Collect PayPal-specific headers for signature verification
// @see https://developer.paypal.com/docs/api/webhooks/v1/#verify-webhook-signature_post
$paypalHeaders = [
    'auth_algo' => $_SERVER['HTTP_PAYPAL_AUTH_ALGO'] ?? '',
    'cert_url' => $_SERVER['HTTP_PAYPAL_CERT_URL'] ?? '',
    'transmission_id' => $_SERVER['HTTP_PAYPAL_TRANSMISSION_ID'] ?? '',
    'transmission_sig' => $_SERVER['HTTP_PAYPAL_TRANSMISSION_SIG'] ?? '',
    'transmission_time' => $_SERVER['HTTP_PAYPAL_TRANSMISSION_TIME'] ?? '',
];

// 📝 Build signature string for logging
$signatureForLog = 'algo=' . $paypalHeaders['auth_algo'] . ';id=' . $paypalHeaders['transmission_id'];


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

    // 🔍 Check required PayPal headers are present
    $missingHeaders = [];
    foreach ($paypalHeaders as $headerName => $headerValue) {
        if (empty($headerValue)) {
            $missingHeaders[] = $headerName;
        }
    }

    if (!empty($missingHeaders)) {
        InboundWebhook::record('paypal', 'unknown', 'missing_headers', $rawPayload, $signatureForLog, false, 'failed', 'Missing PayPal headers: ' . implode(', ', $missingHeaders), 400, $webhookStartTime);

        http_response_code(400);
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Missing required PayPal headers']);
        exit;
    }

    // ========================================================================
    // 🔐 STEP 2: Verify webhook signature via PayPal API
    // ========================================================================

    // The provider reads the headers under PayPal's own names
    $namedHeaders = [];
    foreach ($paypalHeaders as $headerName => $headerValue) {
        $namedHeaders['PAYPAL-' . str_replace('_', '-', $headerName)] = $headerValue;
    }

    $signatureValid = PayPalProvider::verifyWebhookSignature($rawPayload, $namedHeaders);

    if (!$signatureValid) {
        InboundWebhook::record('paypal', 'unknown', 'invalid_signature_' . time(), $rawPayload, $signatureForLog, false, 'failed', 'PayPal webhook signature verification failed', 401, $webhookStartTime);

        // 📊 Log security event
        ActivityLogger::log(
            null,
            'webhook_signature_failed',
            'security',
            'warning',
            'PayPal webhook signature verification failed from IP: ' . $requestIP,
            [
                'ip_address' => $requestIP,
                'user_agent' => $requestUserAgent,
                'provider' => 'paypal',
                'transmission_id' => $paypalHeaders['transmission_id']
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

    $event = json_decode($rawPayload, true);

    if (json_last_error() !== JSON_ERROR_NONE || !is_array($event)) {
        InboundWebhook::record('paypal', 'unknown', 'invalid_json_' . time(), $rawPayload, $signatureForLog, true, 'failed', 'Invalid JSON: ' . json_last_error_msg(), 400, $webhookStartTime);

        http_response_code(400);
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Invalid JSON payload']);
        exit;
    }

    // 🔍 Extract event metadata
    $eventType = $event['event_type'] ?? 'unknown';
    $eventID = $event['id'] ?? null;

    if (!is_string($eventID) || $eventID === '' || !is_string($eventType)) {
        InboundWebhook::record('paypal', 'unknown', 'missing_id', $rawPayload, $signatureForLog, true, 'failed', 'Event identifier or type missing', 400, $webhookStartTime);

        http_response_code(400);
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Invalid event']);
        exit;
    }

    // ========================================================================
    // ⚙️ Act on the event once (see InboundWebhook)
    // ========================================================================

    InboundWebhook::process('paypal', $eventType, $eventID, $rawPayload, $signatureForLog,
        static fn (): array => PayPalProvider::handleWebhookEvent($event),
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
        'PayPal webhook endpoint exception: ' . $e->getMessage(),
        [
            'exception' => get_class($e),
            'file' => $e->getFile(),
            'line' => $e->getLine(),
            'provider' => 'paypal'
        ]
    );

    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'Internal server error']);
}

