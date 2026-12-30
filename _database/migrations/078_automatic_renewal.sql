-- ============================================================================
-- SIGNula Database Migration 078
--
-- Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
-- ============================================================================
-- 🔁 Database for automatic renewal (#220). Adds the provider plan table, the
-- buyer's renewal choice table, the setting for whether the box starts ticked,
-- and lets only one plan carry each provider subscription id. PayPal stays off.
-- Looks first, so it is safe to run again. Runs on MySQL 8 and MariaDB.
-- ============================================================================
-- 🔁 Automatic renewal (#220): migration 078
-- The provider's plan for each price a buyer can be shown. A new price makes a
-- new plan, so people already subscribed keep the price they agreed to.
CREATE TABLE IF NOT EXISTS `tblProviderPlans` (
    `planRowID` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `provider` VARCHAR(20) NOT NULL,
    `providerMode` VARCHAR(10) NOT NULL COMMENT 'sandbox or live',
    `providerAccount` CHAR(16) NOT NULL COMMENT 'Fingerprint of the provider account the plan is in',
    `tierID` BIGINT UNSIGNED NOT NULL,
    `billingCycle` ENUM('monthly', 'yearly') NOT NULL,
    `currency` CHAR(3) NOT NULL,
    `price` DECIMAL(10, 2) NOT NULL COMMENT 'What the buyer pays each time, tax included',
    `taxRate` DECIMAL(5, 2) NOT NULL DEFAULT 0.00,
    `providerProductID` VARCHAR(64) NOT NULL,
    `providerPlanID` VARCHAR(64) NOT NULL,
    `createdAt` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`planRowID`),
    UNIQUE KEY `uk_plan_terms` (`provider`, `providerMode`, `providerAccount`, `tierID`, `billingCycle`, `currency`, `price`, `taxRate`),
    UNIQUE KEY `uk_plan_provider_id` (`provider`, `providerPlanID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
COMMENT='Payment provider billing plans, one per price';

-- What each buyer chose and agreed to. Kept as evidence: rows are not edited
-- after the purchase, apart from linking them to what the provider and we made.
-- No foreign keys, so the record stays if a plan or account row goes.
CREATE TABLE IF NOT EXISTS `tblRenewalChoices` (
    `choiceID` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `userID` BIGINT UNSIGNED NOT NULL,
    `tierID` BIGINT UNSIGNED NOT NULL,
    `billingCycle` ENUM('monthly', 'yearly') NOT NULL,
    `autoRenew` TINYINT(1) NOT NULL,
    `price` DECIMAL(10, 2) NOT NULL COMMENT 'Shown to the buyer, tax included',
    `taxAmount` DECIMAL(10, 2) NOT NULL DEFAULT 0.00,
    `taxRate` DECIMAL(5, 2) NOT NULL DEFAULT 0.00,
    `currency` CHAR(3) NOT NULL,
    `wording` TEXT NOT NULL COMMENT 'The words the buyer agreed to',
    `agreedAt` DATETIME NOT NULL COMMENT 'UTC',
    `provider` VARCHAR(20) NOT NULL,
    `providerPlanID` VARCHAR(64) DEFAULT NULL,
    `providerSubscriptionID` VARCHAR(255) DEFAULT NULL,
    `subscriptionID` BIGINT UNSIGNED DEFAULT NULL COMMENT 'Our plan, once money arrived',
    `closedAt` DATETIME DEFAULT NULL COMMENT 'Given up or replaced: never to be switched on',
    PRIMARY KEY (`choiceID`),
    UNIQUE KEY `uk_choice_provider_sub` (`provider`, `providerSubscriptionID`),
    INDEX `idx_choice_user` (`userID`),
    INDEX `idx_choice_subscription` (`subscriptionID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
COMMENT='Each buyer''s renewal choice and what they agreed to';

INSERT IGNORE INTO `tblSettings`
    (`settingKey`, `settingValue`, `settingType`, `settingCategory`, `isSensitive`, `description`)
VALUES
    ('payment.auto_renew_default', '1', 'boolean', 'payment', FALSE, 'Whether the automatic renewal box starts ticked at checkout');

-- One plan for each provider subscription id. An empty id means none
UPDATE `tblSubscriptions` SET `paymentProviderSubscriptionID` = NULL
 WHERE `paymentProviderSubscriptionID` = '';

-- If two rows hold the same id, the newest keeps it (it is the one every lookup
-- used). The others keep a note of the id in their metadata
UPDATE `tblSubscriptions` AS o
  JOIN (SELECT `paymentProviderSubscriptionID` AS id, MAX(`subscriptionID`) AS keep
          FROM `tblSubscriptions`
         WHERE `paymentProviderSubscriptionID` IS NOT NULL
         GROUP BY `paymentProviderSubscriptionID`
        HAVING COUNT(*) > 1) AS d
    ON o.`paymentProviderSubscriptionID` = d.id AND o.`subscriptionID` <> d.keep
   SET o.`metadata` = JSON_SET(
           CASE WHEN o.`metadata` IS NULL OR JSON_LENGTH(o.`metadata`) = 0 THEN JSON_OBJECT()
                WHEN JSON_TYPE(o.`metadata`) = 'OBJECT' THEN o.`metadata`
                ELSE JSON_SET(JSON_OBJECT(), '$.previousMetadata', JSON_EXTRACT(o.`metadata`, '$')) END,
           '$.formerProviderSubscriptionID', d.id),
       o.`paymentProviderSubscriptionID` = NULL;

SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE()
        AND TABLE_NAME = 'tblSubscriptions' AND INDEX_NAME = 'uk_sub_provider_id') = 0,
    'ALTER TABLE `tblSubscriptions` ADD UNIQUE KEY `uk_sub_provider_id` (`paymentProviderSubscriptionID`)',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE()
        AND TABLE_NAME = 'tblSubscriptions' AND INDEX_NAME = 'idx_sub_provider_id') > 0,
    'ALTER TABLE `tblSubscriptions` DROP INDEX `idx_sub_provider_id`',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SELECT '✅ Migration 078_automatic_renewal.sql completed successfully' AS Result;
