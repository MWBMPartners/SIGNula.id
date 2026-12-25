<?php
/**
 * SIGNula - Universal Single Sign-On Authentication System
 *
 * Copyright (c) 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
 *
 * This software is proprietary and confidential. Unauthorized copying,
 * distribution, or use is strictly prohibited.
 *
 * @package SIGNula
 * @version 2.8.0-beta
 */

/**
 * ============================================================================
 * 🧹 The age rule's (#170) scheduled work
 * ============================================================================
 *
 * Run by cron/maintenance.php (hourly) and cron/compliance.php. Running it
 * again, or both at once, does nothing extra.
 *
 * Only while the rule is switched on (they change accounts):
 *   - an account whose approval was withdrawn more than close_days ago is
 *     closed: it gets a deletion date, and the holder is told;
 *   - an account old enough to agree for itself stops needing a parent (one
 *     still waiting is opened), and the holder is told;
 *   - an account past 18 becomes an adult's.
 *
 * Whenever the tables exist (they only remove what is held):
 *   - approval requests that lapsed, were refused or never used, are finished,
 *     or belong to a deleted account;
 *   - parents' e-mails in the sending queue that were sent or failed, and any
 *     that have waited a week (they hold the address and a working link);
 *   - "never e-mail me again" entries after BLOCK_YEARS.
 */

