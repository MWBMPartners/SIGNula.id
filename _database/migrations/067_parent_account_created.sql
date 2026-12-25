-- ============================================================================
-- SIGNula Database Migration 067
--
-- Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
-- ============================================================================
-- 👪 Age rule (#170): the second e-mail to a parent, sent once an account has
--    been made with their code. Safe to run again; an edited template is left
--    alone.
-- ============================================================================
INSERT IGNORE INTO `tblEmailTemplates`
    (`templateKey`, `templateName`, `subject`, `bodyHTML`, `bodyText`, `variables`, `description`, `locale`)
VALUES
('parent_approval_account_created', 'Parent approval: account created', 'SIGNula: an account was created with your approval', '<!DOCTYPE html>
<html>
<body style="font-family: Arial, sans-serif; line-height: 1.6; color: #333; max-width: 600px; margin: 0 auto; padding: 20px;">
    <h2>an account has been created</h2>
    <p>An account has now been created with your approval.</p>
    <p>Keep this message. On this page you can take your approval back:</p>
    <p><a href="{{link}}">{{link}}</a></p>
    <p>This link replaces the links in our earlier messages. If you did not expect this, open the page and take the approval back.</p>
</body>
</html>', 'An account has now been created with your approval.

Keep this message. On this page you can take your approval back:

{{link}}

This link replaces the links in our earlier messages. If you did not expect this, open the page and take the approval back.
', '["link"]', 'Sent to a parent once an account has been made with their code', 'en_US');

SELECT '✅ Migration 067_parent_account_created.sql completed successfully' AS Result;
