-- ============================================================================
-- SIGNula Database Migration 054
--
-- Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
-- ============================================================================
-- 🔢 Limit second-factor code attempts and let an authenticator code be used
-- once. Safe to run again.
-- ============================================================================
CREATE TABLE IF NOT EXISTS `tblMFAAttempts` (
    `userID` BIGINT UNSIGNED NOT NULL PRIMARY KEY COMMENT 'Account being guessed against',
    `attempts` INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Code attempts in the current window',
    `windowStart` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'When the window began'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Second-factor code attempts per account';

SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblUserMFA' AND COLUMN_NAME = 'lastTotpStep') = 0,
    'ALTER TABLE `tblUserMFA` ADD COLUMN `lastTotpStep` BIGINT UNSIGNED NULL',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

INSERT IGNORE INTO `tblSettings`
    (`settingKey`, `settingValue`, `settingType`, `settingCategory`, `isSensitive`, `description`)
VALUES
    ('mfa.verify.max_attempts', '5', 'integer', 'authentication', FALSE, 'Second-factor code attempts allowed per account in one window'),
    ('mfa.verify.window_seconds', '900', 'integer', 'authentication', FALSE, 'Length of the second-factor attempt window, in seconds');

SELECT '✅ Migration 054_mfa_attempt_limit.sql completed successfully' AS Result;
