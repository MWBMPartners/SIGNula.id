-- ============================================================================
-- SIGNula Database Migration 058
--
-- Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
-- ============================================================================
-- ⏳ Repeated wrong passwords now lock password sign-in for a while (growing
-- with repeats) instead of locking the account until an admin acts.
-- Safe to run again.
-- ============================================================================
SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblUsers' AND COLUMN_NAME = 'lockedUntil') = 0,
    'ALTER TABLE `tblUsers` ADD COLUMN `lockedUntil` DATETIME NULL',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblUsers' AND COLUMN_NAME = 'lockoutCount') = 0,
    'ALTER TABLE `tblUsers` ADD COLUMN `lockoutCount` SMALLINT UNSIGNED NOT NULL DEFAULT 0',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Release accounts the old rule locked (their failure count is at the limit;
-- accounts an admin locked have no such count).
UPDATE tblUsers SET accountStatus = 'active', failedLoginAttempts = 0
    WHERE accountStatus = 'locked' AND failedLoginAttempts >= 5;

INSERT IGNORE INTO `tblSettings`
    (`settingKey`, `settingValue`, `settingType`, `settingCategory`, `isSensitive`, `description`)
VALUES
    ('security.login.max_attempts', '5', 'integer', 'security', FALSE, 'Wrong passwords before password sign-in is locked for a while'),
    ('security.login.lockout_minutes', '15', 'integer', 'security', FALSE, 'First lock length in minutes; each further lock doubles it'),
    ('security.login.lockout_max_minutes', '1440', 'integer', 'security', FALSE, 'Longest lock in minutes');

SELECT '✅ Migration 058_temporary_lockout.sql completed successfully' AS Result;
