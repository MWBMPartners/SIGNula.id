-- ============================================================================
-- SIGNula Database Migration 084
--
-- Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
-- ============================================================================
-- ✉️ Billing notices and the online right to withdraw (#220 step 9). Looks
-- first, so it is safe to run again; edited templates and settings are kept.
-- Runs on MySQL 8 and MariaDB.
--
--   tblPlanNotices   one row for each notice queued: it goes once
--   tblWithdrawals   one row for each withdrawal; refundState: pending (work
--                    left), done, nothing (nothing was paid), manual (someone
--                    must refund it by hand)
--   payment.notices_since  set once. Nothing bought, ended or renewed before
--                    it gets a notice
-- ============================================================================
CREATE TABLE IF NOT EXISTS `tblPlanNotices` (
    `noticeID` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `subscriptionID` BIGINT UNSIGNED NOT NULL,
    `userID` BIGINT UNSIGNED NOT NULL,
    `kind` VARCHAR(20) NOT NULL,
    `forDate` DATE NOT NULL,
    `queuedAt` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`noticeID`),
    UNIQUE KEY `uq_plan_notice` (`subscriptionID`, `kind`, `forDate`),
    KEY `idx_notice_user` (`userID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `tblWithdrawals` (
    `withdrawalID` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `reference` VARCHAR(20) NOT NULL,
    `userID` BIGINT UNSIGNED NOT NULL,
    `subscriptionID` BIGINT UNSIGNED NOT NULL,
    `windowKind` ENUM('initial', 'renewal') NOT NULL,
    `windowStart` DATE NOT NULL,
    `name` VARCHAR(255) DEFAULT NULL,
    `email` VARCHAR(255) DEFAULT NULL,
    `statement` TEXT DEFAULT NULL,
    `receivedAt` DATETIME NOT NULL COMMENT 'UTC',
    `recordedBy` BIGINT UNSIGNED DEFAULT NULL COMMENT 'Administrator, when not made online by the customer',
    `refundState` ENUM('pending', 'done', 'nothing', 'manual') NOT NULL DEFAULT 'pending',
    `finishedAt` DATETIME DEFAULT NULL,
    `note` VARCHAR(255) DEFAULT NULL COMMENT 'Why someone must look',
    PRIMARY KEY (`withdrawalID`),
    UNIQUE KEY `uq_withdrawal_window` (`subscriptionID`, `windowStart`),
    UNIQUE KEY `uq_withdrawal_reference` (`reference`),
    KEY `idx_withdrawal_user` (`userID`),
    KEY `idx_withdrawal_state` (`refundState`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
        AND TABLE_NAME = 'tblPaymentRefunds' AND COLUMN_NAME = 'origin' AND COLUMN_TYPE LIKE '%customer%') = 0,
    'ALTER TABLE `tblPaymentRefunds` MODIFY COLUMN `origin`
        ENUM(''admin'', ''provider'', ''customer'') NOT NULL DEFAULT ''admin''',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

INSERT IGNORE INTO `tblSettings`
    (`settingKey`, `settingValue`, `settingType`, `settingCategory`, `isSensitive`, `description`)
VALUES
    ('payment.reminder_days', '7', 'integer', 'payment', FALSE, 'Days before a renewal, or a trial''s first payment, that the reminder is sent (at least 1)'),
    ('payment.reminder_days_yearly', '30', 'integer', 'payment', FALSE, 'An extra, earlier reminder for yearly plans (at least 1)'),
    ('payment.invoice.contact_email', '', 'string', 'payment', FALSE, 'E-mail address customers write to about a purchase or to withdraw');

INSERT IGNORE INTO `tblSettings`
    (`settingKey`, `settingValue`, `settingType`, `settingCategory`, `isSensitive`, `description`)
SELECT 'payment.notices_since', DATE_FORMAT(UTC_TIMESTAMP(), '%Y-%m-%d %H:%i:%s'), 'string', 'system', FALSE,
    'Set by migration 084: no billing notices for what happened before it';

-- New keys, so that an edited payment_reminder template is not overwritten
INSERT IGNORE INTO `tblEmailTemplates`
    (`templateKey`, `templateName`, `subject`, `bodyHTML`, `bodyText`, `category`, `trackingEnabled`, `requiredVariables`, `isActive`)
VALUES
    ('plan_confirmed', 'Plan confirmation',
     'Your {{planName}} plan: confirmation - SIGNula',
     '<div style="font-family:Arial,sans-serif;max-width:600px;margin:0 auto;"><h1>Your {{planName}} plan</h1><p>Hi {{displayName}},</p><p>This confirms what you bought. Please keep it.</p><div style="white-space:pre-line;border:1px solid #ddd;padding:12px;">{{terms}}</div><p><strong>Seller:</strong> {{seller}}</p><p><strong>To turn renewal off or cancel:</strong> the Billing page of your account: <a href="{{billingURL}}">{{billingURL}}</a></p><p style="white-space:pre-line">{{withdrawal}}</p><p><strong>Model withdrawal form</strong></p><div style="white-space:pre-line">{{modelForm}}</div></div>',
     'Hi {{displayName}},\n\nThis confirms what you bought. Please keep it.\n\n{{terms}}\n\nSeller: {{seller}}\n\nTo turn renewal off or cancel, use the Billing page of your account: {{billingURL}}\n\n{{withdrawal}}\n\nModel withdrawal form\n\n{{modelForm}}',
     'transactional', 0, '["displayName","planName","terms","seller","billingURL","withdrawal","modelForm"]', 1),
    ('renewal_reminder', 'Renewal reminder',
     'Your {{planName}} plan renews on {{renewalDate}} - SIGNula',
     '<div style="font-family:Arial,sans-serif;max-width:600px;margin:0 auto;"><h1>Your plan renews soon</h1><p>Hi {{displayName}},</p><p>{{what}}</p><ul><li>Date: <strong>{{renewalDate}}</strong></li><li>Amount: <strong>{{amount}}</strong></li><li>{{before}}</li><li>After that: {{after}}</li></ul><p><strong>To stop it:</strong> before {{renewalDate}}, turn automatic renewal off or cancel on the Billing page: <a href="{{billingURL}}">{{billingURL}}</a></p><p style="white-space:pre-line">{{withdrawal}}</p><p>{{seller}}</p></div>',
     'Hi {{displayName}},\n\n{{what}}\n\nDate: {{renewalDate}}\nAmount: {{amount}}\n{{before}}\nAfter that: {{after}}\n\nTo stop it: before {{renewalDate}}, turn automatic renewal off or cancel on the Billing page: {{billingURL}}\n\n{{withdrawal}}\n\n{{seller}}',
     'transactional', 0, '["displayName","planName","what","renewalDate","amount","before","after","billingURL","withdrawal","seller"]', 1),
    ('cooling_off', 'Right to withdraw',
     'Your right to withdraw from your {{planName}} plan - SIGNula',
     '<div style="font-family:Arial,sans-serif;max-width:600px;margin:0 auto;"><h1>Your right to withdraw</h1><p>Hi {{displayName}},</p><p>{{what}}</p><p>You can withdraw until <strong>{{lastDay}}</strong> and have the latest payment back.</p><p><a href="{{withdrawURL}}">Withdraw from contract here</a></p><p>{{seller}}</p></div>',
     'Hi {{displayName}},\n\n{{what}}\n\nYou can withdraw until {{lastDay}} and have the latest payment back.\n\nWithdraw from contract here: {{withdrawURL}}\n\n{{seller}}',
     'transactional', 0, '["displayName","planName","what","lastDay","withdrawURL","seller"]', 1),
    ('renewal_off', 'Renewal turned off',
     'Your {{planName}} plan: {{change}} - SIGNula',
     '<div style="font-family:Arial,sans-serif;max-width:600px;margin:0 auto;"><h1>{{change}}</h1><p>Hi {{displayName}},</p><p>{{status}}</p><p><a href="{{billingURL}}">Your Billing page</a></p></div>',
     'Hi {{displayName}},\n\n{{status}}\n\nYour Billing page: {{billingURL}}',
     'transactional', 0, '["displayName","planName","change","status","billingURL"]', 1),
    ('plan_ended', 'Plan ended',
     'Your {{planName}} plan has ended - SIGNula',
     '<div style="font-family:Arial,sans-serif;max-width:600px;margin:0 auto;"><h1>Your plan has ended</h1><p>Hi {{displayName}},</p><p>Your {{planName}} plan ended on {{endDate}}.</p><p><a href="{{billingURL}}">Your Billing page</a></p></div>',
     'Hi {{displayName}},\n\nYour {{planName}} plan ended on {{endDate}}.\n\nYour Billing page: {{billingURL}}',
     'transactional', 0, '["displayName","planName","endDate","billingURL"]', 1),
    ('withdrawal_received', 'Withdrawal received',
     'We have received your withdrawal ({{reference}}) - SIGNula',
     '<div style="font-family:Arial,sans-serif;max-width:600px;margin:0 auto;"><h1>We have received your withdrawal</h1><p>Hi {{displayName}},</p><ul><li>Reference: {{reference}}</li><li>Received: {{receivedAt}}</li><li>Name: {{name}}</li><li>E-mail: {{email}}</li></ul><div style="white-space:pre-line;border:1px solid #ddd;padding:12px;">{{statement}}</div><p>{{refundNote}}</p></div>',
     'Hi {{displayName}},\n\nWe have received your withdrawal.\n\nReference: {{reference}}\nReceived: {{receivedAt}}\nName: {{name}}\nE-mail: {{email}}\n\n{{statement}}\n\n{{refundNote}}',
     'transactional', 0, '["displayName","reference","receivedAt","name","email","statement","refundNote"]', 1);

SELECT '✅ Migration 084_withdrawals_and_notices.sql completed successfully' AS Result;
