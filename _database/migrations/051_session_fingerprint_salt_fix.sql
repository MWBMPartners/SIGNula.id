-- ============================================================================
-- SIGNula Database Migration 051
--
-- Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
-- ============================================================================
-- 🔑 Session fingerprinting salt: repair a row written in the wrong form
--
-- The salt row is marked sensitive, so it is decrypted whenever settings load.
-- An earlier version of SessionGuard wrote the generated salt back as plain
-- text, which can never be decrypted. Blank such a row: SessionGuard then
-- generates a new salt on the next request and stores it encrypted.
--
-- Only a plain 64-character hex value matches. An encrypted value is longer
-- base64 text, so re-running this migration does nothing.
-- ============================================================================

INSERT IGNORE INTO `tblSettings` (`settingKey`, `settingValue`, `settingType`, `settingCategory`, `isSensitive`, `description`)
VALUES
    ('security.session_fingerprinting.salt', '', 'encrypted', 'security', TRUE,
        'Server-side salt for fingerprint hashing. Auto-generated on first use if empty. Changing this invalidates all existing sessions.');

UPDATE `tblSettings`
SET `settingValue` = '', `settingType` = 'encrypted', `isSensitive` = 1
WHERE `settingKey` = 'security.session_fingerprinting.salt'
  AND `settingValue` REGEXP '^[0-9a-fA-F]{64}$';

SELECT '✅ Migration 051_session_fingerprint_salt_fix.sql completed successfully' AS Result;
