<?php
/**
 * ============================================================================
 * ⏱️ When each scheduled job last got through
 * ============================================================================
 *
 * Each cron job notes the time when it finishes its work, so an administrator
 * can see that it is scheduled (/admin/age-rule, #170; /admin/payments/setup,
 * #220). Rows in tblSettings, in UTC: the last time, and the one before it (one
 * run could have been made by hand). It says the job ran, not that every step
 * worked.
 *
 * Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
 *
 * @package SIGNula
 * ============================================================================
 */

// 🚫 Prevent direct access
if (!defined('SIGNULA_INIT')) {
    http_response_code(403);
    die('Direct access not permitted');
}

final class CronRuns
{
    private const PREFIX = 'cron.last_run.';
    private const PREVIOUS = 'cron.previous_run.';

    /** Never makes the job fail: the work has already been done */
    public static function record(string $job): void
    {
        try {
            Database::query(
                "INSERT INTO tblSettings (settingCategory, settingKey, settingValue, isEditable, description)
                 SELECT 'system', ?, t.settingValue, 0, 'The time this scheduled job got through before the last one (UTC).'
                   FROM (SELECT settingValue FROM tblSettings WHERE settingKey = ?) AS t
                 ON DUPLICATE KEY UPDATE settingValue = VALUES(settingValue)",
                [self::PREVIOUS . $job, self::PREFIX . $job],
                'ss'
            );
            Database::query(
                "INSERT INTO tblSettings (settingCategory, settingKey, settingValue, isEditable, description)
                 VALUES ('system', ?, ?, 0, 'When this scheduled job last got through (UTC). Written by the job.')
                 ON DUPLICATE KEY UPDATE settingValue = VALUES(settingValue)",
                [self::PREFIX . $job, gmdate('Y-m-d H:i:s')],
                'ss'
            );
        } catch (\Throwable $e) {
            app_log('CronRuns::record: ' . get_class($e));
        }
    }

    /** @return int|null when the job last got through; null if never recorded */
    public static function lastRun(string $job): ?int
    {
        return self::read(self::PREFIX . $job);
    }

    /** @return int|null the time before the last one; null if it has not run twice */
    public static function previousRun(string $job): ?int
    {
        return self::read(self::PREVIOUS . $job);
    }

    private static function read(string $key): ?int
    {
        $row = Database::fetchOne('SELECT settingValue FROM tblSettings WHERE settingKey = ?', [$key], 's');
        $at = strtotime(((string) ($row['settingValue'] ?? '')) . ' UTC');

        return $row === null || $at === false ? null : $at;
    }
}
