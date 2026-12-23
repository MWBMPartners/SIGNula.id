-- ============================================================================
-- SIGNula Database Migration 060
--
-- Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
-- ============================================================================
-- ⛔ Turn off account creation through the API. Safe to run again.
-- ============================================================================
INSERT IGNORE INTO `tblSettings`
    (`settingKey`, `settingValue`, `settingType`, `settingCategory`, `isSensitive`, `description`)
VALUES
    ('api.registration.enabled', '0', 'boolean', 'security', FALSE,
     'Off (default): apps cannot create accounts through the API (/api/v1/auth/register). People register on SIGNula''s own page.');

SELECT '✅ Migration 060_api_registration_off.sql completed successfully' AS Result;
