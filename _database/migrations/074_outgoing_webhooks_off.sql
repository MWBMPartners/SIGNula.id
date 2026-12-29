-- ============================================================================
-- SIGNula Database Migration 074
--
-- Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
-- ============================================================================
-- 🔕 Outgoing partner webhooks are off until an administrator turns them on.
-- Before this update none was ever delivered, so nothing that worked stops.
-- Safe to run again: the marker row means it switches off only once.
-- ============================================================================
UPDATE `tblSettings` SET `settingValue` = '0'
 WHERE `settingKey` = 'webhook.enabled'
   AND NOT EXISTS (SELECT 1 FROM (SELECT `settingKey` FROM `tblSettings`) AS s
                    WHERE s.`settingKey` = 'webhook.off_by_default_applied');

INSERT IGNORE INTO `tblSettings`
    (`settingKey`, `settingValue`, `settingType`, `settingCategory`, `isSensitive`, `description`)
VALUES
    ('webhook.off_by_default_applied', '1', 'integer', 'webhooks', FALSE, 'Database update 074 has switched outgoing webhooks off once');

SELECT '✅ Migration 074_outgoing_webhooks_off.sql completed successfully' AS Result;
