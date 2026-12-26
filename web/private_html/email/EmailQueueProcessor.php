<?php
/**
 * ============================================================================
 * 📧 SIGNula - Email Queue Processor
 * ============================================================================
 *
 * Purpose: Process queued emails and send via configured providers
 * PHP Version: 8.3+
 *
 * Features:
 * - Processes emails from tblEmailQueue
 * - Provider priority system (API > SMTP fallback)
 * - Automatic retry with exponential backoff
 * - Batch processing support
 * - Status tracking and logging
 * - Dead letter queue for permanent failures
 *
 * Usage:
 * - Run via cron job: php /path/to/EmailQueueProcessor.php
 * - Run via web: include and call EmailQueueProcessor::process()
 *
 * @package    SIGNula
 * @subpackage Email
 * @version    1.0.0
 * ============================================================================
 */

// 🚫 Prevent direct access (unless called from CLI)
if (!defined('SIGNULA_INIT') && php_sapi_name() !== 'cli') {
    http_response_code(403);
    die('Direct access not permitted');
}

// 📚 Require email providers (conditionally — some providers may not be available)
// @see web/private_html/email/providers/ for available provider implementations
$providersDir = __DIR__ . DIRECTORY_SEPARATOR . 'providers' . DIRECTORY_SEPARATOR;

// 🔄 Load base provider interface/abstract class first
if (file_exists($providersDir . 'EmailProvider.php')) {
    require_once $providersDir . 'EmailProvider.php';
}

// 📧 Load available provider implementations
// Each provider is loaded only if its file exists (graceful degradation)
$providerFiles = [
    'MicrosoftGraphEmailProvider.php',
    'GmailAPIEmailProvider.php',
    'SMTPEmailProvider.php',
    'SendGridEmailProvider.php',
    'MailgunEmailProvider.php',
    'AmazonSESEmailProvider.php',
    'PostmarkEmailProvider.php',
];

foreach ($providerFiles as $providerFile) {
    $providerPath = $providersDir . $providerFile;
    if (file_exists($providerPath)) {
        require_once $providerPath;
    }
}

/**
 * 📧 Email Queue Processor
 *
 * Processes queued emails and sends them via configured email providers.
 */
class EmailQueueProcessor
{
    /**
     * @var string[] Columns the sender reads or writes. If one is missing it
     * must send nothing: a message delivered but not marked sent goes out again
     * on every run (#192).
     */
    private const COLUMNS = [
        'emailID', 'recipientEmail', 'subject', 'bodyHTML', 'bodyText', 'fromEmail', 'fromName',
        'replyToEmail', 'priority', 'status', 'scheduledAt', 'createdAt', 'sentAt', 'lastAttemptAt',
        'attemptCount', 'maxAttempts', 'lastError', 'provider', 'providerMessageID',
    ];

    /** SQL for this database's sender lock name (lock names are server-wide) */
    private const LOCK_NAME = "CONCAT('signula_mail_', MD5(DATABASE()))";

    /** Setting that says when the running sender last started on a message */
    private const HEARTBEAT = 'email.queue.sender_heartbeat';

    /** Seconds without progress after which a running sender counts as stuck */
    private const STUCK_AFTER = 900;

    /** Longest error text kept, in characters */
    private const ERROR_LENGTH = 1000;

    /**
     * @var int Batch size for processing
     */
    private const BATCH_SIZE = 10;

    /**
     * @var array Available email providers (in priority order)
     */
    private array $providers = [];

    /**
     * @var bool Verbose output flag
     */
    private bool $verbose = false;

    /**
     * 🏗️ Constructor
     *
     * @param bool $verbose Enable verbose output
     */
    public function __construct(bool $verbose = false)
    {
        $this->verbose = $verbose;
        $this->loadProviders();
    }

    // ========================================================================
    // ⚙️ INITIALIZATION
    // ========================================================================

