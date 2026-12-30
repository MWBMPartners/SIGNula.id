-- ============================================================================
-- SIGNula Database Migration 076
--
-- Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
-- ============================================================================
-- 🔕 Cryptocurrency (Coinbase) payments are hidden for now (owner's decision).
-- Payments already made are still recorded. Safe to run again: the marker row
-- means it switches off only once.
-- ============================================================================
UPDATE `tblSettings` SET `settingValue` = '0'
 WHERE `settingKey` = 'payment.crypto.enabled'
   AND NOT EXISTS (SELECT 1 FROM (SELECT `settingKey` FROM `tblSettings`) AS s
                    WHERE s.`settingKey` = 'payment.crypto.off_applied');

INSERT IGNORE INTO `tblSettings`
    (`settingKey`, `settingValue`, `settingType`, `settingCategory`, `isSensitive`, `description`)
VALUES
    ('payment.crypto.off_applied', '1', 'integer', 'system', FALSE, 'Database update 076 has switched cryptocurrency payments off once');

SELECT '✅ Migration 076_crypto_off.sql completed successfully' AS Result;
