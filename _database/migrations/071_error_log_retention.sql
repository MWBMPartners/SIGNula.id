-- ============================================================================
-- SIGNula Database Migration 071
--
-- Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
-- ============================================================================
-- 🧹 How long the error log is kept (#186). cron/maintenance.php deletes rows
--    older than retention_days, but only rows written after retention_from
--    (set the first time this runs), so nothing already there is deleted.
--    Safe to run again. Runs on MySQL 8 and MariaDB.
-- ============================================================================

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `settingType`, `settingCategory`, `isSensitive`, `description`)
VALUES
    ('logs.error.retention_days', '365', 'integer', 'privacy', 0,
     'Days an error log entry is kept before cron/maintenance.php deletes it. 0 keeps everything.')
    ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `settingType`, `settingCategory`, `isSensitive`, `description`)
VALUES
    ('logs.error.retention_from', DATE_FORMAT(UTC_TIMESTAMP(), '%Y-%m-%d %H:%i:%s'), 'string', 'privacy', 0,
     'Only error log entries written from this moment (UTC) are ever deleted. Empty it to delete nothing.')
    ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;
