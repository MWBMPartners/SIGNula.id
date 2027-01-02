-- ============================================================================
-- SIGNula Database Migration 087
--
-- Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
-- ============================================================================
-- 📧 An address change now waits until the new address is confirmed: the
-- confirmation e-mail says so, and two notices go to the old address. An
-- e-mail somebody has reworded is left alone. Safe to run again.
-- ============================================================================

UPDATE `tblEmailTemplates` SET
    `subject` = 'Confirm your new email address for SIGNula',
    `bodyHTML` = '<p>Hi {{displayName}},</p><p>A change of the email address on your SIGNula account, from {{oldEmail}} to {{newEmail}}, was asked for.</p><p><a href="{{verificationUrl}}">Confirm your new email address</a></p><p>Or copy this address into your browser:<br>{{verificationUrl}}</p><p>Your address does not change until you do. This link expires in {{expiryMinutes}}.</p><p>If you did not ask for this, ignore this email.</p>',
    `bodyText` = 'Hi {{displayName}},\n\nA change of the email address on your SIGNula account, from {{oldEmail}} to {{newEmail}}, was asked for.\n\nConfirm your new email address: {{verificationUrl}}\n\nYour address does not change until you do. This link expires in {{expiryMinutes}}.\n\nIf you did not ask for this, ignore this email.'
WHERE `templateKey` = 'email_change_verification' AND (`bodyText` LIKE '%was changed from%' OR `bodyText` LIKE '%You recently changed your email address%');

INSERT IGNORE INTO `tblEmailTemplates`
    (`templateKey`, `templateName`, `subject`, `bodyHTML`, `bodyText`, `variables`, `description`, `locale`)
VALUES
('email_change_notice', 'Email Change Requested', 'Someone asked to change your SIGNula email address',
'<p>Hi {{displayName}},</p><p>A change of your SIGNula email address from {{oldEmail}} to {{newEmail}} was asked for. It happens only when the link sent to {{newEmail}} is opened.</p><p>If this was not you, change your password now: that cancels the request.</p>',
'Hi {{displayName}},\n\nA change of your SIGNula email address from {{oldEmail}} to {{newEmail}} was asked for. It happens only when the link sent to {{newEmail}} is opened.\n\nIf this was not you, change your password now: that cancels the request.',
'["displayName","oldEmail","newEmail"]', 'Sent to the current address when a change is asked for', 'en_US'),
('email_changed_notice', 'Email Address Changed', 'Your SIGNula email address was changed',
'<p>Hi {{displayName}},</p><p>Your SIGNula email address is now {{newEmail}}. This address ({{oldEmail}}) is no longer on the account.</p><p>If you did not make this change, contact support.</p>',
'Hi {{displayName}},\n\nYour SIGNula email address is now {{newEmail}}. This address ({{oldEmail}}) is no longer on the account.\n\nIf you did not make this change, contact support.',
'["displayName","oldEmail","newEmail"]', 'Sent to the old address once a change is confirmed', 'en_US');

SELECT '✅ Migration 087_email_change_confirm.sql completed successfully' AS Result;