    /**
     * 📋 Load Email Providers
     *
     * Loads and initializes all configured email providers in priority order.
     */
    private function loadProviders(): void
    {
        // 🔍 Get preferred provider from settings
        $preferredProvider = getSetting('email.provider', 'microsoft_graph');

        // 📋 Load providers in priority order (only if their class exists)
        // Some providers may not be installed/available
        $providerClasses = [];
        if (class_exists('MicrosoftGraphEmailProvider')) {
            $providerClasses['microsoft_graph'] = MicrosoftGraphEmailProvider::class;
        }
        if (class_exists('GmailAPIEmailProvider')) {
            $providerClasses['gmail_api'] = GmailAPIEmailProvider::class;
        }
        if (class_exists('SendGridEmailProvider')) {
            $providerClasses['sendgrid'] = SendGridEmailProvider::class;
        }
        if (class_exists('MailgunEmailProvider')) {
            $providerClasses['mailgun'] = MailgunEmailProvider::class;
        }
        if (class_exists('AmazonSESEmailProvider')) {
            $providerClasses['amazon_ses'] = AmazonSESEmailProvider::class;
        }
        if (class_exists('PostmarkEmailProvider')) {
            $providerClasses['postmark'] = PostmarkEmailProvider::class;
        }
        if (class_exists('SMTPEmailProvider')) {
            $providerClasses['smtp'] = SMTPEmailProvider::class;
        }

        // 🔝 Add preferred provider first
        if (isset($providerClasses[$preferredProvider])) {
            $provider = new $providerClasses[$preferredProvider]();
            if ($provider->isConfigured()) {
                $this->providers[] = $provider;
                $this->log("✅ Loaded preferred provider: {$provider->getProviderName()}");
            }
        }

        // 📋 Add remaining providers as fallbacks
        foreach ($providerClasses as $key => $class) {
            if ($key === $preferredProvider) {
                continue; // Skip - already added as preferred
            }

            $provider = new $class();
            if ($provider->isConfigured()) {
                $this->providers[] = $provider;
                $this->log("✅ Loaded fallback provider: {$provider->getProviderName()}");
            }
        }

        // ⚠️ No providers configured
        if (empty($this->providers)) {
            $this->log("⚠️ WARNING: No email providers configured!");
        }
    }

    /**
     * Names of the providers whose settings are filled in, in the order they
     * would be tried. Being listed does not prove that mail is delivered.
     *
     * @return string[]
     */
    public function configuredProviders(): array
    {
        return array_map(static fn (EmailProvider $p): string => $p->getProviderName(), $this->providers);
    }

    // ========================================================================
    // 📧 QUEUE PROCESSING
    // ========================================================================

