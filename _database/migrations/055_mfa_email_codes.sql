-- ============================================================================
-- SIGNula Database Migration 055
--
-- Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
-- ============================================================================
-- 📧 Emailed second-factor codes: allow the token type they are stored under.
-- Safe to run again.
-- ============================================================================
ALTER TABLE `tblVerificationTokens`
    MODIFY COLUMN `tokenType` ENUM('email_verification', 'password_reset', 'passwordless_login', 'email_change', 'phone_verification', 'mfa_setup', 'email_otp') NOT NULL COMMENT 'Token purpose';

INSERT IGNORE INTO `tblSettings`
    (`settingKey`, `settingValue`, `settingType`, `settingCategory`, `isSensitive`, `description`)
VALUES
    ('mfa.email_otp.as_fallback', '0', 'boolean', 'authentication', FALSE,
     'Off (default): an emailed code is accepted only for accounts that use email as an MFA method. On: any account with MFA may use one instead.');

SELECT '✅ Migration 055_mfa_email_codes.sql completed successfully' AS Result;
