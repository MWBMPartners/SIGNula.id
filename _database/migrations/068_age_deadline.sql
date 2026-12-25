-- ============================================================================
-- SIGNula Database Migration 068
--
-- Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
-- ============================================================================
-- 🎂 Age rule (#170): the date the rule itself gave a waiting account, kept
--    apart from the person's own deletion request, so that asking for deletion
--    and cancelling again cannot push it back. Safe to run again.
-- ============================================================================
SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblUsers' AND COLUMN_NAME = 'ageDeadline') = 0,
    'ALTER TABLE `tblUsers` ADD COLUMN `ageDeadline` DATETIME NULL COMMENT ''A waiting account is deleted on this date unless a parent approves''',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SELECT '✅ Migration 068_age_deadline.sql completed successfully' AS Result;