    /**
     * 🔄 Process Email Queue
     *
     * Processes pending emails from the queue.
     *
     * @param int|null $limit Maximum number of emails to process (null = use batch size)
     * @return array Processing statistics. 'busy' is true when another sender
     *               was running; 'error' says why the queue could not be worked,
     *               including a running sender that has stopped making progress.
     */
    public function process(?int $limit = null): array
    {
        $startTime = microtime(true);
        $limit = $limit ?? self::BATCH_SIZE;

        $this->log("\n" . str_repeat('=', 60));
        $this->log("📧 Email Queue Processor Started");
        $this->log(str_repeat('=', 60));
        $this->log("Timestamp: " . date('Y-m-d H:i:s'));
        $this->log("Batch Size: $limit");
        $this->log("Providers: " . count($this->providers));

        // 📊 Statistics
        $stats = [
            'processed' => 0,
            'sent' => 0,
            'failed' => 0,
            'retried' => 0,
            'dead_letter' => 0,
            'duration' => 0,
            'busy' => false,
            'error' => null
        ];

        $locked = false;

        try {
            // 🔒 One sender at a time: two would both send the same messages.
            //    The server frees the lock by itself if this process dies.
            $locked = (int) (Database::fetchOne('SELECT GET_LOCK(' . self::LOCK_NAME . ', 0) AS got')['got'] ?? 0) === 1;
            if (!$locked) {
                $this->log("⏳ Another sender is running; nothing done.");
                $stats['busy'] = true;
                $stats['error'] = $this->stuckSender();
                return $stats;
            }

            $this->checkQueueTable();

            // 🔍 Get pending emails from queue
            $pendingEmails = $this->getPendingEmails($limit);

            $this->log("\n📬 Found " . count($pendingEmails) . " emails to process");

            // 📧 Process each email
            foreach ($pendingEmails as $queueItem) {
                $this->beat();

                // One message must never end the batch (#192)
                try {
                    $this->processOne($queueItem, $stats);
                } catch (Throwable $e) {
                    $this->recordBrokenMessage((int) $queueItem['emailID'], $e);
                    $stats['failed']++;
                }
            }

        } catch (Throwable $e) {
            $stats['error'] = $e->getMessage();
            $this->log("\n❌ FATAL ERROR: " . $e->getMessage());
            error_log("Email queue processor error: " . $e->getMessage());
        } finally {
            if ($locked) {
                try {
                    Database::query('DELETE FROM tblSettings WHERE settingKey = ?', [self::HEARTBEAT], 's');
                } catch (Throwable $e) {
                    error_log("Email queue processor could not clear its heartbeat: " . $e->getMessage());
                }
                try {
                    Database::query('SELECT RELEASE_LOCK(' . self::LOCK_NAME . ')');
                } catch (Exception $e) {
                    // The connection is gone, and the lock with it
                    error_log("Email queue processor could not release its lock: " . $e->getMessage());
                }
            }
        }

        // 📊 Calculate duration
        $stats['duration'] = round(microtime(true) - $startTime, 2);

        // 📝 Summary
        $this->log("\n" . str_repeat('=', 60));
        $this->log("📊 Processing Summary");
        $this->log(str_repeat('=', 60));
        $this->log("Processed: {$stats['processed']}");
        $this->log("Sent: {$stats['sent']}");
        $this->log("Failed: {$stats['failed']}");
        $this->log("Retried: {$stats['retried']}");
        $this->log("Dead Letter: {$stats['dead_letter']}");
        $this->log("Duration: {$stats['duration']}s");
        $this->log(str_repeat('=', 60) . "\n");

        return $stats;
    }

    /**
     * 📧 Send one queued message and record what happened
     *
     * @param array $queueItem Queue row
     * @param array $stats Processing statistics, updated here
     */
    private function processOne(array $queueItem, array &$stats): void
    {
        // An administrator may have cancelled it since the list was read
        $now = Database::fetchOne(
            'SELECT status FROM tblEmailQueue WHERE emailID = ?',
            [$queueItem['emailID']],
            'i'
        );
        if (($now['status'] ?? null) !== 'pending') {
            return;
        }

        $stats['processed']++;

        $this->log("\n" . str_repeat('-', 60));
        $this->log("📧 Processing Email ID: {$queueItem['emailID']}");
        $this->log("   To: {$queueItem['recipientEmail']}");
        $this->log("   Subject: {$queueItem['subject']}");
        $this->log("   Attempts: {$queueItem['attemptCount']}");

        // 📤 Attempt to send email
        $result = $this->sendEmail($queueItem);

        if ($result['success']) {
            // ✅ Email sent successfully
            try {
                $this->markAsSent($queueItem['emailID'], $result['provider'], $result['messageId']);
            } catch (Throwable $e) {
                // It has gone: record at least that, so it is not sent again
                error_log("Email queue: message {$queueItem['emailID']} sent, details not recorded ("
                    . get_class($e) . ' ' . $e->getCode() . ')');
                Database::query("UPDATE tblEmailQueue SET status = 'sent', sentAt = NOW() WHERE emailID = ?",
                    [$queueItem['emailID']], 'i');
            }
            $stats['sent']++;
            $this->log("   ✅ Sent via {$result['provider']}");
            return;
        }

        // ❌ Email failed
        $attemptCount = $queueItem['attemptCount'] + 1;
        $error = self::cleanError($result['error']);

        if ($attemptCount >= $queueItem['maxAttempts']) {
            // 💀 Move to dead letter queue
            $this->moveToDeadLetter($queueItem['emailID'], $attemptCount, $error);
            $stats['dead_letter']++;
            $this->log("   💀 Moved to dead letter queue (max retries exceeded)");
        } else {
            // 🔄 Schedule retry
            $this->scheduleRetry($queueItem['emailID'], $attemptCount, $error);
            $stats['retried']++;
            $this->log("   🔄 Scheduled for retry (attempt {$attemptCount}/{$queueItem['maxAttempts']})");
        }

        $stats['failed']++;
        $this->log("   ❌ Error: {$error}");
    }

