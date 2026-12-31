-- ============================================================================
-- SIGNula Database Migration 081
--
-- Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
-- ============================================================================
-- 🔍 The billing job's daily check with PayPal and Stripe (#220 step 5): when
-- each plan, and each PayPal sign-up, was last looked at. Safe to run twice.
-- ============================================================================

SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblSubscriptions' AND COLUMN_NAME = 'providerCheckedAt') = 0,
    'ALTER TABLE `tblSubscriptions` ADD COLUMN `providerCheckedAt` DATETIME DEFAULT NULL COMMENT ''UTC; when the daily check last asked the provider''',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblRenewalChoices' AND COLUMN_NAME = 'providerCheckedAt') = 0,
    'ALTER TABLE `tblRenewalChoices` ADD COLUMN `providerCheckedAt` DATETIME DEFAULT NULL COMMENT ''UTC; when the daily check last asked the provider''',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblSubscriptions' AND COLUMN_NAME = 'providerFinalReadAt') = 0,
    'ALTER TABLE `tblSubscriptions` ADD COLUMN `providerFinalReadAt` DATETIME DEFAULT NULL COMMENT ''UTC, payments read after the provider stop, nothing more to look for''',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblSubscriptions' AND COLUMN_NAME = 'providerUnreadSince') = 0,
    'ALTER TABLE `tblSubscriptions` ADD COLUMN `providerUnreadSince` DATETIME DEFAULT NULL COMMENT ''UTC, since when the payments could not be read''',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
