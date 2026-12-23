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

INSERT IGNORE INTO `tblSettings`
    (`settingKey`, `settingValue`, `settingType`, `settingCategory`, `isSensitive`, `description`)
VALUES
    ('security.login.max_attempts', '5', 'integer', 'security', FALSE, 'Wrong passwords before password sign-in is locked for a while'),
    ('security.login.lockout_minutes', '15', 'integer', 'security', FALSE, 'First lock length in minutes; each further lock doubles it'),
    ('security.login.lockout_max_minutes', '1440', 'integer', 'security', FALSE, 'Longest lock in minutes');

-- Release accounts the old rule locked, and no others. All of these must hold:
-- the failure count reached the configured limit, the old rule's own record of
-- locking the account exists, and no administrator ever set it to locked.
-- An account that does not meet all three stays locked for an administrator
-- to look at.
UPDATE tblUsers u SET u.accountStatus = 'active', u.failedLoginAttempts = 0
    WHERE u.accountStatus = 'locked'
      AND u.failedLoginAttempts >= COALESCE((SELECT GREATEST(1, CAST(s.settingValue AS UNSIGNED))
            FROM tblSettings s WHERE s.settingKey = 'security.login.max_attempts'), 5)
      AND EXISTS (SELECT 1 FROM tblActivityLog a
            WHERE a.userID = u.userID AND a.activityType = 'account_locked'
              AND a.description = 'Account locked due to multiple failed login attempts')
      AND NOT EXISTS (SELECT 1 FROM tblAdminAuditLog l
            WHERE l.targetType = 'user' AND l.targetID = u.userID AND l.action = 'update_user_status'
              -- Read the value out of the JSON: MySQL stores JSON reformatted, so
              -- matching the raw text does not work there.
              AND JSON_UNQUOTE(JSON_EXTRACT(l.changes, '$.newStatus')) = 'locked');

SELECT '✅ Migration 058_temporary_lockout.sql completed successfully' AS Result;