    /**
     * 🩹 A message could not be handled: count the try, with no text that could
     * itself be refused, so it cannot stay first in line for ever. If even this
     * fails the database is at fault, not the message, and the batch stops.
     */
    private function recordBrokenMessage(int $emailID, Throwable $e): void
    {
        // No message text: it can quote an address
        error_log("Email queue: message {$emailID} could not be handled (" . get_class($e) . ' ' . $e->getCode() . ')');

        Database::query(
            "UPDATE tblEmailQueue
             SET status = IF(attemptCount + 1 >= maxAttempts, 'failed', 'pending'),
                 scheduledAt = DATE_ADD(NOW(), INTERVAL 5 MINUTE),
                 lastAttemptAt = NOW(),
                 lastError = 'The result could not be recorded. See the error log.',
                 attemptCount = attemptCount + 1
             WHERE emailID = ? AND status = 'pending'",
            [$emailID],
            'i'
        );
    }

    /** Provider error text, made safe to store: valid UTF-8, one line, short */
    private static function cleanError(?string $error): string
    {
        $text = mb_scrub((string) $error, 'UTF-8');
        $text = trim(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $text));

        return mb_substr($text, 0, self::ERROR_LENGTH, 'UTF-8');
    }

    /** 💓 Say that this sender is still getting somewhere */
    private function beat(): void
    {
        Database::query(
            "INSERT INTO tblSettings (settingKey, settingValue, settingCategory, isSensitive)
             VALUES (?, UNIX_TIMESTAMP(), 'email', 0)
             ON DUPLICATE KEY UPDATE settingValue = VALUES(settingValue)",
            [self::HEARTBEAT],
            's'
        );
    }

    /** @return string|null Why the running sender counts as stuck, or null */
    private function stuckSender(): ?string
    {
        $row = Database::fetchOne(
            'SELECT UNIX_TIMESTAMP() - settingValue AS age FROM tblSettings WHERE settingKey = ?',
            [self::HEARTBEAT],
            's'
        );
        $age = (int) ($row['age'] ?? 0);

        if ($age < self::STUCK_AFTER) {
            return null;
        }

        return 'Another sender has made no progress for ' . intdiv($age, 60)
            . ' minutes and is holding the queue. End that process.';
    }

    /**
     * 🔍 Refuse to work a queue table that cannot record what was sent
     *
     * @throws RuntimeException when the table cannot be read or lacks a column
     */
    private function checkQueueTable(): void
    {
        $have = array_column(Database::fetchAll('SHOW COLUMNS FROM tblEmailQueue'), 'Field');
        $missing = array_diff(self::COLUMNS, $have);

        if ($missing !== []) {
            throw new RuntimeException('tblEmailQueue lacks the column(s) ' . implode(', ', $missing)
                . '. Nothing was sent. Run database migration 069_email_queue_columns.sql.');
        }
    }

    /**
     * 📬 Get Pending Emails
     *
     * Retrieves pending emails from queue.
     *
     * @param int $limit Maximum number to retrieve
     * @return array Pending emails
     */
    private function getPendingEmails(int $limit): array
    {
        $query = "
            SELECT *
            FROM tblEmailQueue
            WHERE status = 'pending'
              AND (scheduledAt IS NULL OR scheduledAt <= NOW())
              AND attemptCount < maxAttempts
            ORDER BY priority ASC, createdAt ASC, emailID ASC
            LIMIT ?
        ";

        return Database::fetchAll($query, [$limit], 'i');
    }

    /**
     * 📤 Send Email
     *
     * Attempts to send email using available providers.
     *
     * @param array $queueItem Queue item data
     * @return array Result with success, provider, messageId, and error
     */
    private function sendEmail(array $queueItem): array
    {
        // ⚠️ No providers available
        if (empty($this->providers)) {
            return [
                'success' => false,
                'provider' => null,
                'messageId' => null,
                'error' => 'No email providers configured'
            ];
        }

        // 📝 Prepare email data
        $emailData = [
            'to' => $queueItem['recipientEmail'],
            'subject' => $queueItem['subject'],
            'bodyText' => $queueItem['bodyText'],
            'bodyHTML' => $queueItem['bodyHTML'],
            'from' => $queueItem['fromEmail'],
            'fromName' => $queueItem['fromName'],
            'sendAsEmail' => $queueItem['sendAsEmail'] ?? null,  // Delegate mailbox for Microsoft 365/Google Workspace
            'replyTo' => $queueItem['replyToEmail'],
            'cc' => !empty($queueItem['ccRecipients']) ? json_decode($queueItem['ccRecipients'], true) : [],
            'bcc' => !empty($queueItem['bccRecipients']) ? json_decode($queueItem['bccRecipients'], true) : [],
            'attachments' => !empty($queueItem['attachments']) ? json_decode($queueItem['attachments'], true) : [],
            'userID' => $queueItem['userID'] ?? null  // For Phase 3 (delegated permissions token lookup)
        ];

        // 🔄 Try each provider in order
        $lastError = null;

        foreach ($this->providers as $provider) {
            try {
                $this->log("   🔄 Trying provider: {$provider->getProviderName()}");

                $result = $provider->send($emailData);

                if ($result['success']) {
                    return [
                        'success' => true,
                        'provider' => $provider->getProviderName(),
                        'messageId' => $result['messageId'],
                        'error' => null
                    ];
                }

                $lastError = $result['error'];
                $this->log("      ❌ Failed: {$lastError}");

            } catch (Throwable $e) {
                $lastError = $e->getMessage();
                $this->log("      ❌ Exception: {$lastError}");
            }
        }

        // ❌ All providers failed
        return [
            'success' => false,
            'provider' => null,
            'messageId' => null,
            'error' => $lastError ?? 'All email providers failed'
        ];
    }

    // ========================================================================
    // 📊 STATUS UPDATES
    // ========================================================================

    /**
     * ✅ Mark Email as Sent
     *
     * Updates queue item status to sent.
     *
     * @param int $emailID Email ID
     * @param string $provider Provider name
     * @param string|null $messageId Message ID from provider
     */
    private function markAsSent(int $emailID, string $provider, ?string $messageId): void
    {
        $query = "
            UPDATE tblEmailQueue
            SET status = 'sent',
                sentAt = NOW(),
                provider = ?,
                providerMessageID = ?,
                lastError = NULL
            WHERE emailID = ?
        ";

        Database::query(
            $query,
            // A message ID too long for its column must not leave a sent message pending
            [$provider, $messageId === null ? null : mb_substr(mb_scrub($messageId, 'UTF-8'), 0, 255, 'UTF-8'), $emailID],
            'ssi'
        );
    }

    /**
     * 🔄 Schedule Retry
     *
     * Schedules email for retry with exponential backoff.
     *
     * @param int $emailID Email ID
     * @param int $attemptCount Current attempt count
     * @param string|null $error Error message
     */
    private function scheduleRetry(int $emailID, int $attemptCount, ?string $error): void
    {
        // ⏰ Calculate next retry time (exponential backoff: 5min, 15min, 30min)
        $backoffMinutes = [5, 15, 30];
        $backoffIndex = min($attemptCount - 1, count($backoffMinutes) - 1);
        $retryDelay = $backoffMinutes[$backoffIndex];

        $query = "
            UPDATE tblEmailQueue
            SET status = 'pending',
                attemptCount = ?,
                scheduledAt = DATE_ADD(NOW(), INTERVAL ? MINUTE),
                lastAttemptAt = NOW(),
                lastError = ?
            WHERE emailID = ?
        ";

        Database::query(
            $query,
            [$attemptCount, $retryDelay, $error, $emailID],
            'iisi'
        );
    }

    /**
     * 💀 Move to Dead Letter Queue
     *
     * Moves permanently failed email to dead letter queue.
     *
     * @param int $emailID Email ID
     * @param int $attemptCount Attempts made
     * @param string|null $error Final error message
     */
    private function moveToDeadLetter(int $emailID, int $attemptCount, ?string $error): void
    {
        $query = "
            UPDATE tblEmailQueue
            SET status = 'failed',
                attemptCount = ?,
                lastAttemptAt = NOW(),
                lastError = ?
            WHERE emailID = ?
        ";

        Database::query(
            $query,
            [$attemptCount, $error, $emailID],
            'isi'
        );

        // 📝 Log to activity log
        ActivityLogger::log(
            null,
            'email_dead_letter',
            'email',
            'error',
            "Email moved to dead letter queue after {$attemptCount} failed attempts",
            [
                'email_id' => $emailID,
                'error' => $error
            ]
        );
    }

    // ========================================================================
    // 🔧 UTILITY METHODS
    // ========================================================================

    /**
     * 📝 Log Message
     *
     * Outputs log message if verbose mode enabled.
     *
     * @param string $message Message to log
     */
    private function log(string $message): void
    {
        if ($this->verbose) {
            echo $message . PHP_EOL;
        }
    }

    /**
     * 📊 Get Queue Statistics
     *
     * Returns current queue statistics.
     *
     * @return array Statistics
     */
    public static function getQueueStatistics(): array
    {
        $query = "
            SELECT
                COUNT(*) as total,
                COALESCE(SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END), 0) as pending,
                COALESCE(SUM(CASE WHEN status = 'sent' THEN 1 ELSE 0 END), 0) as sent,
                COALESCE(SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END), 0) as failed,
                COALESCE(SUM(CASE WHEN attemptCount > 0 THEN 1 ELSE 0 END), 0) as retried,
                COALESCE(SUM(CASE WHEN status = 'cancelled' THEN 1 ELSE 0 END), 0) as cancelled,
                MIN(CASE WHEN status = 'pending' THEN createdAt END) as oldest_pending,
                MAX(sentAt) as last_sent
            FROM tblEmailQueue
        ";

        $stats = Database::fetchOne($query);

        return $stats ?: [
            'total' => 0,
            'pending' => 0,
            'sent' => 0,
            'failed' => 0,
            'retried' => 0,
            'cancelled' => 0,
            'oldest_pending' => null,
            'last_sent' => null
        ];
    }

    /**
     * 🧹 Cleanup Old Emails
     *
     * Removes old sent, failed, and cancelled emails from queue (for housekeeping).
     * Pending and processing emails are never deleted regardless of age.
     *
     * @param int|null $daysOld Number of days to keep (null = use setting)
     * @return int Number of emails deleted
     *
     * @see tblSettings: email.queue.retention_days
     */
    public static function cleanupOldEmails(?int $daysOld = null): int
    {
        $retentionDays = $daysOld ?? (int) getSetting('email.queue.retention_days', 30);

        $query = "
            DELETE FROM tblEmailQueue
            WHERE status IN ('sent', 'failed', 'cancelled')
              AND createdAt < DATE_SUB(NOW(), INTERVAL ? DAY)
        ";

        $result = Database::query($query, [$retentionDays], 'i');
        $deleted = $result ? Database::getAffectedRows() : 0;

        if ($deleted > 0 && class_exists('ActivityLogger')) {
            ActivityLogger::log(
                userID: null,
                activityType: 'email_queue_cleanup',
                category: 'email',
                severity: 'info',
                description: "Cleaned up {$deleted} old emails (retention: {$retentionDays} days)"
            );
        }

        return $deleted;
    }

    /**
     * 🔄 Retry Failed Emails
     *
     * Re-queues permanently failed emails for another round of attempts.
     * Useful when an SMTP configuration issue has been fixed.
     *
     * @param int $maxAdditionalRetries Attempts each message gets this time
     * @return array ['requeued' => int, 'skipped' => int, 'error' => string if it failed]
     */
    public static function retryFailed(int $maxAdditionalRetries = 3): array
    {
        $result = ['requeued' => 0, 'skipped' => 0];

        try {
            $failedEmails = Database::fetchAll(
                "SELECT emailID FROM tblEmailQueue WHERE status = 'failed' ORDER BY createdAt DESC LIMIT 100",
                [],
                ''
            );

            foreach ($failedEmails as $email) {
                Database::query(
                    "UPDATE tblEmailQueue
                     SET status = 'pending',
                         scheduledAt = DATE_ADD(NOW(), INTERVAL 60 SECOND),
                         attemptCount = 0,
                         maxAttempts = ?
                     WHERE emailID = ? AND status = 'failed'",
                    [$maxAdditionalRetries, $email['emailID']],
                    'ii'
                );

                if (Database::getAffectedRows() > 0) {
                    $result['requeued']++;
                } else {
                    $result['skipped']++;
                }
            }

            if ($result['requeued'] > 0 && class_exists('ActivityLogger')) {
                ActivityLogger::log(
                    userID: null,
                    activityType: 'email_queue_retry',
                    category: 'email',
                    severity: 'info',
                    description: "Re-queued {$result['requeued']} failed emails for retry"
                );
            }

        } catch (Exception $e) {
            if (class_exists('ErrorLogger')) {
                ErrorLogger::logError('Exception', 'Failed to retry emails: ' . $e->getMessage(), $e->getFile(), $e->getLine());
            }
            $result['error'] = $e->getMessage();
        }

        return $result;
    }

    /**
     * ❌ Cancel a Queued Email
     *
     * Sets a pending email's status to 'cancelled'. Cannot cancel emails
     * that are already processing, sent, or failed.
     *
     * @param int $emailID The queued email's ID
     * @return bool Whether the cancellation was successful
     */
    public static function cancelEmail(int $emailID): bool
    {
        try {
            Database::query(
                "UPDATE tblEmailQueue SET status = 'cancelled' WHERE emailID = ? AND status = 'pending'",
                [$emailID],
                'i'
            );

            return Database::getAffectedRows() > 0;

        } catch (Exception $e) {
            if (class_exists('ErrorLogger')) {
                ErrorLogger::logError('Exception', 'Failed to cancel email: ' . $e->getMessage(), $e->getFile(), $e->getLine());
            }
            return false;
        }
    }
}

