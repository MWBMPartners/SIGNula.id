-- ============================================================================
-- SIGNula Database Migration 059
--
-- Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
-- ============================================================================
-- ⛔ Turn off password sign-in through the API. Safe to run again.
-- ============================================================================
INSERT IGNORE INTO `tblSettings`
    (`settingKey`, `settingValue`, `settingType`, `settingCategory`, `isSensitive`, `description`)
VALUES
    ('api.password_login.enabled', '0', 'boolean', 'security', FALSE,
     'Off (default): apps cannot send a user''s SIGNula password to the API (/api/v1/auth/login and the password grant of /api/v1/auth/token). Apps use /oauth/authorize instead.');

SELECT '✅ Migration 059_api_password_login_off.sql completed successfully' AS Result;
