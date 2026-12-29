<?php
/**
 * ============================================================================
 * 🔗 SIGNula - Email Webhook Handler
 * ============================================================================
 *
 * Purpose: Process webhook callbacks from email providers
 * PHP Version: 8.3+
 *
 * Features:
 * - SendGrid webhook processing
 * - Mailgun webhook processing
 * - Postmark webhook processing
 * - Amazon SES SNS notifications
 * - Event processing (delivered, bounced, opened, clicked, complained)
 * - Signature verification
 * - Automatic database updates
 *
 * @package    SIGNula
 * @subpackage Email
 * @version    1.0.0
 * ============================================================================
 */

// 🚫 Prevent direct access
if (!defined('SIGNULA_INIT')) {
    http_response_code(403);
    die('Direct access not permitted');
}

// 📚 Require dependencies
require_once __DIR__ . DIRECTORY_SEPARATOR . 'EmailTracker.php';

/**
 * 🔗 Email Webhook Handler
 *
 * Processes webhook callbacks from email service providers.
 */
class EmailWebhookHandler
{
    /**
     * @var string Provider name
     */
    private string $provider;

    /**
     * @var array Webhook data
     */
    private array $data;

    /**
     * @var bool Verbose logging
     */
    private bool $verbose = false;

    /**
     * 🏗️ Constructor
     *
     * @param string $provider Provider name
     * @param array $data Webhook data
     * @param bool $verbose Enable verbose logging
     */
    public function __construct(string $provider, array $data, bool $verbose = false)
    {
        $this->provider = $provider;
        $this->data = $data;
        $this->verbose = $verbose;
    }

    // ========================================================================
    // 🔐 WEBHOOK VERIFICATION
    // ========================================================================

    /**
     * ✅ Verify Webhook Signature
     *
     * Verifies that webhook is from the claimed provider.
     *
     * @param array $headers Request headers
     * @param string $rawBody Raw request body
     * @return bool True if signature is valid
     */
    public function verifySignature(array $headers, string $rawBody): bool
    {
        try {
            switch ($this->provider) {
                case 'sendgrid':
                    return $this->verifySendGridSignature($headers, $rawBody);

                case 'mailgun':
                    return $this->verifyMailgunSignature($this->data);

                case 'postmark':
                    return $this->verifyPostmarkPassword($headers);

                case 'amazon_ses':
                    // Amazon's message signature is not checked yet, so
                    // nothing from it is accepted
                    return false;

                default:
                    $this->log("❌ Unknown provider, refused");
                    return false;
            }

        } catch (Exception $e) {
            $this->log("❌ Signature verification failed: " . $e->getMessage());
            return false;
        }
    }

    /**
     * 🔐 SendGrid signs timestamp + body with ECDSA; the setting holds the
     * public "verification key" it shows for the event webhook.
     *
     * @param array $headers Headers
     * @param string $rawBody Raw body
     * @return bool Valid signature (false when no key is set)
     */
    private function verifySendGridSignature(array $headers, string $rawBody): bool
    {
        $key = trim((string) getSetting('email.sendgrid.webhook_public_key', ''));
        $headers = array_change_key_case($headers, CASE_LOWER);
        $signature = base64_decode((string) ($headers['x-twilio-email-event-webhook-signature'] ?? ''), true);
        $timestamp = (string) ($headers['x-twilio-email-event-webhook-timestamp'] ?? '');

        if ($key === '' || $signature === false || $signature === '' || $timestamp === '') {
            return false;
        }

        $publicKey = openssl_pkey_get_public(
            "-----BEGIN PUBLIC KEY-----\n" . chunk_split($key, 64, "\n") . "-----END PUBLIC KEY-----\n"
        );

        return $publicKey !== false
            && openssl_verify($timestamp . $rawBody, $signature, $publicKey, OPENSSL_ALGO_SHA256) === 1;
    }

