-- ============================================================================
-- SIGNula Database Migration 070
--
-- Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
-- ============================================================================
-- 👪 A parent's choice about other companies' apps (#170, block 7). Off until
--    the parent allows it. Looks first, so it is safe to run again. Runs on
--    MySQL 8 and MariaDB.
-- ============================================================================

SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
        AND TABLE_NAME = 'tblParentApprovals' AND COLUMN_NAME = 'otherApps') = 0,
    'ALTER TABLE `tblParentApprovals` ADD COLUMN `otherApps` TINYINT(1) NOT NULL DEFAULT 0 COMMENT ''The parent allows apps run by other companies''',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
