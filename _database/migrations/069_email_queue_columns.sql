-- ============================================================================
-- SIGNula Database Migration 069
--
-- Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
-- ============================================================================
-- 📬 The e-mail queue sender (#192) uses columns that no install created, so
--    queued mail was never sent (or, on tables keyed `queueID`, sent again on
--    every run). Looks first, then changes only what is missing. Safe to run
--    again. Runs on MySQL 8 and MariaDB.
-- ============================================================================

SET @have = (SELECT GROUP_CONCAT(COLUMN_NAME) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblEmailQueue');

-- 🛑 Stop, naming the reason in the error, if there is no queue table or it is
--    so old that adding columns would not make it work (no scheduledAt,
--    replyToEmail and so on). Nothing has been changed at this point.
SET @sql = IF(FIND_IN_SET('scheduledAt', @have) > 0 AND FIND_IN_SET('replyToEmail', @have) > 0
        AND FIND_IN_SET('sendAsEmail', @have) > 0 AND FIND_IN_SET('ccRecipients', @have) > 0
        AND FIND_IN_SET('bccRecipients', @have) > 0,
    'SELECT 1',
    'SELECT * FROM `STOP_069_email_queue_table_missing_or_too_old_see_192`');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Was the sender unable to work on this table? Asked before anything changes.
SET @broken = (FIND_IN_SET('emailID', @have) = 0 OR FIND_IN_SET('attemptCount', @have) = 0
    OR FIND_IN_SET('lastError', @have) = 0 OR FIND_IN_SET('provider', @have) = 0
    OR FIND_IN_SET('providerMessageID', @have) = 0);

-- ----------------------------------------------------------------------------
-- ✋ THE BACKLOG (one small step of its own). Owner's decision (#192): drop
--    every message waiting at the time of the fix. Waiting or half-sent rows
--    are marked cancelled; nothing is deleted. It happens only on the run that
--    repairs the table: once the columns exist, @broken is 0, so running this
--    again never touches mail queued later. It comes before the repair so a
--    sender cannot release the mail in between. ('sending' and 'processing'
--    are the half-sent states of the different layouts.)
-- ----------------------------------------------------------------------------
UPDATE tblEmailQueue SET status = 'cancelled'
    WHERE @broken = 1 AND status IN ('pending', 'sending', 'processing');
-- ----------------------------------------------------------------------------

-- 🔧 Old installs call the key `queueID`; the code calls it `emailID`. Rename
--    it (links from other tables follow the new name).
SET @keytype = (SELECT COLUMN_TYPE FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblEmailQueue' AND COLUMN_NAME = 'queueID');
SET @sql = IF(FIND_IN_SET('queueID', @have) > 0 AND FIND_IN_SET('emailID', @have) = 0,
    CONCAT('ALTER TABLE `tblEmailQueue` CHANGE COLUMN `queueID` `emailID` ', @keytype, ' NOT NULL AUTO_INCREMENT'),
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ➕ Every missing column in ONE statement. With only some of them, a message
--    can be delivered but not marked sent, and so goes out on every run.
SET @add = CONCAT_WS(', ',
    IF(FIND_IN_SET('attemptCount', @have) = 0, 'ADD COLUMN `attemptCount` INT UNSIGNED NOT NULL DEFAULT 0', NULL),
    IF(FIND_IN_SET('lastError', @have) = 0, 'ADD COLUMN `lastError` TEXT NULL', NULL),
    IF(FIND_IN_SET('provider', @have) = 0, 'ADD COLUMN `provider` VARCHAR(50) NULL', NULL),
    IF(FIND_IN_SET('providerMessageID', @have) = 0, 'ADD COLUMN `providerMessageID` VARCHAR(255) NULL', NULL),
    IF(FIND_IN_SET('trackingEnabled', @have) = 0, 'ADD COLUMN `trackingEnabled` TINYINT(1) NOT NULL DEFAULT 0', NULL),
    IF(FIND_IN_SET('trackingToken', @have) = 0, 'ADD COLUMN `trackingToken` VARCHAR(64) NULL', NULL),
    IF(FIND_IN_SET('openedAt', @have) = 0, 'ADD COLUMN `openedAt` DATETIME NULL', NULL),
    IF(FIND_IN_SET('openCount', @have) = 0, 'ADD COLUMN `openCount` INT UNSIGNED NOT NULL DEFAULT 0', NULL),
    IF(FIND_IN_SET('clickCount', @have) = 0, 'ADD COLUMN `clickCount` INT UNSIGNED NOT NULL DEFAULT 0', NULL),
    IF(FIND_IN_SET('metadata', @have) = 0, 'ADD COLUMN `metadata` JSON NULL', NULL));
SET @sql = IF(@add = '', 'SELECT 1', CONCAT('ALTER TABLE `tblEmailQueue` ', @add));
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SELECT '✅ Migration 069_email_queue_columns.sql completed successfully' AS Result;
