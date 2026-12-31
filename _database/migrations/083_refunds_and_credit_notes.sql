-- ============================================================================
-- SIGNula Database Migration 083
--
-- Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
-- ============================================================================
-- 💸 Refunds and credit notes (#220 step 8, #237). One row per refund; credit
-- notes are invoices of a new type, with their own number series; voiding an
-- invoice gets the column it always wrote to. Looks first, so it is safe to run
-- again and the counter is never reset. Runs on MySQL 8 and MariaDB.
--
--   tblPaymentRefunds.status   asked (no clear answer yet), pending (the
--                              provider has it, not finished), done, failed
--   tblPaymentRefunds.origin   admin (our page) or provider (made there)
--   requestKey                 ours, given to the provider, so a repeat of one
--                              request counts once
--   finishedAt                 credit note, plan and e-mail have been dealt with
-- ============================================================================
CREATE TABLE IF NOT EXISTS `tblPaymentRefunds` (
    `refundID` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `paymentID` BIGINT UNSIGNED NOT NULL,
    `userID` BIGINT UNSIGNED NOT NULL,
    `amount` DECIMAL(10, 2) NOT NULL,
    `currency` VARCHAR(3) NOT NULL,
    `status` ENUM('asked', 'pending', 'done', 'failed') NOT NULL DEFAULT 'asked',
    `origin` ENUM('admin', 'provider') NOT NULL DEFAULT 'admin',
    `endPlan` TINYINT(1) NOT NULL DEFAULT 0,
    `reason` VARCHAR(500) DEFAULT NULL,
    `requestedBy` BIGINT UNSIGNED DEFAULT NULL,
    `requestKey` VARCHAR(64) NOT NULL,
    `providerRefundID` VARCHAR(100) DEFAULT NULL,
    `error` VARCHAR(255) DEFAULT NULL,
    `createdAt` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `triedAt` DATETIME DEFAULT NULL,
    `finishedAt` DATETIME DEFAULT NULL,
    PRIMARY KEY (`refundID`),
    UNIQUE KEY `uq_refund_request` (`requestKey`),
    UNIQUE KEY `uq_refund_provider` (`providerRefundID`),
    KEY `idx_refund_payment` (`paymentID`),
    KEY `idx_refund_open` (`status`, `finishedAt`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
        AND TABLE_NAME = 'tblInvoices' AND COLUMN_NAME = 'refundID') = 0,
    'ALTER TABLE `tblInvoices`
        ADD COLUMN `creditsInvoiceID` BIGINT UNSIGNED DEFAULT NULL,
        ADD COLUMN `refundID` BIGINT UNSIGNED DEFAULT NULL,
        ADD UNIQUE KEY `uq_invoice_refund` (`refundID`)',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
        AND TABLE_NAME = 'tblInvoices' AND COLUMN_NAME = 'voidedAt') = 0,
    'ALTER TABLE `tblInvoices` ADD COLUMN `voidedAt` DATETIME DEFAULT NULL',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
        AND TABLE_NAME = 'tblInvoices' AND COLUMN_NAME = 'invoiceType' AND COLUMN_TYPE LIKE '%credit_note%') = 0,
    'ALTER TABLE `tblInvoices` MODIFY COLUMN `invoiceType`
        ENUM(''subscription'',''one_time'',''credit_topup'',''service_fee'',''remittance'',''usage'',''credit_note'')
        NOT NULL DEFAULT ''subscription''',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

INSERT IGNORE INTO `tblSettings`
    (`settingKey`, `settingValue`, `settingType`, `settingCategory`, `isSensitive`, `description`)
VALUES
    ('payment.credit_note.last_number', '0', 'integer', 'system', FALSE, 'Last credit note number given out');

INSERT IGNORE INTO `tblEmailTemplates`
    (`templateKey`, `templateName`, `subject`, `bodyHTML`, `bodyText`, `category`, `trackingEnabled`, `requiredVariables`, `isActive`)
VALUES
    ('refund_issued', 'Refund',
     'Your refund of {{currency}} {{amount}} - SIGNula',
     '<div style="font-family:Arial,sans-serif;max-width:600px;margin:0 auto;"><h1>Refund</h1><p>Hi {{displayName}},</p><p>We have refunded <strong>{{currency}} {{amount}}</strong> for: {{description}}.</p><p>Your bank may take some days to show it.</p><p>{{planNote}}</p><p><a href="{{documentURL}}">{{documentName}}</a></p></div>',
     'Hi {{displayName}}, we have refunded {{currency}} {{amount}} for: {{description}}. Your bank may take some days to show it. {{planNote}} {{documentName}}: {{documentURL}}',
     'transactional', 0,
     '["displayName","currency","amount","description","planNote","documentName","documentURL"]',
     1);

SELECT '✅ Migration 083_refunds_and_credit_notes.sql completed successfully' AS Result;
