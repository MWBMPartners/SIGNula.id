-- ============================================================================
-- SIGNula Database Migration 057
--
-- Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
-- ============================================================================
-- 📧 Email templates for address confirmation, password reset and sign-in
-- links, which the code asks for but nothing created. Safe to run again, and
-- never overwrites an edited template.
-- ============================================================================
INSERT IGNORE INTO `tblEmailTemplates`
    (`templateKey`, `templateName`, `subject`, `bodyHTML`, `bodyText`, `variables`, `description`, `locale`)
VALUES
('email_verification', 'Email Verification', 'Confirm your email address - SIGNula', '<!DOCTYPE html>
<html>
<body style="font-family: Arial, sans-serif; line-height: 1.6; color: #333; max-width: 600px; margin: 0 auto; padding: 20px;">
    <h2>Confirm your email address</h2>
    <p>Hi {{displayName}},</p>
    <p>Please confirm this email address for your SIGNula account.</p>
    <p><a href="{{verificationUrl}}" style="background: #2563eb; color: #fff; text-decoration: none; padding: 12px 24px; border-radius: 5px; display: inline-block;">Confirm email address</a></p>
    <p>Or copy this address into your browser:<br>{{verificationUrl}}</p>
    <p>Verification code: <strong>{{verificationCode}}</strong></p>
    <p>This link expires in {{expiryMinutes}}.</p>
    <p style="color: #666; font-size: 14px;">If you did not create a SIGNula account, you can ignore this email.</p>
</body>
</html>', 'Hi {{displayName}},

Please confirm this email address for your SIGNula account.

{{verificationUrl}}

This link expires in {{expiryMinutes}}.

If you did not create a SIGNula account, you can ignore this email.
', '["displayName","email","verificationUrl","verificationCode","expiryMinutes"]', 'Sent to confirm an email address', 'en_US'),
('password_reset', 'Password Reset', 'Reset your SIGNula password', '<!DOCTYPE html>
<html>
<body style="font-family: Arial, sans-serif; line-height: 1.6; color: #333; max-width: 600px; margin: 0 auto; padding: 20px;">
    <h2>Reset your password</h2>
    <p>Hi {{displayName}},</p>
    <p>We received a request to reset the password for your SIGNula account.</p>
    <p><a href="{{resetUrl}}" style="background: #2563eb; color: #fff; text-decoration: none; padding: 12px 24px; border-radius: 5px; display: inline-block;">Reset password</a></p>
    <p>Or copy this address into your browser:<br>{{resetUrl}}</p>
    <p>This link expires in {{expiryMinutes}} minutes.</p>
    <p style="color: #666; font-size: 14px;">If you did not ask for this, ignore this email; your password has not changed.</p>
</body>
</html>', 'Hi {{displayName}},

We received a request to reset the password for your SIGNula account.

{{resetUrl}}

This link expires in {{expiryMinutes}} minutes.

If you did not ask for this, ignore this email; your password has not changed.
', '["displayName","email","resetUrl","resetCode","expiryMinutes"]', 'Sent when a password reset is requested', 'en_US'),
('passwordless_login', 'Sign-in Link', 'Your SIGNula sign-in link', '<!DOCTYPE html>
<html>
<body style="font-family: Arial, sans-serif; line-height: 1.6; color: #333; max-width: 600px; margin: 0 auto; padding: 20px;">
    <h2>Sign in to SIGNula</h2>
    <p>Hi {{displayName}},</p>
    <p>Use the button below to sign in without a password.</p>
    <p><a href="{{loginUrl}}" style="background: #2563eb; color: #fff; text-decoration: none; padding: 12px 24px; border-radius: 5px; display: inline-block;">Sign in</a></p>
    <p>Or copy this address into your browser:<br>{{loginUrl}}</p>
    <p>This link expires in {{expiryMinutes}} minutes and works once.</p>
    <p style="color: #666; font-size: 14px;">If you did not ask for this, you can ignore this email.</p>
</body>
</html>', 'Hi {{displayName}},

Use the button below to sign in without a password.

{{loginUrl}}

This link expires in {{expiryMinutes}} minutes and works once.

If you did not ask for this, you can ignore this email.
', '["displayName","email","loginUrl","loginCode","expiryMinutes"]', 'Sent with an emailed sign-in link', 'en_US');

SELECT '✅ Migration 057_account_email_templates.sql completed successfully' AS Result;
