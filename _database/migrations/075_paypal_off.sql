-- ============================================================================
-- SIGNula Database Migration 075
--
-- Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
-- ============================================================================
-- 🔕 PayPal is switched off, and must stay off until automatic renewal is
-- built: a PayPal purchase pays for one period and nothing yet ends the plan
-- afterwards (issue 220). Safe to run again: the marker row means it switches
-- off only once.
-- ============================================================================
UPDATE `tblSettings` SET `settingValue` = '0'
 WHERE `settingKey` = 'payment.paypal.enabled'
   AND NOT EXISTS (SELECT 1 FROM (SELECT `settingKey` FROM `tblSettings`) AS s
                    WHERE s.`settingKey` = 'payment.paypal.off_applied');

INSERT IGNORE INTO `tblSettings`
    (`settingKey`, `settingValue`, `settingType`, `settingCategory`, `isSensitive`, `description`)
VALUES
    ('payment.paypal.off_applied', '1', 'integer', 'system', FALSE, 'Database update 075 has switched PayPal off once');

SELECT '✅ Migration 075_paypal_off.sql completed successfully' AS Result;
