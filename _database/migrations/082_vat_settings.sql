-- ============================================================================
-- SIGNula Database Migration 082
--
-- Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
-- ============================================================================
-- 🧾 VAT and price listing are settings (#234). VAT is switched off until the
-- operator switches it on, with a VAT number. Safe to run again: the marker row
-- means it switches off only once, so a later choice is kept.
-- ============================================================================
UPDATE `tblSettings` SET `settingValue` = '0'
 WHERE `settingKey` = 'payment.tax_enabled'
   AND NOT EXISTS (SELECT 1 FROM (SELECT `settingKey` FROM `tblSettings`) AS s
                    WHERE s.`settingKey` = 'payment.vat_off_applied');

INSERT IGNORE INTO `tblSettings`
    (`settingKey`, `settingValue`, `settingType`, `settingCategory`, `isSensitive`, `description`)
VALUES
    ('payment.tax_enabled', '0', 'boolean', 'payment', FALSE, 'Charge VAT (also needs the VAT number)'),
    ('payment.tax_rate', '20.00', 'string', 'payment', FALSE, 'VAT rate percentage'),
    ('payment.price_listing', 'inclusive', 'string', 'payment', FALSE, 'Listed plan prices: inclusive or exclusive of VAT'),
    ('payment.invoice.last_number', '0', 'integer', 'system', FALSE, 'Last invoice number given out'),
    ('payment.vat_off_applied', '1', 'integer', 'system', FALSE, 'Database update 082 has switched VAT off once');

SELECT '✅ Migration 082_vat_settings.sql completed successfully' AS Result;
