-- ============================================================================
-- SIGNula Database Migration 079
--
-- Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
-- ============================================================================
-- ✋ Stopping automatic renewal (#220 step 6). Records, on each plan, what the
-- payment provider has been asked to do and whether it has confirmed, so that a
-- request that failed is tried again by the billing job instead of being lost.
-- Looks first, so it is safe to run again. Runs on MySQL 8 and MariaDB.
--
--   providerStopAsked     'off' (suspend; can be turned on again) or 'cancel'
--                         (for good), asked for and not yet confirmed
--   providerStopTriedAt   last attempt (UTC)
--   providerStopAttempts  failed attempts, used to wait longer between them
--   providerStoppedAt     the provider has confirmed it will never charge
--                         again (UTC). NULL does not mean it will
-- ============================================================================
SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
        AND TABLE_NAME = 'tblSubscriptions' AND COLUMN_NAME = 'providerStoppedAt') = 0,
    'ALTER TABLE `tblSubscriptions`
        ADD COLUMN `providerStopAsked` VARCHAR(10) DEFAULT NULL,
        ADD COLUMN `providerStopTriedAt` DATETIME DEFAULT NULL,
        ADD COLUMN `providerStopAttempts` INT UNSIGNED NOT NULL DEFAULT 0,
        ADD COLUMN `providerStoppedAt` DATETIME DEFAULT NULL',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
