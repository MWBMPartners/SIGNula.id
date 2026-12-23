-- ============================================================================
-- SIGNula Database Migration 053
--
-- Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
-- ============================================================================
-- 🔗 Global-admin setting: what a social sign-in does when its e-mail address
-- matches an existing account. Safe to run again (INSERT IGNORE keeps the
-- administrator's choice).
-- ============================================================================
INSERT IGNORE INTO `tblSettings`
    (`settingKey`, `settingValue`, `settingType`, `settingCategory`, `isSensitive`, `description`)
VALUES
    ('auth.social.auto_link_verified_email', '0', 'boolean', 'authentication', FALSE,
     'Off (default): a social sign-in whose email matches an existing account must sign in to that account first, then link. On: Google and Apple link automatically when they say the email is verified (never for accounts using MFA). Microsoft and Facebook never link automatically.');

SELECT '✅ Migration 053_social_link_setting.sql completed successfully' AS Result;
