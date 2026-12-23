-- ============================================================================
-- SIGNula Database Migration 052
--
-- Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
-- ============================================================================
-- 🔗 Emailed sign-in links: give tblPasswordlessTokens the columns the code uses
--
-- The base install script created this table in an older shape, so the fuller
-- definition in migration 005 (CREATE TABLE IF NOT EXISTS) never applied and
-- every request for a sign-in link failed. Each step is skipped when already
-- done, so this is safe to run again. MySQL 8 has no ADD COLUMN IF NOT EXISTS,
-- hence the information_schema checks.
-- ============================================================================

SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblPasswordlessTokens' AND COLUMN_NAME = 'email') = 0,
    'ALTER TABLE `tblPasswordlessTokens` ADD COLUMN `email` VARCHAR(255) NOT NULL DEFAULT ''''',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblPasswordlessTokens' AND COLUMN_NAME = 'tokenHash') = 0,
    'ALTER TABLE `tblPasswordlessTokens` ADD COLUMN `tokenHash` VARCHAR(255) NOT NULL DEFAULT ''''',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblPasswordlessTokens' AND COLUMN_NAME = 'purpose') = 0,
    'ALTER TABLE `tblPasswordlessTokens` ADD COLUMN `purpose` ENUM(''login'',''register'',''verify'') NOT NULL DEFAULT ''login''',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblPasswordlessTokens' AND COLUMN_NAME = 'validityMinutes') = 0,
    'ALTER TABLE `tblPasswordlessTokens` ADD COLUMN `validityMinutes` INT UNSIGNED NOT NULL DEFAULT 15',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblPasswordlessTokens' AND COLUMN_NAME = 'isUsed') = 0,
    'ALTER TABLE `tblPasswordlessTokens` ADD COLUMN `isUsed` TINYINT(1) NOT NULL DEFAULT 0',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblPasswordlessTokens' AND COLUMN_NAME = 'usedAt') = 0,
    'ALTER TABLE `tblPasswordlessTokens` ADD COLUMN `usedAt` DATETIME NULL',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblPasswordlessTokens' AND COLUMN_NAME = 'attemptCount') = 0,
    'ALTER TABLE `tblPasswordlessTokens` ADD COLUMN `attemptCount` INT UNSIGNED NOT NULL DEFAULT 0',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblPasswordlessTokens' AND COLUMN_NAME = 'selector' AND IS_NULLABLE = 'NO') = 1,
    'ALTER TABLE `tblPasswordlessTokens` MODIFY COLUMN `selector` VARCHAR(32) NULL',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblPasswordlessTokens' AND COLUMN_NAME = 'userID' AND IS_NULLABLE = 'NO') = 1,
    'ALTER TABLE `tblPasswordlessTokens` MODIFY COLUMN `userID` BIGINT UNSIGNED NULL',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SELECT '✅ Migration 052_passwordless_token_columns.sql completed successfully' AS Result;
