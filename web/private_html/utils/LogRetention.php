<?php
/**
 * ============================================================================
 * 🧹 SIGNula - Deleting old logs (#186)
 * ============================================================================
 *
 * Run by cron/maintenance.php.
 *
 * Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
 *
 * @package    SIGNula
 * @subpackage Utils
 * ============================================================================
 */

// 🚫 Prevent direct access
if (!defined('SIGNULA_INIT')) {
    http_response_code(403);
    die('Direct access not permitted');
}

final class LogRetention
{
    /**
     * Delete dated log files (LogScrubber::datedFile) whose day is more than
     * a year ago. Only names of exactly that shape are touched, so the undated
     * files written before the rule are kept.
     *
     * @return int Files deleted
     */
    public static function files(string $directory, ?\DateTimeImmutable $today = null): int
    {
        $cutoff = ($today ?? new \DateTimeImmutable('today'))->modify('-1 year')->format('Y-m-d');
        $deleted = 0;

        foreach (glob($directory . DIRECTORY_SEPARATOR . '*.log') ?: [] as $path) {
            if (preg_match('/^(?:php_errors|database_errors)-(\d{4}-\d{2}-\d{2})\.log$/', basename($path), $m) === 1
                && $m[1] < $cutoff && is_file($path) && !is_link($path) && unlink($path)) {
                $deleted++;
            }
        }

        return $deleted;
    }
}
