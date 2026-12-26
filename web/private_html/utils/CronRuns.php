<?php
/**
 * ============================================================================
 * ⏱️ When each scheduled job last got through
 * ============================================================================
 *
 * Each cron job notes the time when it finishes its work, so an administrator
 * can see that it is scheduled (/admin/age-rule, #170). One row per job in
 * tblSettings, in UTC. It says the job ran, not that every step worked.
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

    /** Never makes the job fail: the work has already been done */
    public static function record(string $job): void
    {
        try {
            Database::query(
                "INSERT INTO tblSettings (settingCategory, settingKey, settingValue, isEditable, description)
                 VALUES ('system', ?, ?, 0, 'When this scheduled job last got through (UTC). Written by the job.')
                 ON DUPLICATE KEY UPDATE settingValue = VALUES(settingValue)",
                [self::PREFIX . $job, gmdate('Y-m-d H:i:s')],
                'ss'
            );
        } catch (\Throwable $e) {
            error_log('CronRuns::record: ' . get_class($e));
        }
    }

    /** @return int|null when the job last got through; null if never recorded */
    public static function lastRun(string $job): ?int
    {
        $row = Database::fetchOne('SELECT settingValue FROM tblSettings WHERE settingKey = ?', [self::PREFIX . $job], 's');
        $at = strtotime(((string) ($row['settingValue'] ?? '')) . ' UTC');

        return $row === null || $at === false ? null : $at;
    }
}
