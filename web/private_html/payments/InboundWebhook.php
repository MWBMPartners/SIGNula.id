<?php
/**
 * ============================================================================
 * 📥 SIGNula - What every payment webhook address does after verification
 * ============================================================================
 *
 * Each address in public_html/webhooks checks the sender's signature (or token)
 * itself, then hands the event to process(). That is the one place which makes
 * sure an event is acted on once and is written to tblInboundWebhooks.
 *
 * @package    SIGNula
 * @subpackage Payments
 *
 * Copyright (c) 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
 * ============================================================================
 */

if (!defined('SIGNULA_INIT')) {
    http_response_code(403);
    die('Direct access not permitted');
}

final class InboundWebhook
{
    /** How long a delivery waits for another delivery of the same event */
    private const WAIT_SECONDS = 10;

    /**
     * Act on a VERIFIED event once, record it, and send the answer.
     *
     * Never call this for a message whose sender has not been checked.
     *
     * @param callable(): array $handler Returns ['success' => bool, 'retry' => bool, ...]
     */
    public static function process(
        string $provider,
        string $eventType,
        string $eventID,
        string $payload,
        string $signature,
        callable $handler,
        int|float $startTime
    ): void {
        // Two deliveries of one event can arrive together, so the "already
        // done?" question and the work are done while holding a named lock.
        $lock = 'wh_' . substr(hash('sha256', $provider . '|' . $eventID), 0, 60);
        $got = Database::fetchOne('SELECT GET_LOCK(?, ?) AS held', [$lock, self::WAIT_SECONDS], 'si');
        if ((int) ($got['held'] ?? 0) !== 1) {
            // Not an error to record: the provider sends it again later
            self::answer(503, ['error' => 'Busy, please retry']);
            return;
        }

        try {
            $done = Database::fetchOne(
                "SELECT webhookID FROM tblInboundWebhooks WHERE provider = ? AND eventID = ? AND status = 'processed' LIMIT 1",
                [$provider, substr($eventID, 0, 255)],
                'ss'
            );
            if ($done !== null) {
                self::record($provider, $eventType, $eventID, $payload, $signature, true, 'duplicate',
                    'Event already processed (webhookID: ' . $done['webhookID'] . ')', 200, $startTime);
                self::answer(200, ['status' => 'already_processed']);
                return;
            }

            $webhookID = self::record($provider, $eventType, $eventID, $payload, $signature, true, 'pending', null, null, $startTime);

            try {
                $result = $handler();
            } catch (\Throwable $e) {
                $result = ['success' => false, 'retry' => true, 'error' => get_class($e) . ': ' . $e->getMessage()];
            }

            if ($result['success'] ?? false) {
                Database::query(
                    "UPDATE tblInboundWebhooks SET status = 'processed', processedAt = NOW(), httpStatusReturned = 200, processingTimeMs = ? WHERE webhookID = ?",
                    [self::elapsed($startTime), $webhookID],
                    'ii'
                );
                self::answer(200, ['status' => 'processed', 'action' => $result['action'] ?? 'handled']);
                return;
            }

            // 200 stops the provider sending again for something that cannot
            // succeed; the row stays 'failed' with the payload, for a person
            $errorMsg = (string) ($result['error'] ?? $result['message'] ?? 'Unknown processing error');
            $httpStatus = ($result['retry'] ?? false) ? 500 : 200;
            Database::query(
                "UPDATE tblInboundWebhooks SET status = 'failed', errorMessage = ?, httpStatusReturned = ?, processingTimeMs = ? WHERE webhookID = ?",
                [mb_substr($errorMsg, 0, 1000), $httpStatus, self::elapsed($startTime), $webhookID],
                'siii'
            );
            ActivityLogger::log(null, 'webhook_processing_failed', 'payment', 'error',
                ucfirst($provider) . ' webhook processing failed: ' . $eventType . ' - ' . $errorMsg,
                ['event_type' => $eventType, 'event_id' => $eventID, 'provider' => $provider]);
            self::answer($httpStatus, ['status' => 'error', 'message' => 'Processing failed']);
        } finally {
            Database::fetchOne('SELECT RELEASE_LOCK(?) AS freed', [$lock], 's');
        }
    }

    /** Write one row to tblInboundWebhooks and return its number */
    public static function record(
        string $provider,
        string $eventType,
        string $eventID,
        string $payload,
        string $signature,
        bool $verified,
        string $status,
        ?string $errorMessage,
        ?int $httpStatus,
        int|float $startTime
    ): int {
        // The payload column only takes JSON, and a refused message need not be
        if ($payload === '' || json_decode($payload) === null) {
            $payload = (string) json_encode(['raw' => mb_substr($payload, 0, 20000)], JSON_INVALID_UTF8_SUBSTITUTE);
        }

        Database::query(
            "INSERT INTO tblInboundWebhooks
                (provider, eventType, eventID, payload, signature, verified, status, errorMessage, httpStatusReturned, processingTimeMs, ipAddress, userAgent)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
            [
                $provider,
                mb_substr($eventType, 0, 100),
                mb_substr($eventID, 0, 255),
                $payload,
                substr($signature, 0, 512),
                $verified ? 1 : 0,
                $status,
                $errorMessage !== null ? mb_substr($errorMessage, 0, 1000) : null,
                $httpStatus,
                self::elapsed($startTime),
                substr((string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown'), 0, 45),
                mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 500),
            ],
            'sssssissiiss'
        );

        return Database::getLastInsertId();
    }

    private static function elapsed(int|float $startTime): int
    {
        return (int) ((hrtime(true) - $startTime) / 1_000_000);
    }

    private static function answer(int $status, array $body): void
    {
        http_response_code($status);
        header('Content-Type: application/json');
        echo json_encode($body);
    }
}
