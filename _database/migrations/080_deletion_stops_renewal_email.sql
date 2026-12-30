-- ============================================================================
-- SIGNula Database Migration 080
--
-- Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
-- ============================================================================
-- ✉️ The e-mail sent when account deletion is asked for now says what happens
-- to automatic renewal (#220). Adds one paragraph before the "If you did not
-- request this" one; changes nothing else, and nothing if already there.
-- ============================================================================
UPDATE `tblEmailTemplates`
   SET `bodyHTML` = REPLACE(`bodyHTML`, '<p>If you did not request this', '<p>If a plan of yours renews automatically through PayPal or card, we stop the renewal now rather than on the deletion date. Paid features stay on until the date you have paid to, but a plan whose payment is overdue ends at once. Your Billing page shows whether the payment provider has confirmed it. While the deletion is pending you cannot buy a plan or turn renewal on. If you cancel this request, renewal is not turned back on. If it was only turned off, you can then turn it on on the Billing page; a subscription that had to be cancelled (an overdue or paused plan, or one with a payment still being collected) cannot be turned on again.</p><p>If you did not request this'),
       `bodyText` = REPLACE(`bodyText`, 'If you did not request this', 'If a plan of yours renews automatically through PayPal or card, we stop the renewal now rather than on the deletion date. Paid features stay on until the date you have paid to, but a plan whose payment is overdue ends at once. Your Billing page shows whether the payment provider has confirmed it. While the deletion is pending you cannot buy a plan or turn renewal on. If you cancel this request, renewal is not turned back on. If it was only turned off, you can then turn it on on the Billing page; a subscription that had to be cancelled (an overdue or paused plan, or one with a payment still being collected) cannot be turned on again.\n\nIf you did not request this')
 WHERE `templateKey` = 'account_deletion_requested' AND `bodyHTML` NOT LIKE '%renews automatically%';
