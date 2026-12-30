<?php
/**
 * ============================================================================
 * ⏰ SIGNula - Regular tidy-up, for hosts without scheduled events
 * ============================================================================
 *
 * The database normally does these jobs itself with scheduled events. Many
 * shared hosts do not let the database user create them (and on others the
 * event scheduler is switched off), so this does the same work from cron:
 *
 *     0 * * * * php /path/to/web/public_html/cron/maintenance.php
 *
 * Command line only, so there is no web address to protect and no token.
 * Running it as well as the events does no harm, and neither does running it
 * more often than hourly.
 *
 * Keep the list in step with the CREATE EVENT statements in _database/.
 *
 * Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
 *
 * @package    SIGNula
 * @subpackage Cron
 * ============================================================================
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '_config' . DIRECTORY_SEPARATOR . 'config.php';
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'utils' . DIRECTORY_SEPARATOR . 'LogRetention.php';
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'payments' . DIRECTORY_SEPARATOR . 'SubscriptionRenewals.php';

// One job per event, under the event's own name
$jobs = [
    'cleanup_rate_limits' =>
        "DELETE FROM tblRateLimits WHERE windowEnd < DATE_SUB(NOW(), INTERVAL 24 HOUR) AND isBlocked = 0",
    'cleanup_api_key_usage' =>
        "DELETE FROM tblAPIKeyUsage WHERE requestedAt < DATE_SUB(NOW(), INTERVAL (
             SELECT settingValue FROM tblSettings WHERE settingKey = 'api_keys.usage_log_retention_days') DAY)",
    'expire_api_keys' =>
        "UPDATE tblAPIKeys SET isActive = 0, revokedAt = NOW(), revokedReason = 'Automatically expired'
         WHERE expiresAt IS NOT NULL AND expiresAt < NOW() AND isActive = 1",
    'evt_cleanup_webhook_deliveries' =>
        "DELETE FROM tblWebhookDeliveries
         WHERE createdAt < DATE_SUB(NOW(), INTERVAL 30 DAY) AND status IN ('delivered', 'failed')",
    'evt_cleanup_inbound_webhooks' =>
        "DELETE FROM tblInboundWebhooks
         WHERE createdAt < DATE_SUB(NOW(), INTERVAL 90 DAY) AND status IN ('processed', 'ignored', 'duplicate')",
    'evt_mark_subscriptions_past_due' =>
        "UPDATE tblSubscriptions SET subscriptionStatus = 'past_due', updatedAt = NOW()
         WHERE subscriptionStatus = 'active' AND nextBillingDate IS NOT NULL
           AND nextBillingDate < CURDATE() AND autoRenew = 1
           AND tierID NOT IN (" . SubscriptionRenewals::FREE_TIERS_SQL . ")",
    'evt_mark_invoices_overdue' =>
        "UPDATE tblInvoices SET status = 'overdue', updatedAt = NOW()
         WHERE status IN ('issued', 'sent') AND dueDate IS NOT NULL AND dueDate < CURDATE()",
    'evt_cleanup_billing_schedule' =>
        "DELETE FROM tblBillingSchedule
         WHERE createdAt < DATE_SUB(NOW(), INTERVAL 90 DAY) AND status IN ('completed', 'skipped')",
    'evt_archive_old_usage_records' =>
        "DELETE FROM tblUsageRecords WHERE isProcessed = 1 AND recordedAt < DATE_SUB(NOW(), INTERVAL COALESCE((
             SELECT CAST(settingValue AS UNSIGNED) FROM tblSettings
             WHERE settingKey = 'billing.usage.retention_days' LIMIT 1), 365) DAY)",
    'cleanup_ip_reputation_cache' =>
        "DELETE FROM tblIPReputationCache WHERE expiresAt < NOW()",
    'cleanup_expired_ip_blocks' =>
        "UPDATE tblBlockedIPs SET isActive = FALSE
         WHERE blockType IN ('temporary', 'auto') AND expiresAt IS NOT NULL AND expiresAt < NOW() AND isActive = TRUE",
    'cleanup_session_fingerprints' =>
        "DELETE FROM tblSessionFingerprints WHERE lastValidatedAt < DATE_SUB(NOW(), INTERVAL 7 DAY)",
    'reset_circuit_breakers' =>
        "UPDATE tblCircuitBreaker SET circuitState = 'half_open', failureCount = 0, stateChangedAt = NOW()
         WHERE circuitState = 'open' AND lastFailureAt < DATE_SUB(NOW(), INTERVAL 5 MINUTE)",
    'cleanup_jwt_tokens' =>
        "DELETE FROM tblRevokedTokens WHERE expiresAt < NOW()",
    // Error log (#186): rows older than logs.error.retention_days, but none
    // written before logs.error.retention_from (older rows are the owner's
    // decision). Either setting missing, or days below 1: nothing is deleted.
    'cleanup_error_log' =>
        "DELETE e FROM tblErrorLog e
           JOIN tblSettings d ON d.settingKey = 'logs.error.retention_days'
           JOIN tblSettings f ON f.settingKey = 'logs.error.retention_from'
          WHERE CAST(d.settingValue AS SIGNED) >= 1
            AND f.settingValue REGEXP '^20[0-9]{2}-[0-9]{2}-[0-9]{2}'
            AND e.createdAt >= f.settingValue
            AND e.createdAt < DATE_SUB(NOW(), INTERVAL CAST(d.settingValue AS SIGNED) DAY)",
];

$failed = 0;
foreach ($jobs as $name => $sql) {
    try {
        Database::query($sql);
    } catch (\Throwable $e) {
        // One job failing (say, a table not added yet) must not stop the rest
        $failed++;
        fwrite(STDERR, $name . ': ' . LogScrubber::text($e->getMessage(), true) . PHP_EOL);
    }
}

// Plans whose time is up, trials included (the rule is in SubscriptionRenewals)
try {
    $jobs['subscription_expiry'] = '';
    echo 'plans ended: ' . SubscriptionRenewals::expireOverdue(null, 100000) . PHP_EOL;
} catch (\Throwable $e) {
    $failed++;
    fwrite(STDERR, 'subscription_expiry: ' . LogScrubber::text($e->getMessage(), true) . PHP_EOL);
}

// Log files (#186): dated files older than a year
try {
    $jobs['log_files'] = '';
    echo 'log files deleted: ' . LogRetention::files(LOGS_DIR) . PHP_EOL;
} catch (\Throwable $e) {
    $failed++;
    fwrite(STDERR, 'log_files: ' . $e->getMessage() . PHP_EOL);
}

// Activity and security logs (#186): delete what the privacy page says is due
try {
    $jobs['log_retention'] = '';
    $gone = LogRetention::database();
    echo "log rows deleted: {$gone['activity']} activity, {$gone['security']} security, {$gone['alerts']} security alerts, {$gone['keyAudit']} API key audit" . PHP_EOL;
} catch (\Throwable $e) {
    $failed++;
    fwrite(STDERR, 'log_retention: ' . LogScrubber::text($e->getMessage(), true) . PHP_EOL);
}

// App logout: retry what is waiting (cron/logout-delivery.php does it more
// often) and drop old records
try {
    LogoutService::deliverDue();
    LogoutService::purge();
} catch (\Throwable $e) {
    $failed++;
    $jobs['app_logout'] = '';
    fwrite(STDERR, 'app_logout: ' . $e->getMessage() . PHP_EOL);
}

// The age rule (#170): close withdrawn accounts, end approvals that are no
// longer needed, and drop parents' records and e-mails that are finished with
try {
    $jobs['age_rule'] = '';
    if (AgeCleanup::run()['errors'] > 0) {
        $failed++;
        fwrite(STDERR, 'age_rule: a step failed (see the error log)' . PHP_EOL);
    } else {
        // The age rule's switch-on page asks whether this job runs
        CronRuns::record('maintenance');
    }
} catch (\Throwable $e) {
    $failed++;
    fwrite(STDERR, 'age_rule: ' . $e->getMessage() . PHP_EOL);
}

echo (count($jobs) - $failed) . ' of ' . count($jobs) . ' jobs done' . PHP_EOL;
exit($failed === 0 ? 0 : 1);
