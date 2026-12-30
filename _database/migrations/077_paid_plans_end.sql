-- ============================================================================
-- SIGNula Database Migration 077
--
-- Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
-- ============================================================================
-- 📅 Paid plans now end (#220). When a plan is over is decided in one place,
-- private_html/payments/SubscriptionRenewals.php, run by cron/billing.php and
-- cron/maintenance.php and checked again when a plan is read.
--
-- So the old trial event goes: it ended a renewing trial the moment its date
-- passed. The past-due event is replaced by one that leaves free plans alone.
-- On hosting that does not allow events both steps are skipped.
-- Safe to run again.
-- ============================================================================
DROP EVENT IF EXISTS `evt_expire_trial_subscriptions`;

DROP EVENT IF EXISTS `evt_mark_subscriptions_past_due`;

CREATE EVENT IF NOT EXISTS `evt_mark_subscriptions_past_due`
ON SCHEDULE EVERY 1 HOUR
STARTS CURRENT_TIMESTAMP
DO
    UPDATE `tblSubscriptions`
    SET `subscriptionStatus` = 'past_due',
        `updatedAt` = NOW()
    WHERE `subscriptionStatus` = 'active'
      AND `nextBillingDate` IS NOT NULL
      AND `nextBillingDate` < CURDATE()
      AND `autoRenew` = 1
      AND `tierID` NOT IN (SELECT `tierID` FROM `tblSubscriptionTiers` WHERE `monthlyPrice` <= 0 AND `yearlyPrice` <= 0);

SELECT '✅ Migration 077_paid_plans_end.sql completed successfully' AS Result;