// 🚫 Prevent direct access
if (!defined('SIGNULA_INIT')) {
    http_response_code(403);
    die('Direct access not permitted');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'AgeRule.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'AgeGate.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'ParentApproval.php';

class AgeCleanup
{
    /** How long "never e-mail me again" is remembered (said on the parent's page) */
    public const BLOCK_YEARS = 5;

    /** A parent's message nothing sent in this time is dropped */
    public const UNSENT_DAYS = 7;

    /**
     * @param \DateTimeImmutable|null $now the moment to work from (tests)
     * @return array<string,int> what was done; 'errors' counts the steps that failed
     */
    public static function run(?\DateTimeImmutable $now = null): array
    {
        $done = ['withdrawnClosed' => 0, 'approvalEnded' => 0, 'adults' => 0,
            'approvals' => 0, 'emails' => 0, 'blocks' => 0, 'errors' => 0];
        if (!AgeRule::ready() || !ParentApproval::ready()) {
            return $done;
        }
        $at = ($now ?? new \DateTimeImmutable((string) Database::fetchOne('SELECT NOW() AS n')['n']))
            ->format('Y-m-d H:i:s');

        $steps = [];
        if (AgeRule::isOn()) {
            $steps = ['withdrawnClosed' => 'closeWithdrawn', 'approvalEnded' => 'endApprovals',
                'adults' => 'growUp'];
        }
        $steps += ['approvals' => 'clearApprovals', 'emails' => 'clearEmails', 'blocks' => 'clearBlocks'];

        foreach ($steps as $name => $step) {
            $ran = ParentApproval::locked(function () use ($step, $at, $name, &$done): string {
                $done[$name] = self::{$step}($at);

                return 'ok';
            });
            if ($ran !== 'ok') {
                $done['errors']++;
            }
        }

        return $done;
    }

    /** The parent's time to undo has passed: close the account */
    private static function closeWithdrawn(string $at): int
    {
        $days = max(1, (int) getSetting('compliance.age_gate.close_days', 14));
        $grace = max(1, (int) getSetting('gdpr.deletion.grace_period_days', 30));
        $users = Database::fetchAll(
            "SELECT userID, email FROM tblUsers u
             WHERE ageStatus = 'withdrawn' AND deletedAt IS NULL AND deletionRequestedAt IS NULL
               AND isSuperAdmin = 0
               AND EXISTS (SELECT 1 FROM tblParentApprovals a WHERE a.userID = u.userID
                   AND a.status = 'withdrawn' AND a.withdrawnAt <= DATE_SUB(?, INTERVAL ? DAY))",
            [$at, $days],
            'si'
        );
        $closed = 0;
        foreach ($users as $user) {
            Database::query(
                "UPDATE tblUsers
                 SET deletionRequestedAt = ?, deletionScheduledFor = DATE_ADD(?, INTERVAL ? DAY), deletionReason = ?
                 WHERE userID = ? AND ageStatus = 'withdrawn' AND deletionRequestedAt IS NULL",
                [$at, $at, $grace, AgeGate::DELETION_REASON, $user['userID']],
                'ssisi'
            );
            if (Database::getAffectedRows() !== 1) {
                continue;
            }
            $closed++;
            ActivityLogger::log((int) $user['userID'], 'age_account_closed', 'security', 'warning',
                'Account closed: parent approval withdrawn');
            $deleteOn = date('j F Y', strtotime("{$at} +{$grace} days"));
            $form = getSetting('url.base', 'https://SIGNula.id') . '/legal/data-request';
            self::tell(
                $user,
                'Your SIGNula account has been closed',
                "Your parent or guardian has taken back their approval, so we have closed your SIGNula account.\n\n"
                    . "It will be deleted on {$deleteOn}.\n\n"
                    . "To get a copy of your data, or ask anything else about it, use this form:\n{$form}\n"
            );
        }

        return $closed;
    }

    /** Old enough to agree for themselves: no parent is needed any more */
    private static function endApprovals(string $at): int
    {
        $users = Database::fetchAll(
            "SELECT userID, email, ageStatus FROM tblUsers
             WHERE ageStatus IN ('child', 'waiting_parent') AND parentUntil < DATE(?) AND deletedAt IS NULL",
            [$at],
            's'
        );
        $ended = 0;
        foreach ($users as $user) {
            // One statement: the rule's own deletion date goes with the waiting
            Database::query(
                "UPDATE tblUsers
                 SET ageStatus = 'child', parentUntil = NULL, ageDeadline = NULL,
                     deletionRequestedAt = IF(BINARY deletionReason = 'age_rule', NULL, deletionRequestedAt),
                     deletionScheduledFor = IF(BINARY deletionReason = 'age_rule', NULL, deletionScheduledFor),
                     deletionReason = IF(BINARY deletionReason = 'age_rule', NULL, deletionReason)
                 WHERE userID = ? AND ageStatus = ? AND parentUntil < DATE(?) AND deletedAt IS NULL",
                [$user['userID'], $user['ageStatus'], $at],
                'iss'
            );
            if (Database::getAffectedRows() !== 1) {
                continue;
            }
            $ended++;
            ActivityLogger::log((int) $user['userID'], 'age_approval_ended', 'security', 'info',
                'Parent approval no longer needed');
            self::tell(
                $user,
                'SIGNula: you no longer need a parent\'s approval',
                $user['ageStatus'] === 'waiting_parent'
                    ? "You are now old enough to agree for yourself, so your SIGNula account no longer needs a "
                        . "parent or guardian to approve it. You can use it.\n"
                    : "You are now old enough to agree for yourself, so your SIGNula account no longer depends on "
                        . "your parent's or guardian's approval.\n"
            );
        }

        return $ended;
    }

    private static function growUp(string $at): int
    {
        Database::query(
            "UPDATE tblUsers SET ageStatus = 'adult', childUntil = NULL, parentUntil = NULL
             WHERE ageStatus = 'child' AND childUntil < DATE(?) AND deletedAt IS NULL",
            [$at],
            's'
        );

        return Database::getAffectedRows();
    }

    private static function clearApprovals(string $at): int
    {
        Database::query(
            "DELETE FROM tblParentApprovals
             WHERE (status = 'pending' AND expiresAt <= ?)
                OR status IN ('declined', 'blocked', 'cancelled')
                -- Never used. Kept a while, as the parent can ask for a new code
                OR (status IN ('approved', 'redeemed') AND userID IS NULL
                    AND codeExpiresAt <= DATE_SUB(?, INTERVAL ? DAY))
                OR (status = 'withdrawn' AND userID IS NULL AND withdrawnAt <= DATE_SUB(?, INTERVAL ? DAY))
                -- Finished: nothing left to take back
                OR (status = 'used' AND parentUntil < DATE(?))
                OR userID IN (SELECT userID FROM tblUsers WHERE deletedAt IS NOT NULL)",
            [$at, $at, ParentApproval::DAYS, $at,
                max(1, (int) getSetting('compliance.age_gate.close_days', 14)), $at],
            'ssisis'
        );

        return Database::getAffectedRows();
    }

    private static function clearEmails(string $at): int
    {
        Database::query(
            "DELETE q FROM tblEmailQueue q JOIN tblEmailTemplates t ON t.templateID = q.templateID
             WHERE t.templateKey LIKE 'parent\\_approval\\_%'
               AND (q.status IN ('sent', 'failed', 'cancelled') OR q.createdAt <= DATE_SUB(?, INTERVAL ? DAY))",
            [$at, self::UNSENT_DAYS],
            'si'
        );

        return Database::getAffectedRows();
    }

    private static function clearBlocks(string $at): int
    {
        Database::query(
            "DELETE FROM tblParentAddressBlocks WHERE createdAt <= DATE_SUB(?, INTERVAL ? YEAR)",
            [$at, self::BLOCK_YEARS],
            'si'
        );

        return Database::getAffectedRows();
    }

    /** @param array<string,mixed> $user */
    private static function tell(array $user, string $subject, string $text): void
    {
        if (!empty($user['email'])) {
            EmailService::queueEmail(
                recipientEmail: (string) $user['email'],
                subject: $subject,
                bodyHTML: null,
                bodyText: $text,
                userID: (int) $user['userID'],
                priority: 2
            );
        }
    }
}
