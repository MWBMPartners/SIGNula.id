<?php
/**
 * ============================================================================
 * 🔵 SIGNula - Stripe Inbound Webhook Receiver
 * ============================================================================
 *
 * Purpose: Receive and process webhook events from Stripe
 * PHP Version: 8.3+
 *
 * This endpoint is publicly accessible (no auth required) — Stripe sends
 * POST requests here when payment events occur. All requests are verified
 * using Stripe's webhook signature (HMAC-SHA256) before processing.
 *
 * Webhook URL: https://account.signula.id/webhooks/stripe
 *
 * Handled Events:
 * - checkout.session.completed → Complete payment + create subscription
 * - payment_intent.succeeded → Complete one-off payment
 * - payment_intent.payment_failed → Mark payment as failed
 * - invoice.paid → Renew subscription
 * - customer.subscription.updated → Update subscription status
 * - customer.subscription.deleted → Cancel subscription
 * - charge.refunded → Process refund
 *
 * @see https://docs.stripe.com/webhooks (Stripe Webhook Documentation)
 * @see https://docs.stripe.com/webhooks/signatures (Signature Verification)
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
// @see https://www.php.net/manual/en/function.dirname.php
$configPath = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '_config' . DIRECTORY_SEPARATOR . 'config.php';
if (!file_exists($configPath)) {
    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'Configuration unavailable']);
    exit;
}
require_once $configPath;

// 📚 Load required classes
require_once SIGNULA_ROOT . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'payments' . DIRECTORY_SEPARATOR . 'StripeProvider.php';
require_once SIGNULA_ROOT . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'payments' . DIRECTORY_SEPARATOR . 'InboundWebhook.php';

// 🔒 Only accept POST requests (Stripe always sends POST)
// @see https://docs.stripe.com/webhooks#receive-event
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Content-Type: application/json');
    header('Allow: POST');
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}

// 📦 Read raw request body (must be read before any output)
// @see https://www.php.net/manual/en/wrappers.php.php
$rawPayload = file_get_contents('php://input');

// 🔍 Get the Stripe signature header
// @see https://docs.stripe.com/webhooks/signatures
$signatureHeader = $_SERVER['HTTP_STRIPE_SIGNATURE'] ?? '';

// 🌐 Capture request metadata for logging
$requestIP = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
$requestUserAgent = $_SERVER['HTTP_USER_AGENT'] ?? 'Stripe-Webhook';


try {
    // ========================================================================
    // 🔐 STEP 1: Validate request has required data
    // ========================================================================

    if (empty($rawPayload)) {
        // 🚫 Empty payload — reject immediately
        http_response_code(400);
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Empty request body']);
        exit;
    }

    if (empty($signatureHeader)) {
        // 🚫 No signature header — reject (possible non-Stripe request)
        // 📥 Log the unsigned request for security auditing
        InboundWebhook::record('stripe', 'unknown', 'missing_signature', $rawPayload, '', false, 'failed', 'Missing Stripe-Signature header', 400, $webhookStartTime);

        http_response_code(400);
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Missing Stripe-Signature header']);
        exit;
    }

    // ========================================================================
    // 🔐 STEP 2: Verify webhook signature
    // ========================================================================

    // 🔑 Verify the webhook signature using StripeProvider
    $signatureValid = StripeProvider::verifyWebhookSignature($rawPayload, $signatureHeader);

    if (!$signatureValid) {
        // 🚫 Invalid signature — potential tampering or misconfigured secret
        InboundWebhook::record('stripe', 'unknown', 'invalid_signature', $rawPayload, $signatureHeader, false, 'failed', 'Webhook signature verification failed', 401, $webhookStartTime);

        // 📊 Log security event
        ActivityLogger::log(
            null,
            'webhook_signature_failed',
            'security',
            'warning',
            'Stripe webhook signature verification failed from IP: ' . $requestIP,
            [
                'ip_address' => $requestIP,
                'user_agent' => $requestUserAgent,
                'provider' => 'stripe'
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
        // 🚫 Invalid JSON payload
        InboundWebhook::record('stripe', 'unknown', 'invalid_json', $rawPayload, $signatureHeader, true, 'failed', 'Invalid JSON: ' . json_last_error_msg(), 400, $webhookStartTime);

        http_response_code(400);
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Invalid JSON payload']);
        exit;
    }

    // 🔍 Extract event metadata
    $eventType = $event['type'] ?? 'unknown';
    $eventID = $event['id'] ?? null;

    if (!is_string($eventID) || $eventID === '' || !is_string($eventType)) {
        InboundWebhook::record('stripe', 'unknown', 'missing_id', $rawPayload, $signatureHeader, true, 'failed', 'Event identifier or type missing', 400, $webhookStartTime);

        http_response_code(400);
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Invalid event']);
        exit;
    }

    // ========================================================================
    // ⚙️ Act on the event once (see InboundWebhook)
    // ========================================================================

    InboundWebhook::process('stripe', $eventType, $eventID, $rawPayload, $signatureHeader,
        static fn (): array => StripeProvider::handleWebhookEvent($event),
        $webhookStartTime
    );

} catch (\Throwable $e) {
    // ========================================================================
    // 🚨 STEP 8: Handle unexpected errors
    // ========================================================================

    $processingTimeMs = (int) ((hrtime(true) - $webhookStartTime) / 1_000_000);

    // 📊 Log the exception
    ActivityLogger::log(
        null,
        'webhook_exception',
        'payment',
        'critical',
        'Stripe webhook endpoint exception: ' . $e->getMessage(),
        [
            'exception' => get_class($e),
            'file' => $e->getFile(),
            'line' => $e->getLine(),
            'provider' => 'stripe'
        ]
    );

    // 🔄 Return 500 so Stripe will retry
    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'Internal server error']);
}