    /**
     * 🔐 Verify Mailgun Signature
     *
     * @param array $data Webhook data
     * @return bool Valid signature (false when no key is set)
     */
    private function verifyMailgunSignature(array $data): bool
    {
        $signingKey = (string) getSetting('email.mailgun.webhook_signing_key', '');
        $given = $data['signature'] ?? null;

        if ($signingKey === '' || !is_array($given)
            || !is_string($given['token'] ?? null) || !is_string($given['signature'] ?? null)
            || !is_scalar($given['timestamp'] ?? null)
        ) {
            return false;
        }

        return hash_equals(
            hash_hmac('sha256', $given['timestamp'] . $given['token'], $signingKey),
            $given['signature']
        );
    }

    /**
     * 🔐 Postmark does not sign; give it a password in the webhook address
     * (https://name:password@...), sent as HTTP Basic sign-in.
     *
     * @param array $headers Headers
     * @return bool The password matches (false when none is set)
     */
    private function verifyPostmarkPassword(array $headers): bool
    {
        $password = (string) getSetting('email.postmark.webhook_password', '');
        $headers = array_change_key_case($headers, CASE_LOWER);
        $sent = (string) ($headers['authorization'] ?? $_SERVER['HTTP_AUTHORIZATION']
            ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');

        if ($password === '' || strncasecmp($sent, 'Basic ', 6) !== 0) {
            return false;
        }
        $pair = explode(':', (string) base64_decode(substr($sent, 6), true), 2);

        return isset($pair[1]) && hash_equals($password, $pair[1]);
    }

    // ========================================================================
    // 📨 WEBHOOK PROCESSING
    // ========================================================================

    /**
     * 🔄 Process Webhook
     *
     * Processes webhook events and updates database.
     *
     * @return array Processing result
     */
    public function process(): array
    {
        $this->log("🔗 Processing webhook from: {$this->provider}");

        try {
            $events = [];

            switch ($this->provider) {
                case 'sendgrid':
                    $events = $this->processSendGridWebhook();
                    break;

                case 'mailgun':
                    $events = $this->processMailgunWebhook();
                    break;

                case 'postmark':
                    $events = $this->processPostmarkWebhook();
                    break;

                case 'amazon_ses':
                    $events = $this->processAmazonSESWebhook();
                    break;

                default:
                    throw new RuntimeException("Unknown provider: {$this->provider}");
            }

            $this->log("✅ Processed " . count($events) . " events");

            return [
                'success' => true,
                'events_processed' => count($events),
                'events' => $events
            ];

        } catch (\Throwable $e) {
            $this->log("❌ Error: " . $e->getMessage());

            return [
                'success' => false,
                'error' => $e->getMessage()
            ];
        }
    }

    /**
     * 📧 Process SendGrid Webhook
     *
     * @return array Processed events
     */
    private function processSendGridWebhook(): array
    {
        $processedEvents = [];

        // SendGrid sends array of events
        $events = $this->data;

        foreach ($events as $event) {
            if (!is_array($event)) {
                continue;
            }
            $eventType = self::text($event, 'event') ?? '';
            $email = self::text($event, 'email') ?? '';
            $messageId = self::text($event, 'sg_message_id') ?? '';

            $this->log("  📨 Event: {$eventType} for {$email}");

            // Find email in our database
            $emailRecord = $this->findEmailByProviderMessageId($messageId);
            if (!$emailRecord) {
                $this->log("  ⚠️  Email not found for message ID: {$messageId}");
                continue;
            }

            // Process event
            $this->processEvent($emailRecord['emailID'], $eventType, $event);
            $processedEvents[] = $eventType;
        }

        return $processedEvents;
    }

    /**
     * 📧 Process Mailgun Webhook
     *
     * @return array Processed events
     */
    private function processMailgunWebhook(): array
    {
        $processedEvents = [];

        $eventData = is_array($this->data['event-data'] ?? null) ? $this->data['event-data'] : [];
        $eventType = self::text($eventData, 'event') ?? '';
        $messageId = self::text($eventData, 'message', 'headers', 'message-id') ?? '';
        $recipient = self::text($eventData, 'recipient') ?? '';

        $this->log("  📨 Event: {$eventType} for {$recipient}");

        // Find email
        $emailRecord = $this->findEmailByProviderMessageId($messageId);
        if (!$emailRecord) {
            $this->log("  ⚠️  Email not found");
            return [];
        }

        // Process event
        $this->processEvent($emailRecord['emailID'], $eventType, $eventData);
        $processedEvents[] = $eventType;

        return $processedEvents;
    }

    /**
     * 📧 Process Postmark Webhook
     *
     * @return array Processed events
     */
    private function processPostmarkWebhook(): array
    {
        $processedEvents = [];

        $eventType = self::text($this->data, 'RecordType') ?? '';
        $messageId = self::text($this->data, 'MessageID') ?? '';
        $recipient = self::text($this->data, 'Recipient') ?? '';

        $this->log("  📨 Event: {$eventType} for {$recipient}");

        // Find email
        $emailRecord = $this->findEmailByProviderMessageId($messageId);
        if (!$emailRecord) {
            $this->log("  ⚠️  Email not found");
            return [];
        }

        // Process event
        $this->processEvent($emailRecord['emailID'], $eventType, $this->data);
        $processedEvents[] = $eventType;

        return $processedEvents;
    }

    /**
     * 📧 Process Amazon SES Webhook
     *
     * @return array Processed events
     */
    private function processAmazonSESWebhook(): array
    {
        $processedEvents = [];

        // SNS wraps the message
        $message = json_decode(self::text($this->data, 'Message') ?? '{}', true);
        $message = is_array($message) ? $message : [];
        $messageType = self::text($message, 'notificationType') ?? '';
        $messageId = self::text($message, 'mail', 'messageId') ?? '';

        $this->log("  📨 Event: {$messageType}");

        // Find email
        $emailRecord = $this->findEmailByProviderMessageId($messageId);
        if (!$emailRecord) {
            $this->log("  ⚠️  Email not found");
            return [];
        }

        // Process event based on type
        if ($messageType === 'Bounce') {
            $bounceType = self::text($message, 'bounce', 'bounceType') ?? 'Hard';
            $this->processEvent($emailRecord['emailID'], 'bounce', ['bounce_type' => $bounceType]);
        } elseif ($messageType === 'Complaint') {
            $this->processEvent($emailRecord['emailID'], 'complaint', $message);
        } elseif ($messageType === 'Delivery') {
            $this->processEvent($emailRecord['emailID'], 'delivered', $message);
        }

        $processedEvents[] = $messageType;

        return $processedEvents;
    }

    /**
     * The only way a value is read out of an event: text, or null when it is
     * missing or of any other shape. Every part of an event is the sender's.
     */
    private static function text(mixed $data, string|int ...$path): ?string
    {
        foreach ($path as $key) {
            if (!is_array($data)) {
                return null;
            }
            $data = $data[$key] ?? null;
        }

        return is_string($data) || is_int($data) || is_float($data) ? (string) $data : null;
    }

    /**
     * ⚙️ Process Event
     *
     * Processes a specific event type and updates database.
     *
     * @param int $emailID Email ID
     * @param string $eventType Event type
     * @param array $eventData Event data
     */
    private function processEvent(int $emailID, string $eventType, array $eventData): void
    {
        // Normalize event type across providers
        $normalizedEvent = $this->normalizeEventType($eventType);

        $this->log("    ➡️  Processing: {$normalizedEvent}");

        switch ($normalizedEvent) {
            case 'delivered':
                $this->handleDelivered($emailID);
                break;

            case 'bounce':
                $this->handleBounce($emailID, $eventData);
                break;

            case 'open':
                $this->handleOpen($emailID, $eventData);
                break;

            case 'click':
                $this->handleClick($emailID, $eventData);
                break;

            case 'complaint':
            case 'spam':
                $this->handleComplaint($emailID, $eventData);
                break;

            case 'unsubscribe':
                $this->handleUnsubscribe($emailID, $eventData);
                break;
        }
    }

    /**
     * 🔄 Normalize Event Type
     *
     * Normalizes event types across different providers.
     *
     * @param string $eventType Provider-specific event type
     * @return string Normalized event type
     */
    private function normalizeEventType(string $eventType): string
    {
        $eventType = strtolower($eventType);

        $mapping = [
            // SendGrid
            'processed' => 'delivered',
            'delivered' => 'delivered',
            'deferred' => 'deferred',
            'bounce' => 'bounce',
            'dropped' => 'dropped',
            'open' => 'open',
            'click' => 'click',
            'spamreport' => 'complaint',
            'unsubscribe' => 'unsubscribe',

            // Mailgun
            'accepted' => 'delivered',
            'rejected' => 'bounce',
            'failed' => 'bounce',
            'opened' => 'open',
            'clicked' => 'click',
            'complained' => 'complaint',
            'unsubscribed' => 'unsubscribe',

            // Postmark
            'delivery' => 'delivered',
            'spamcomplaint' => 'complaint',
            'subscriptionchange' => 'unsubscribe',

            // Amazon SES
            'delivery' => 'delivered',
            'complaint' => 'complaint'
        ];

        return $mapping[$eventType] ?? $eventType;
    }

    // ========================================================================
    // 🎯 EVENT HANDLERS
    // ========================================================================

    /**
     * ✅ Handle Delivered Event
     *
     * @param int $emailID Email ID
     */
    private function handleDelivered(int $emailID): void
    {
        Database::query(
            "UPDATE tblEmailQueue SET status = 'sent', sentAt = NOW() WHERE emailID = ?",
            [$emailID],
            'i'
        );
    }

    /**
     * ⚠️ Handle Bounce Event
     *
     * @param int $emailID Email ID
     * @param array $eventData Event data
     */
    private function handleBounce(int $emailID, array $eventData): void
    {
        // Determine bounce type
        $bounceType = $this->determineBounceType($eventData);
        $bounceReason = $this->extractBounceReason($eventData);

        // Record bounce
        EmailTracker::recordBounce($emailID, $bounceType, $bounceReason);

        $this->log("    ⚠️  Recorded {$bounceType} bounce");
    }

    /**
     * 👁️ Handle Open Event
     *
     * @param int $emailID Email ID
     * @param array $eventData Event data
     */
    private function handleOpen(int $emailID, array $eventData): void
    {
        // Get tracking token for this email
        $email = Database::fetchOne(
            "SELECT trackingToken FROM tblEmailQueue WHERE emailID = ?",
            [$emailID],
            'i'
        );

        if ($email && $email['trackingToken']) {
            $ipAddress = self::text($eventData, 'ip') ?? self::text($eventData, 'user-variables', 'ip');
            $userAgent = self::text($eventData, 'useragent') ?? self::text($eventData, 'user-agent');

            EmailTracker::recordOpen($email['trackingToken'], $ipAddress, $userAgent);
            $this->log("    👁️  Recorded open");
        }
    }

    /**
     * 🔗 Handle Click Event
     *
     * @param int $emailID Email ID
     * @param array $eventData Event data
     */
    private function handleClick(int $emailID, array $eventData): void
    {
        $email = Database::fetchOne(
            "SELECT trackingToken FROM tblEmailQueue WHERE emailID = ?",
            [$emailID],
            'i'
        );

        if ($email && $email['trackingToken']) {
            $clickedUrl = self::text($eventData, 'url') ?? '';
            $ipAddress = self::text($eventData, 'ip');
            $userAgent = self::text($eventData, 'useragent');

            EmailTracker::recordClick($email['trackingToken'], $clickedUrl, $ipAddress, $userAgent, null);
            $this->log("    🔗 Recorded click on: {$clickedUrl}");
        }
    }

    /**
     * 😠 Handle Complaint Event
     *
     * @param int $emailID Email ID
     * @param array $eventData Event data
     */
    private function handleComplaint(int $emailID, array $eventData): void
    {
        $reason = $this->extractComplaintReason($eventData);

        EmailTracker::recordComplaint($emailID, $reason);
        $this->log("    😠 Recorded complaint");
    }

    /**
     * 🚫 Handle Unsubscribe Event
     *
     * @param int $emailID Email ID
     * @param array $eventData Event data
     */
    private function handleUnsubscribe(int $emailID, array $eventData): void
    {
        $email = Database::fetchOne(
            "SELECT recipientEmail, userID FROM tblEmailQueue WHERE emailID = ?",
            [$emailID],
            'i'
        );

        if ($email) {
            EmailTracker::addToUnsubscribeList(
                $email['recipientEmail'],
                $email['userID'],
                'user_request',
                'Unsubscribed via webhook'
            );
            $this->log("    🚫 Recorded unsubscribe");
        }
    }

    // ========================================================================
    // 🔧 HELPER METHODS
    // ========================================================================

    /**
     * 🔍 Find Email by Provider Message ID
     *
     * @param string $messageId Provider message ID
     * @return array|null Email record
     */
    private function findEmailByProviderMessageId(string $messageId): ?array
    {
        // Exact matches only. The same id is written with or without <>,
        // and SendGrid adds ".filter..."/".recvd..." to the one it gave us.
        $bare = trim($messageId, " <>");
        $bare = (string) preg_replace('/\.(?:filter|recvd)[^@]*$/', '', $bare);
        if ($bare === '') {
            return null;
        }

        return Database::fetchOne(
            "SELECT * FROM tblEmailQueue WHERE providerMessageID IN (?, ?, ?) LIMIT 1",
            [$messageId, $bare, "<{$bare}>"],
            'sss'
        ) ?: null;
    }

    /**
     * 🎯 Determine Bounce Type
     *
     * @param array $eventData Event data
     * @return string Bounce type (hard, soft, transient)
     */
    private function determineBounceType(array $eventData): string
    {
        // Check various provider-specific indicators
        $type = self::text($eventData, 'type') ?? self::text($eventData, 'bounce', 'bounceType') ?? '';

        if (str_contains(strtolower($type), 'permanent') || str_contains(strtolower($type), 'hard')) {
            return 'hard';
        } elseif (str_contains(strtolower($type), 'temporary') || str_contains(strtolower($type), 'soft')) {
            return 'soft';
        }

        return 'transient';
    }

    /**
     * 📝 Extract Bounce Reason
     *
     * @param array $eventData Event data
     * @return string Bounce reason
     */
    private function extractBounceReason(array $eventData): string
    {
        return self::text($eventData, 'reason') ??
               self::text($eventData, 'bounce', 'bouncedRecipients', 0, 'diagnosticCode') ??
               self::text($eventData, 'delivery-status', 'description') ??
               'Unknown reason';
    }

    /**
     * 📝 Extract Complaint Reason
     *
     * @param array $eventData Event data
     * @return string Complaint reason
     */
    private function extractComplaintReason(array $eventData): string
    {
        return self::text($eventData, 'feedback-type') ??
               self::text($eventData, 'complaint', 'complaintFeedbackType') ??
               'Spam complaint';
    }

    /**
     * 📝 Log Message
     *
     * @param string $message Message
     */
    private function log(string $message): void
    {
        if ($this->verbose) {
            echo $message . PHP_EOL;
        }

        app_log("Webhook: " . $message);
    }
}

// ✅ EmailWebhookHandler class loaded successfully
