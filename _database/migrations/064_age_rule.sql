-- ============================================================================
-- SIGNula Database Migration 064
--
-- Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
-- ============================================================================
-- 🎂 Age rule, part 1 (#170): where each account stands, and the settings.
--    No date of birth is stored: only the two year-end dates.
-- The switch is stored as off. Existing setting values are left alone.
-- Safe to run again.
-- ============================================================================
SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblUsers' AND COLUMN_NAME = 'ageStatus') = 0,
    'ALTER TABLE `tblUsers` ADD COLUMN `ageStatus` ENUM(''adult'',''child'',''waiting_parent'',''withdrawn'',''refused'') NULL COMMENT ''Age rule state; NULL = not asked yet''',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblUsers' AND COLUMN_NAME = 'childUntil') = 0,
    'ALTER TABLE `tblUsers` ADD COLUMN `childUntil` DATE NULL COMMENT ''Under-18 protections apply up to and including this day''',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblUsers' AND COLUMN_NAME = 'parentUntil') = 0,
    'ALTER TABLE `tblUsers` ADD COLUMN `parentUntil` DATE NULL COMMENT ''Parent approval needed up to and including this day''',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

INSERT IGNORE INTO `tblSettings`
    (`settingKey`, `settingValue`, `settingType`, `settingCategory`, `isSensitive`, `description`)
VALUES
    ('compliance.age_gate.enabled', '0', 'boolean', 'privacy', FALSE,
     'Master switch for the age rule (#170). Off until the sign-up, sign-in and parent-approval steps are built and checked.'),
    ('compliance.age_gate.minimum_age', '13', 'integer', 'privacy', FALSE,
     'Nobody younger may have an account, in any country. Cannot be set below 13.'),
    ('compliance.age_gate.country_ages', '{"GB":13,"FI":13,"LV":13,"PT":13,"AT":14,"BG":14,"CY":14,"IT":14,"ES":14,"FR":15,"OTHER":13}', 'json', 'privacy', FALSE,
     'Age from which a child may agree for themselves, by two-letter country; OTHER is somewhere else. An EU or EEA country not listed counts as 16.'),
    ('compliance.age_gate.close_days', '14', 'integer', 'privacy', FALSE,
     'Days during which a parent can undo a withdrawal of approval, before the account is closed.'),
    ('compliance.age_gate.waiting_days', '30', 'integer', 'privacy', FALSE,
     'Days an existing account may wait for a parent to approve before it is deleted.');

SELECT '✅ Migration 064_age_rule.sql completed successfully' AS Result;
