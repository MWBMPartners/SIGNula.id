-- ============================================================================
-- SIGNula Database Migration 062
--
-- Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
-- ============================================================================
-- 🚨 Emergency recovery for global administrators: remembers which one-time
-- codes have been used, so a recovery file cannot work twice. Only a hash of
-- each code is kept. Safe to run again.
-- ============================================================================
CREATE TABLE IF NOT EXISTS `tblBreakGlassUsed` (
    `codeHash` CHAR(64) NOT NULL PRIMARY KEY COMMENT 'SHA-256 of the used code',
    `userID` BIGINT UNSIGNED NOT NULL COMMENT 'Administrator who was recovered',
    `usedAt` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `ipAddress` VARCHAR(45) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Used emergency recovery codes';

SELECT '✅ Migration 062_break_glass_recovery.sql completed successfully' AS Result;
