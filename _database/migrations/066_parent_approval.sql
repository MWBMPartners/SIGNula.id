-- ============================================================================
-- SIGNula Database Migration 066
--
-- Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
-- ============================================================================
-- 👪 Age rule (#170): parents' approval. Two tables, one setting and six e-mail
--    templates. No pages use them yet. Safe to run again; edited settings and
--    templates are left alone.
-- ============================================================================
CREATE TABLE IF NOT EXISTS `tblParentApprovals` (
    `approvalID` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `status` ENUM('pending','approved','redeemed','used','declined','blocked','cancelled','withdrawn') NOT NULL DEFAULT 'pending',
    `userID` BIGINT UNSIGNED NULL COMMENT 'The child''s account; NULL while there is none',
    `childUntil` DATE NULL,
    `parentUntil` DATE NULL,
    `parentEmail` TEXT NOT NULL COMMENT 'Encrypted',
    `parentEmailHash` CHAR(64) NOT NULL COMMENT 'Keyed hash of the mailbox, for limits and blocks',
    `linkHash` CHAR(64) NOT NULL COMMENT 'Hash of the parent''s link',
    `codeHash` CHAR(64) NULL COMMENT 'Keyed hash of the code for the child',
    `expiresAt` DATETIME NOT NULL COMMENT 'When an unanswered request lapses',
    `codeExpiresAt` DATETIME NULL,
    `approvedAt` DATETIME NULL,
    `withdrawnAt` DATETIME NULL,
    `statusBeforeWithdrawal` VARCHAR(10) NULL,
    `createdAt` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `uq_link` (`linkHash`),
    UNIQUE KEY `uq_code` (`codeHash`),
    KEY `idx_parent` (`parentEmailHash`, `status`),
    KEY `idx_user` (`userID`),
    CONSTRAINT `fk_parentapprovals_user` FOREIGN KEY (`userID`) REFERENCES `tblUsers`(`userID`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Parent approvals (age rule, #170)';

CREATE TABLE IF NOT EXISTS `tblParentAddressBlocks` (
    `emailHash` CHAR(64) NOT NULL PRIMARY KEY COMMENT 'Keyed hash of the mailbox',
    `createdAt` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Addresses that asked for no more parent requests';

INSERT IGNORE INTO `tblSettings`
    (`settingKey`, `settingValue`, `settingType`, `settingCategory`, `isSensitive`, `description`)
VALUES
    ('compliance.age_gate.parent_daily_cap', '200', 'integer', 'privacy', FALSE,
     'Most parent approval requests (and lost-link requests) accepted in a day, across the whole site.');

INSERT IGNORE INTO `tblEmailTemplates`
    (`templateKey`, `templateName`, `subject`, `bodyHTML`, `bodyText`, `variables`, `description`, `locale`)
VALUES
('parent_approval_request', 'Parent approval: request', 'SIGNula: a child is asking for your approval', '<!DOCTYPE html>
<html>
<body style="font-family: Arial, sans-serif; line-height: 1.6; color: #333; max-width: 600px; margin: 0 auto; padding: 20px;">
    <h2>a child is asking for your approval</h2>
    <p>Somebody gave this address as their parent or guardian, because they need your approval to have a SIGNula account. A SIGNula account lets a person sign in to websites and apps.</p>
    <p>To approve or refuse, or to stop these messages, open this page. Nothing happens until you press a button there.</p>
    <p><a href="{{link}}">{{link}}</a></p>
    <p>The request lapses after {{days}} days.</p>
    <p>If you do not know what this is about, you can ignore this message: nothing will happen.</p>
</body>
</html>', 'Somebody gave this address as their parent or guardian, because they need your approval to have a SIGNula account. A SIGNula account lets a person sign in to websites and apps.

To approve or refuse, or to stop these messages, open this page. Nothing happens until you press a button there.

{{link}}

The request lapses after {{days}} days.

If you do not know what this is about, you can ignore this message: nothing will happen.
', '["link","days"]', 'Sent to a parent when a child asks for approval', 'en_US'),
('parent_approval_code', 'Parent approval: code for the child', 'SIGNula: your code for the child', '<!DOCTYPE html>
<html>
<body style="font-family: Arial, sans-serif; line-height: 1.6; color: #333; max-width: 600px; margin: 0 auto; padding: 20px;">
    <h2>your code for the child</h2>
    <p>Thank you. Give this code to the child. It lets them finish creating their account.</p>
    <p style="font-size: 22px; letter-spacing: 3px;"><strong>{{code}}</strong></p>
    <p>The code works once, for {{days}} days.</p>
    <p>Keep this message. On this page you can get a new code or take your approval back:</p>
    <p><a href="{{link}}">{{link}}</a></p>
</body>
</html>', 'Thank you. Give this code to the child. It lets them finish creating their account.

{{code}}

The code works once, for {{days}} days.

Keep this message. On this page you can get a new code or take your approval back:

{{link}}
', '["code","link","days"]', 'Sent to a parent after approving, and for a new code', 'en_US'),
('parent_approval_done', 'Parent approval: account approved', 'SIGNula: you approved the account', '<!DOCTYPE html>
<html>
<body style="font-family: Arial, sans-serif; line-height: 1.6; color: #333; max-width: 600px; margin: 0 auto; padding: 20px;">
    <h2>you approved the account</h2>
    <p>Thank you. The child can now use their SIGNula account.</p>
    <p>Keep this message. On this page you can take your approval back:</p>
    <p><a href="{{link}}">{{link}}</a></p>
    <p>If you did not do this, open the page and take the approval back.</p>
</body>
</html>', 'Thank you. The child can now use their SIGNula account.

Keep this message. On this page you can take your approval back:

{{link}}

If you did not do this, open the page and take the approval back.
', '["link"]', 'Sent to a parent after approving an account that already exists', 'en_US'),
('parent_approval_withdrawn', 'Parent approval: withdrawn', 'SIGNula: you took your approval back', '<!DOCTYPE html>
<html>
<body style="font-family: Arial, sans-serif; line-height: 1.6; color: #333; max-width: 600px; margin: 0 auto; padding: 20px;">
    <h2>you took your approval back</h2>
    <p>Your approval has been taken back, and any account that relied on it has stopped working.</p>
    <p>If that was a mistake, you can undo it on this page within {{days}} days. After that the account is closed.</p>
    <p><a href="{{link}}">{{link}}</a></p>
</body>
</html>', 'Your approval has been taken back, and any account that relied on it has stopped working.

If that was a mistake, you can undo it on this page within {{days}} days. After that the account is closed.

{{link}}
', '["link","days"]', 'Sent to a parent after withdrawing approval', 'en_US'),
('parent_approval_restored', 'Parent approval: restored', 'SIGNula: your approval is back in place', '<!DOCTYPE html>
<html>
<body style="font-family: Arial, sans-serif; line-height: 1.6; color: #333; max-width: 600px; margin: 0 auto; padding: 20px;">
    <h2>your approval is back in place</h2>
    <p>Your approval is in place again.</p>
    <p>You can take it back on this page:</p>
    <p><a href="{{link}}">{{link}}</a></p>
</body>
</html>', 'Your approval is in place again.

You can take it back on this page:

{{link}}
', '["link"]', 'Sent to a parent after undoing a withdrawal', 'en_US'),
('parent_approval_lost_link', 'Parent approval: your links', 'SIGNula: your approval links', '<!DOCTYPE html>
<html>
<body style="font-family: Arial, sans-serif; line-height: 1.6; color: #333; max-width: 600px; margin: 0 auto; padding: 20px;">
    <h2>your approval links</h2>
    <p>Somebody asked for the links for this address to be sent again. Here they are; any earlier links no longer work.</p>
    <p style="white-space: pre-line; word-break: break-all;">{{links}}</p>
    <p>Nothing happens until you press a button on a page. If you did not ask for this, you can ignore this message.</p>
</body>
</html>', 'Somebody asked for the links for this address to be sent again. Here they are; any earlier links no longer work.

{{links}}

Nothing happens until you press a button on a page. If you did not ask for this, you can ignore this message.
', '["links"]', 'Sent to a parent who asks for their links again', 'en_US');

SELECT '✅ Migration 066_parent_approval.sql completed successfully' AS Result;
