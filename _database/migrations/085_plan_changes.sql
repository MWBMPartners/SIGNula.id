-- ============================================================================
-- SIGNula Database Migration 085
--
-- Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
-- ============================================================================
-- 🔀 Changing plan from the next payment date (#220 step 11). Looks first, so it
-- is safe to run again; an edited template is kept. Runs on MySQL 8 and MariaDB.
--
--   tblPlanChanges   one row for each change a customer asked for.
--     asked    sent to Stripe, no clear answer yet
--     agreed   Stripe holds it; the new price starts at effectiveAt
--     applied  the first payment at the new price has been recorded
--     undone   the customer undid it, or stopped or ended the plan
--     failed   it was not made
--   openFor is filled only while a change is asked or agreed, and is unique:
--   one open change for each plan.
-- ============================================================================
CREATE TABLE IF NOT EXISTS `tblPlanChanges` (
    `changeID` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `subscriptionID` BIGINT UNSIGNED NOT NULL,
    `userID` BIGINT UNSIGNED NOT NULL,
    `fromTierID` BIGINT UNSIGNED NOT NULL,
    `toTierID` BIGINT UNSIGNED NOT NULL,
    `fromCycle` ENUM('monthly', 'yearly') NOT NULL,
    `toCycle` ENUM('monthly', 'yearly') NOT NULL,
    `fromPrice` DECIMAL(10, 2) NOT NULL COMMENT 'Each payment before the change',
    `price` DECIMAL(10, 2) NOT NULL COMMENT 'Each payment after it, tax included',
    `currency` CHAR(3) NOT NULL,
    `choiceID` BIGINT UNSIGNED NOT NULL COMMENT 'The words agreed, in tblRenewalChoices',
    `providerPlanID` VARCHAR(64) DEFAULT NULL COMMENT 'The Stripe price',
    `providerScheduleID` VARCHAR(64) DEFAULT NULL COMMENT 'The Stripe subscription schedule',
    `status` ENUM('asked', 'agreed', 'applied', 'undone', 'failed') NOT NULL DEFAULT 'asked',
    `openFor` BIGINT UNSIGNED GENERATED ALWAYS AS (IF(`status` IN ('asked', 'agreed'), `subscriptionID`, NULL)) STORED,
    `effectiveAt` DATETIME NOT NULL COMMENT 'UTC: when the new price starts',
    `askedAt` DATETIME NOT NULL COMMENT 'UTC',
    `confirmedAt` DATETIME DEFAULT NULL,
    `checkedAt` DATETIME DEFAULT NULL COMMENT 'Last daily look at Stripe',
    `settledAt` DATETIME DEFAULT NULL,
    `releasedAt` DATETIME DEFAULT NULL COMMENT 'The schedule is known to be let go',
    `paymentID` BIGINT UNSIGNED DEFAULT NULL COMMENT 'First payment at the new price',
    `problem` VARCHAR(255) DEFAULT NULL COMMENT 'Why someone must look',
    PRIMARY KEY (`changeID`),
    UNIQUE KEY `uq_plan_change_open` (`openFor`),
    KEY `idx_plan_change_sub` (`subscriptionID`),
    KEY `idx_plan_change_user` (`userID`),
    KEY `idx_plan_change_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `tblEmailTemplates`
    (`templateKey`, `templateName`, `subject`, `bodyHTML`, `bodyText`, `category`, `trackingEnabled`, `requiredVariables`, `isActive`)
VALUES
    ('plan_change', 'Plan change',
     '{{heading}} - SIGNula',
     '<div style="font-family:Arial,sans-serif;max-width:600px;margin:0 auto;"><h1>{{heading}}</h1><p>Hi {{displayName}},</p><div style="white-space:pre-line">{{message}}</div><p><a href="{{billingURL}}">Your Billing page</a></p><p>{{seller}}</p></div>',
     'Hi {{displayName}},\n\n{{heading}}\n\n{{message}}\n\nYour Billing page: {{billingURL}}\n\n{{seller}}',
     'transactional', 0, '["displayName","heading","message","billingURL","seller"]', 1);

SELECT '✅ Migration 085_plan_changes.sql completed successfully' AS Result;
