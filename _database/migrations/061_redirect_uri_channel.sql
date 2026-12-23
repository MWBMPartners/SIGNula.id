-- ============================================================================
-- SIGNula Database Migration 061
--
-- Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
-- ============================================================================
-- 🔗 Which release channel a redirect address belongs to
--
-- One app has an address per channel (live, beta, alpha, development). The
-- label is for the people managing the app; matching at sign-in time is still
-- the exact address, whatever its label. The step is skipped when already done,
-- so this is safe to run again. MySQL 8 has no ADD COLUMN IF NOT EXISTS, hence
-- the information_schema check.
-- ============================================================================

SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblOAuthClientRedirectUris' AND COLUMN_NAME = 'channel') = 0,
    'ALTER TABLE `tblOAuthClientRedirectUris` ADD COLUMN `channel` ENUM(''live'',''beta'',''alpha'',''development'') NOT NULL DEFAULT ''live''',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SELECT '✅ Migration 061_redirect_uri_channel.sql completed successfully' AS Result;