// ✅ EmailQueueProcessor class loaded successfully

// ========================================================================
// 🖥️ CLI EXECUTION
// ========================================================================

// 🔍 Check if running from command line
if (php_sapi_name() === 'cli' && !defined('SIGNULA_INIT')) {
    // 🚀 Bootstrap application
    require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '_config' . DIRECTORY_SEPARATOR . 'config.php';

    // 📝 Parse command line arguments
    $options = getopt('v', ['verbose', 'limit:', 'cleanup:']);

    $verbose = isset($options['v']) || isset($options['verbose']);
    $limit = isset($options['limit']) ? (int)$options['limit'] : null;
    $cleanup = isset($options['cleanup']) ? (int)$options['cleanup'] : null;

    // 🧹 Cleanup mode
    if ($cleanup !== null) {
        echo "🧹 Cleaning up emails older than $cleanup days...\n";
        $deleted = EmailQueueProcessor::cleanupOldEmails($cleanup);
        echo "✅ Deleted $deleted old emails\n";
        exit(0);
    }

    // 📧 Process queue
    $processor = new EmailQueueProcessor($verbose);
    $stats = $processor->process($limit);

    // 🚪 Exit with appropriate code
    exit($stats['error'] !== null ? 2 : ($stats['failed'] > 0 ? 1 : 0));
}
