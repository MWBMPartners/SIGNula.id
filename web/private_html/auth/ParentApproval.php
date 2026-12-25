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
 * 👪 A parent's approval (#170). Pages: parent-approval.php and age-check.php.
 * ============================================================================
 *
 * ask() e-mails the parent a link. open() only looks. approve(), decline() and
 * block() are the parent's answers. For an account that already exists, approve()
 * opens it at once. For somebody with no account yet, approve() e-mails a code
 * for the child: redeem() takes the code and gives back a ticket, and use()
 * ties the approval to the new account (and e-mails the parent again).
 * newCode(), withdraw(), undo() and lostLink() come afterwards.
 *
 * What is held: the parent's address (encrypted, plus a keyed hash of it),
 * hashes of the link and code, and the two year-end dates. Nothing about a
 * child who has no account yet. No e-mail carries anything a child typed, a
 * name or an app's name, and no parent action goes to ActivityLogger.
 * (The e-mail queue does hold the address, link and code until it is cleared.)
 *
 * 🔒 A page using this must take the parent's address, the link token and the
 *    code out of $_POST and the address bar's reach of ErrorLogger, and must act
 *    only on a button press, never on opening a link.
 *
 * Every change runs under one database lock, so two at once cannot both pass a
 * limit or use the same link or code. Do not call these inside a database
 * transaction: the lock is let go before the caller commits.
 *
 * @see _database/migrations/066_parent_approval.sql
 */

// 🚫 Prevent direct access
if (!defined('SIGNULA_INIT')) {
    http_response_code(403);
    die('Direct access not permitted');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'AgeRule.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'LogoutService.php';

class ParentApproval
{
    public const SETTING_DAILY_CAP = 'compliance.age_gate.parent_daily_cap';

    /** A request, and each code, is good for this long */
    public const DAYS = 7;

    /**
     * Requests to one address in DAYS, and, counted apart, lost-link e-mails to
     * it, so that asking cannot stop a parent getting their links back
     */
    public const EMAILS_PER_ADDRESS = 3;
    public const REQUESTS_PER_BROWSER = 3;
    public const REQUESTS_PER_NETWORK = 20;
    public const LOST_LINKS_PER_BROWSER = 3;
    public const LOST_LINKS_PER_NETWORK = 20;
    public const CODE_TRIES_PER_HOUR = 10;
    public const APPROVALS_PER_ADDRESS = 6;

    public const PAGE = '/parent-approval';

    /** New codes, and undos, for one approval in a day (withdraw is bounded by undo) */
    public const NEW_CODES_PER_DAY = 3;
    public const UNDOS_PER_DAY = 3;

    /** Has migration 066 been run? */
    public static function ready(): bool
    {
        try {
            return (int) (Database::fetchOne(
                "SELECT COUNT(*) AS n FROM information_schema.TABLES
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('tblParentApprovals', 'tblParentAddressBlocks')"
            )['n'] ?? 0) === 2;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Has migration 070 (the parent's choice about other companies' apps) been run? */
    public static function otherAppsReady(): bool
    {
        try {
            return Database::fetchOne(
                "SELECT 1 AS x FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblParentApprovals' AND COLUMN_NAME = 'otherApps'"
            ) !== null;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Has a parent allowed this account's child to use other companies' apps? No unless they said so. */
    public static function allowsOtherApps(int $userID): bool
    {
        return self::otherAppsReady() && Database::fetchOne(
            "SELECT 1 AS x FROM tblParentApprovals WHERE userID = ? AND status = 'used' AND otherApps = 1 LIMIT 1",
            [$userID],
            'i'
        ) !== null;
    }

    /**
     * The parent allows other companies' apps, or stops them. Off until they
     * say otherwise. Stopping also ends what those apps already hold.
     *
     * @return string 'ok', 'gone' or 'unavailable'
     */
    public static function setOtherApps(#[\SensitiveParameter] string $token, bool $allow): string
    {
        $stop = null;
        $result = self::locked(function () use ($token, $allow, &$stop): string {
            $row = self::byLink($token);
            if ($row === null || !self::otherAppsReady()
                || !in_array($row['status'], ['approved', 'redeemed', 'used'], true)) {
                return 'gone';
            }
            Database::query(
                "UPDATE tblParentApprovals SET otherApps = ? WHERE approvalID = ?",
                [$allow ? 1 : 0, $row['approvalID']],
                'ii'
            );
            if (!$allow && $row['userID'] !== null) {
                $stop = (int) $row['userID'];
            }

            return 'ok';
        });
        if ($stop !== null) {
            LogoutService::otherAppsEnded($stop, 'parent_other_apps');
        }

        return $result;
    }

    private const CODE_LETTERS = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
    private const CODE_LENGTH = 10;

    // ========================================================================
    // ✉️ ASKING
    // ========================================================================

    /**
     * Ask a parent. The answer is the same whether the address is known,
     * unknown, blocked or has had its share of e-mails.
     *
     * @param string      $browserKey something random that stays with the browser
     * @param int|null    $userID     an account waiting for a parent, or null
     *                                when there is no account yet
     * @param string|null $childUntil from AgeRule::decide(); read from the
     *                                account when there is one
     * @param string|null $childEmail the child's address, if a page has it
     * @return string 'sent', 'invalid', 'same_address', 'too_many' (this browser
     *         or network) or 'unavailable'
     */
    public static function ask(
        #[\SensitiveParameter] string $parentEmail,
        string $browserKey,
        string $ip,
        ?int $userID = null,
        ?string $childUntil = null,
        ?string $parentUntil = null,
        ?string $childEmail = null
    ): string {
        if (!AgeRule::isOn()) {
            return 'unavailable';
        }
        $parentEmail = trim($parentEmail);
        if (!self::isAddress($parentEmail)) {
            return 'invalid';
        }
        if ($userID !== null) {
            try {
                $account = Database::fetchOne(
                    "SELECT email, childUntil, parentUntil FROM tblUsers
                     WHERE userID = ? AND ageStatus = 'waiting_parent' AND deletedAt IS NULL",
                    [$userID],
                    'i'
                );
            } catch (\Throwable $e) {
                $account = null;
            }
            if ($account === null) {
                return 'unavailable';
            }
            [$childEmail, $childUntil, $parentUntil] = [$account['email'], $account['childUntil'], $account['parentUntil']];
        }
        if ($childEmail !== null && self::sameAddress($parentEmail, $childEmail)) {
            return 'same_address';
        }

        return self::locked(function () use ($parentEmail, $browserKey, $ip, $userID, $childUntil, $parentUntil): string {
            $refusal = self::countRequest($browserKey, $ip);
            if ($refusal !== null) {
                return $refusal;
            }

            $hash = self::addressHash($parentEmail);
            if (self::isAddressBlocked($hash) || !self::mayEmail($hash)) {
                return 'sent';
            }

            $token = bin2hex(random_bytes(32));
            $approvalID = Database::insert(
                "INSERT INTO tblParentApprovals
                    (userID, childUntil, parentUntil, parentEmail, parentEmailHash, linkHash, expiresAt)
                 VALUES (?, ?, ?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL ? DAY))",
                [$userID, $childUntil, $parentUntil, SecurityUtils::encrypt($parentEmail), $hash,
                    self::linkHash($token), self::DAYS],
                'isssssi'
            );
            if (!self::send($parentEmail, 'parent_approval_request', ['link' => self::link($token), 'days' => self::DAYS])) {
                Database::query("DELETE FROM tblParentApprovals WHERE approvalID = ?", [$approvalID], 'i');

                return 'unavailable';
            }

            return 'sent';
        });
    }

    /**
     * A parent who lost their link: new links for everything still open at that
     * address. Same answer whatever the address. Old links stop working, but
     * only once the new ones are queued.
     *
     * It has its own limits: requests (which a child or a stranger can make)
     * must not use up what a parent needs to withdraw. "Never e-mail me again"
     * does not stop it, because approvals given before stay in force.
     *
     * @return string as ask(), without 'same_address'
     */
    public static function lostLink(
        #[\SensitiveParameter] string $parentEmail,
        string $browserKey,
        string $ip
    ): string {
        $parentEmail = trim($parentEmail);
        if (!self::isAddress($parentEmail)) {
            return 'invalid';
        }

        return self::locked(function () use ($parentEmail, $browserKey, $ip): string {
            $browser = self::hash('parent-browser', $browserKey);
            $network = self::networkKey($ip);
            if (self::counted($browser, 'parent_lost', 86400) >= self::LOST_LINKS_PER_BROWSER
                || self::counted($network, 'parent_lost', 86400) >= self::LOST_LINKS_PER_NETWORK) {
                return 'too_many';
            }
            // Asked before the address is looked up, so the answer says nothing
            // about it; only e-mails really sent are counted towards it
            if (self::counted('site', 'parent_lost_daily', 86400) >= self::dailyCap()) {
                self::alertDailyCap();

                return 'unavailable';
            }
            self::count($browser, 'parent_lost', 86400);
            self::count($network, 'parent_lost', 86400);

            $hash = self::addressHash($parentEmail);
            $open = Database::fetchAll(
                "SELECT approvalID, parentEmail FROM tblParentApprovals
                 WHERE parentEmailHash = ? AND NOT EXISTS (SELECT 1 FROM tblUsers u
                   WHERE u.userID = tblParentApprovals.userID AND u.deletedAt IS NOT NULL)
                   AND ((status = 'pending' AND expiresAt > NOW())
                    OR status IN ('approved', 'redeemed', 'used')
                    OR (status = 'withdrawn' AND withdrawnAt > DATE_SUB(NOW(), INTERVAL ? DAY)))
                 ORDER BY (status = 'pending'), approvalID DESC LIMIT 20",
                [$hash, self::undoDays()],
                'si'
            );
            $window = self::DAYS * 86400;
            if ($open === [] || self::counted($hash, 'parent_lost_email', $window) >= self::EMAILS_PER_ADDRESS) {
                return 'sent';
            }

            $tokens = [];
            foreach ($open as $row) {
                $tokens[(int) $row['approvalID']] = bin2hex(random_bytes(32));
            }
            // To the address as the parent gave it when asked, not as typed now
            $queued = self::send(
                SecurityUtils::decrypt($open[0]['parentEmail']),
                'parent_approval_lost_link',
                ['links' => implode("\n", array_map([self::class, 'link'], $tokens))]
            );
            if (!$queued) {
                return 'unavailable';
            }
            foreach ($tokens as $approvalID => $token) {
                Database::query(
                    "UPDATE tblParentApprovals SET linkHash = ? WHERE approvalID = ?",
                    [self::linkHash($token), $approvalID],
                    'si'
                );
            }
            self::count($hash, 'parent_lost_email', $window);
            self::count('site', 'parent_lost_daily', 86400);

            return 'sent';
        });
    }

    // ========================================================================
    // 👪 THE PARENT'S LINK
    // ========================================================================

    /**
     * What a link is for. Changes nothing.
     *
     * @return array{status:string, existingAccount:bool, canUndo:bool}|null
     *         null: the link is wrong, expired, or already answered "no"
     */
    public static function open(#[\SensitiveParameter] string $token): ?array
    {
        try {
            $row = self::byLink($token);
        } catch (\Throwable $e) {
            error_log('ParentApproval: ' . get_class($e) . ' in open()');

            return null;
        }
        if ($row === null) {
            return null;
        }

        return [
            'status' => $row['status'],
            'existingAccount' => $row['userID'] !== null,
            'canUndo' => (bool) $row['canUndo'],
            'otherApps' => !empty($row['otherApps']),
        ];
    }

    /**
     * The parent says yes. Once only.
     *
     * @return string 'ok', 'gone' (nothing left to approve), 'limit' (too many
     *         approvals at this address), 'same_address' or 'unavailable'
     */
    public static function approve(#[\SensitiveParameter] string $token): string
    {
        return self::locked(function () use ($token): string {
            $row = self::byLink($token);
            if ($row === null || $row['status'] !== 'pending') {
                return 'gone';
            }
            if (self::workingApprovals($row['parentEmailHash']) >= self::APPROVALS_PER_ADDRESS) {
                return 'limit';
            }
            $email = SecurityUtils::decrypt($row['parentEmail']);
            $link = self::link($token);

            if ($row['userID'] === null) {
                $code = self::newCodeValue();
                Database::query(
                    "UPDATE tblParentApprovals
                     SET status = 'approved', approvedAt = NOW(), codeHash = ?,
                         codeExpiresAt = DATE_ADD(NOW(), INTERVAL ? DAY)
                     WHERE approvalID = ? AND status = 'pending'",
                    [self::codeHash($code), self::DAYS, $row['approvalID']],
                    'sii'
                );
                if (Database::getAffectedRows() !== 1) {
                    return 'gone';
                }
                self::send($email, 'parent_approval_code', ['code' => $code, 'link' => $link, 'days' => self::DAYS]);

                return 'ok';
            }

            $account = Database::fetchOne(
                "SELECT email FROM tblUsers
                 WHERE userID = ? AND ageStatus = 'waiting_parent' AND deletedAt IS NULL",
                [$row['userID']],
                'i'
            );
            if ($account === null) {
                return 'gone';
            }
            if (self::sameAddress($email, $account['email'])) {
                return 'same_address';
            }
            if (!self::openWaitingAccount((int) $row['userID'], (int) $row['approvalID'])) {
                return 'gone';
            }
            self::send($email, 'parent_approval_done', ['link' => $link]);

            return 'ok';
        });
    }

    /**
     * All of an approval for an account that exists, or none of it. The account
     * comes first: that waits for the deletion job if it has the row, and then
     * finds nothing to open.
     */
    private static function openWaitingAccount(int $userID, int $approvalID): bool
    {
        Database::beginTransaction();
        try {
            Database::query(
                "UPDATE tblUsers SET ageStatus = 'child'
                 WHERE userID = ? AND ageStatus = 'waiting_parent' AND deletedAt IS NULL",
                [$userID],
                'i'
            );
            if (Database::getAffectedRows() !== 1) {
                Database::rollback();

                return false;
            }
            Database::query(
                "UPDATE tblParentApprovals SET status = 'used', approvedAt = NOW()
                 WHERE approvalID = ? AND status = 'pending'",
                [$approvalID],
                'i'
            );
            if (Database::getAffectedRows() !== 1) {
                Database::rollback();

                return false;
            }
            self::cancelWaitingDeletion($userID);
            // Any other request for this account has its answer now
            Database::query(
                "UPDATE tblParentApprovals SET status = 'cancelled' WHERE userID = ? AND status = 'pending'",
                [$userID],
                'i'
            );
            Database::commit();

            return true;
        } catch (\Throwable $e) {
            Database::rollback();
            throw $e;
        }
    }

    /** The parent says no. @return string 'ok' or 'gone' */
    public static function decline(#[\SensitiveParameter] string $token): string
    {
        return self::locked(function () use ($token): string {
            Database::query(
                "UPDATE tblParentApprovals SET status = 'declined'
                 WHERE linkHash = ? AND status = 'pending' AND expiresAt > NOW()",
                [self::linkHash($token)],
                's'
            );

            return Database::getAffectedRows() === 1 ? 'ok' : 'gone';
        });
    }

    /**
     * "Never e-mail me again": no more requests reach this address, and those
     * waiting are dropped. Approvals already given stay, to be withdrawn.
     *
     * @return string 'ok' or 'gone'
     */
    public static function block(#[\SensitiveParameter] string $token): string
    {
        return self::locked(function () use ($token): string {
            $row = self::byLink($token);
            if ($row === null) {
                return 'gone';
            }
            Database::query(
                "INSERT IGNORE INTO tblParentAddressBlocks (emailHash) VALUES (?)",
                [$row['parentEmailHash']],
                's'
            );
            Database::query(
                "UPDATE tblParentApprovals SET status = 'blocked' WHERE parentEmailHash = ? AND status = 'pending'",
                [$row['parentEmailHash']],
                's'
            );

            return 'ok';
        });
    }

    /**
     * A fresh code, where no account has used the approval yet. The old one
     * stops working.
     *
     * @return string 'ok', 'gone', 'limit', 'too_many' or 'unavailable'
     */
    public static function newCode(#[\SensitiveParameter] string $token): string
    {
        return self::locked(function () use ($token): string {
            $row = self::byLink($token);
            if ($row === null || $row['userID'] !== null || !in_array($row['status'], ['approved', 'redeemed'], true)) {
                return 'gone';
            }
            if (self::workingApprovals($row['parentEmailHash'], (int) $row['approvalID']) >= self::APPROVALS_PER_ADDRESS) {
                return 'limit';
            }
            if (!self::allowAgain($row, 'parent_newcode', self::NEW_CODES_PER_DAY)) {
                return 'too_many';
            }
            $code = self::newCodeValue();
            Database::query(
                "UPDATE tblParentApprovals
                 SET status = 'approved', codeHash = ?, codeExpiresAt = DATE_ADD(NOW(), INTERVAL ? DAY)
                 WHERE approvalID = ?",
                [self::codeHash($code), self::DAYS, $row['approvalID']],
                'sii'
            );
            self::send(
                SecurityUtils::decrypt($row['parentEmail']),
                'parent_approval_code',
                ['code' => $code, 'link' => self::link($token), 'days' => self::DAYS]
            );

            return 'ok';
        });
    }

    /**
     * Take an approval back. An account that relies on it stops at once and is
     * signed out everywhere; it can be undone for a few days (block 6 closes it
     * after that).
     *
     * @return string 'ok', 'gone', 'not_needed' (old enough now) or 'unavailable'
     */
    public static function withdraw(#[\SensitiveParameter] string $token): string
    {
        $closed = null;
        $result = self::locked(function () use ($token, &$closed): string {
            $row = self::byLink($token);
            if ($row === null || !in_array($row['status'], ['approved', 'redeemed', 'used'], true)) {
                return 'gone';
            }
            if ($row['parentUntil'] !== null && $row['parentUntil'] < date('Y-m-d')) {
                return 'not_needed';
            }
            Database::query(
                "UPDATE tblParentApprovals
                 SET status = 'withdrawn', statusBeforeWithdrawal = ?, withdrawnAt = NOW()
                 WHERE approvalID = ?",
                [$row['status'], $row['approvalID']],
                'si'
            );
            if ($row['userID'] !== null) {
                Database::query(
                    "UPDATE tblUsers SET ageStatus = 'withdrawn' WHERE userID = ? AND ageStatus = 'child'",
                    [$row['userID']],
                    'i'
                );
                if (Database::getAffectedRows() === 1) {
                    $closed = (int) $row['userID'];
                }
            }
            self::send(
                SecurityUtils::decrypt($row['parentEmail']),
                'parent_approval_withdrawn',
                ['link' => self::link($token), 'days' => self::undoDays()]
            );

            return 'ok';
        });
        if ($closed !== null) {
            LogoutService::accountClosed($closed, 'parent_withdrawn');
        }

        return $result;
    }

    /** Put a withdrawn approval back. @return string 'ok', 'gone', 'limit', 'too_many' or 'unavailable' */
    public static function undo(#[\SensitiveParameter] string $token): string
    {
        return self::locked(function () use ($token): string {
            $row = self::byLink($token);
            if ($row === null || !$row['canUndo']) {
                return 'gone';
            }
            if (self::workingApprovals($row['parentEmailHash']) >= self::APPROVALS_PER_ADDRESS) {
                return 'limit';
            }
            if (!self::allowAgain($row, 'parent_undo', self::UNDOS_PER_DAY)) {
                return 'too_many';
            }
            Database::query(
                "UPDATE tblParentApprovals
                 SET status = statusBeforeWithdrawal, statusBeforeWithdrawal = NULL, withdrawnAt = NULL
                 WHERE approvalID = ?",
                [$row['approvalID']],
                'i'
            );
            if ($row['userID'] !== null) {
                Database::query(
                    "UPDATE tblUsers SET ageStatus = 'child' WHERE userID = ? AND ageStatus = 'withdrawn'",
                    [$row['userID']],
                    'i'
                );
                self::cancelWaitingDeletion((int) $row['userID']);
            }
            self::send(
                SecurityUtils::decrypt($row['parentEmail']),
                'parent_approval_restored',
                ['link' => self::link($token)]
            );

            return 'ok';
        });
    }

    // ========================================================================
    // 🧒 THE CHILD'S CODE
    // ========================================================================

    /**
     * Take the code a parent passed on. It works once. Keep the answer in the
     * session and hand the ticket to use() when the account is made. A new code
     * from the parent cancels the ticket.
     *
     * @return array{result:string, ticket?:string, childUntil?:?string, parentUntil?:?string}
     *         result: 'ok', 'wrong', 'too_many' or 'unavailable'
     */
    public static function redeem(#[\SensitiveParameter] string $code, string $browserKey, string $ip): array
    {
        $answer = ['result' => 'wrong'];
        $result = self::locked(function () use ($code, $browserKey, $ip, &$answer): string {
            $who = [self::hash('parent-browser', $browserKey), self::networkKey($ip)];
            foreach ($who as $key) {
                if (self::counted($key, 'parent_code', 3600) >= self::CODE_TRIES_PER_HOUR) {
                    return 'too_many';
                }
            }
            foreach ($who as $key) {
                self::count($key, 'parent_code', 3600);
            }

            $row = Database::fetchOne(
                "SELECT approvalID, childUntil, parentUntil FROM tblParentApprovals
                 WHERE codeHash = ? AND status = 'approved' AND userID IS NULL AND codeExpiresAt > NOW()",
                [self::codeHash($code)],
                's'
            );
            if ($row === null) {
                return 'wrong';
            }
            Database::query(
                "UPDATE tblParentApprovals SET status = 'redeemed'
                 WHERE approvalID = ? AND status = 'approved'",
                [$row['approvalID']],
                'i'
            );
            if (Database::getAffectedRows() !== 1) {
                return 'wrong';
            }
            $answer = ['result' => 'ok', 'ticket' => self::codeHash($code),
                'childUntil' => $row['childUntil'], 'parentUntil' => $row['parentUntil']];

            return 'ok';
        });

        return $result === 'ok' ? $answer : ['result' => $result];
    }

    /**
     * Tie a redeemed approval to the account just made, and mark the account as
     * an approved child's.
     *
     * @return string 'ok', 'gone', 'same_address' (the account's address is the
     *         parent's) or 'unavailable'. Anything but 'ok' means the account
     *         has no approval.
     */
    public static function use(#[\SensitiveParameter] string $ticket, int $userID): string
    {
        return self::locked(function () use ($ticket, $userID): string {
            $row = Database::fetchOne(
                "SELECT approvalID, parentEmail, childUntil, parentUntil FROM tblParentApprovals
                 WHERE codeHash = ? AND status = 'redeemed' AND userID IS NULL AND codeExpiresAt > NOW()",
                [$ticket],
                's'
            );
            $account = Database::fetchOne(
                "SELECT email, ageStatus FROM tblUsers WHERE userID = ? AND deletedAt IS NULL",
                [$userID],
                'i'
            );
            if ($row === null || $account === null
                || in_array($account['ageStatus'], ['adult', 'refused', 'withdrawn'], true)) {
                return 'gone';
            }
            // One approval each: a second one must not undo a parent's "no"
            $answered = Database::fetchOne(
                "SELECT 1 AS x FROM tblParentApprovals WHERE userID = ? AND status IN ('used', 'withdrawn') LIMIT 1",
                [$userID],
                'i'
            );
            if ($answered !== null) {
                return 'gone';
            }
            if (self::sameAddress(SecurityUtils::decrypt($row['parentEmail']), $account['email'])) {
                return 'same_address';
            }
            Database::query(
                "UPDATE tblParentApprovals SET status = 'used', userID = ?
                 WHERE approvalID = ? AND status = 'redeemed' AND userID IS NULL",
                [$userID, $row['approvalID']],
                'ii'
            );
            if (Database::getAffectedRows() !== 1) {
                return 'gone';
            }
            // The later of the account's dates and the approval's: a code made for
            // an older child must not end a younger one's protection early
            Database::query(
                "UPDATE tblUsers SET ageStatus = 'child',
                     childUntil = COALESCE(GREATEST(childUntil, ?), childUntil, ?),
                     parentUntil = COALESCE(GREATEST(parentUntil, ?), parentUntil, ?)
                 WHERE userID = ?",
                [$row['childUntil'], $row['childUntil'], $row['parentUntil'], $row['parentUntil'], $userID],
                'ssssi'
            );
            // The approval carries the account's dates: withdraw() reads them,
            // and the parent must be able to for as long as the account needs it
            Database::query(
                "UPDATE tblParentApprovals a JOIN tblUsers u ON u.userID = a.userID
                 SET a.childUntil = u.childUntil, a.parentUntil = u.parentUntil
                 WHERE a.approvalID = ?",
                [$row['approvalID']],
                'i'
            );
            self::cancelWaitingDeletion($userID);
            self::tellAccountCreated((int) $row['approvalID'], SecurityUtils::decrypt($row['parentEmail']));

            return 'ok';
        });
    }

    /**
     * The second e-mail: an account now exists. It carries a new link (only the
     * old one's hash is kept), which replaces the old once it is queued.
     */
    private static function tellAccountCreated(int $approvalID, #[\SensitiveParameter] string $email): void
    {
        $token = bin2hex(random_bytes(32));
        if (self::send($email, 'parent_approval_account_created', ['link' => self::link($token)])) {
            Database::query(
                "UPDATE tblParentApprovals SET linkHash = ? WHERE approvalID = ?",
                [self::linkHash($token), $approvalID],
                'si'
            );
        }
    }

    /** An approval ends the deletion scheduled while the account waited */
    private static function cancelWaitingDeletion(int $userID): void
    {
        Database::query(
            "UPDATE tblUsers
             SET deletionRequestedAt = NULL, deletionScheduledFor = NULL, deletionReason = NULL
             WHERE userID = ? AND BINARY deletionReason = 'age_rule' AND ageStatus = 'child'",
            [$userID],
            'i'
        );
        Database::query(
            "UPDATE tblUsers SET ageDeadline = NULL WHERE userID = ? AND ageStatus = 'child'",
            [$userID],
            'i'
        );
    }

    // ========================================================================
    // 🔧 ADDRESSES
    // ========================================================================

    /** Two spellings of one mailbox: capitals, "+tags" and Gmail's dots are ignored */
    public static function sameAddress(string $a, string $b): bool
    {
        return self::mailbox($a) === self::mailbox($b);
    }

    private static function mailbox(string $email): string
    {
        $email = strtolower(trim($email));
        $at = strrpos($email, '@');
        if ($at === false) {
            return $email;
        }
        $name = explode('+', substr($email, 0, $at), 2)[0];
        $domain = rtrim(substr($email, $at + 1), '.');
        if ($domain === 'gmail.com' || $domain === 'googlemail.com') {
            return str_replace('.', '', $name) . '@gmail.com';
        }

        return $name . '@' . $domain;
    }

    private static function isAddress(string $email): bool
    {
        // No quoted names or address literals: "mum"@x and "m\um"@x are one
        // mailbox with mum@x, but would be counted and blocked separately
        return strlen($email) <= 255 && strpbrk($email, '"\\[') === false
            && filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    }

    private static function addressHash(string $email): string
    {
        return self::hash('parent-email', self::mailbox($email));
    }

    private static function isAddressBlocked(string $hash): bool
    {
        return Database::fetchOne("SELECT 1 AS x FROM tblParentAddressBlocks WHERE emailHash = ?", [$hash], 's') !== null;
    }

    // ========================================================================
    // 🔧 LIMITS (call only while locked)
    // ========================================================================

    /**
     * The limits that say nothing about the parent's address. Counts this
     * request if it is allowed.
     *
     * @return string|null why not, or null to carry on
     */
    private static function countRequest(string $browserKey, string $ip): ?string
    {
        $browser = self::hash('parent-browser', $browserKey);
        $network = self::networkKey($ip);
        if (self::counted($browser, 'parent_request', 86400) >= self::REQUESTS_PER_BROWSER
            || self::counted($network, 'parent_request', 86400) >= self::REQUESTS_PER_NETWORK) {
            return 'too_many';
        }
        if (self::counted('site', 'parent_daily', 86400) >= self::dailyCap()) {
            self::alertDailyCap();

            return 'unavailable';
        }
        self::count($browser, 'parent_request', 86400);
        self::count($network, 'parent_request', 86400);
        self::count('site', 'parent_daily', 86400);

        return null;
    }

    private static function dailyCap(): int
    {
        return max(0, (int) getSetting(self::SETTING_DAILY_CAP, 200));
    }

    /** Count one more use of a parent's button, if it is allowed today */
    private static function allowAgain(array $row, string $what, int $limit): bool
    {
        $key = self::hash('parent-approval', (string) $row['approvalID']);
        if (self::counted($key, $what, 86400) >= $limit) {
            return false;
        }
        self::count($key, $what, 86400);

        return true;
    }

    /** One IPv6 customer usually holds a whole /64, so that is counted as one */
    private static function networkKey(string $ip): string
    {
        $packed = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? inet_pton($ip) : false;
        // An IPv4 address written as IPv6 is counted whole
        if ($packed !== false && !str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")) {
            $ip = bin2hex(substr($packed, 0, 8)) . '/64';
        }

        return self::hash('parent-network', $ip);
    }

    /** May this address be sent one more e-mail? Counts it if so. */
    private static function mayEmail(string $hash): bool
    {
        $window = self::DAYS * 86400;
        if (self::counted($hash, 'parent_email', $window) >= self::EMAILS_PER_ADDRESS) {
            return false;
        }
        self::count($hash, 'parent_email', $window);

        return true;
    }

    private static function counted(string $key, string $what, int $seconds): int
    {
        return (int) Database::fetchOne(
            "SELECT COALESCE(SUM(requestCount), 0) AS n FROM tblRateLimits
             WHERE identifier = ? AND identifierType = 'ip' AND endpoint = ?
               AND windowStart > DATE_SUB(NOW(), INTERVAL ? SECOND)",
            [$key, $what, $seconds],
            'ssi'
        )['n'];
    }

    private static function count(string $key, string $what, int $seconds): void
    {
        Database::query(
            "INSERT INTO tblRateLimits (identifier, identifierType, endpoint, requestCount, windowStart, windowEnd)
             VALUES (?, 'ip', ?, 1, NOW(), DATE_ADD(NOW(), INTERVAL ? SECOND))
             ON DUPLICATE KEY UPDATE requestCount = requestCount + 1",
            [$key, $what, $seconds],
            'ssi'
        );
    }

    /** Approvals in force, or with a code still waiting to be used */
    private static function workingApprovals(string $hash, int $except = 0): int
    {
        return (int) Database::fetchOne(
            "SELECT COUNT(*) AS n FROM tblParentApprovals
             WHERE parentEmailHash = ? AND approvalID <> ?
               AND (status = 'used' OR (status IN ('approved', 'redeemed') AND codeExpiresAt > NOW()))",
            [$hash, $except],
            'si'
        )['n'];
    }

    /** Once a day at most */
    private static function alertDailyCap(): void
    {
        if (self::counted('site', 'parent_cap_alert', 86400) > 0) {
            return;
        }
        self::count('site', 'parent_cap_alert', 86400);

        $message = 'The daily limit on parent approval requests has been reached, so no more are being sent '
            . 'for now. If this is not real demand, somebody may be misusing the form. The limit is the setting '
            . self::SETTING_DAILY_CAP . '.';
        error_log('SIGNula: ' . $message);

        $to = array_column(Database::fetchAll(
            "SELECT email FROM tblUsers WHERE isSuperAdmin = 1 AND accountStatus = 'active' AND deletedAt IS NULL"
        ) ?? [], 'email');
        $to[] = (string) getSetting('admin.email', '');
        foreach (array_unique(array_filter($to)) as $recipient) {
            EmailService::queueEmail(
                recipientEmail: $recipient,
                subject: 'SIGNula: the daily limit on parent approval requests was reached',
                bodyHTML: null,
                bodyText: $message,
                priority: 2
            );
        }
    }

    // ========================================================================
    // 🔧 PLUMBING
    // ========================================================================

    /** @return array<string,mixed>|null a row whose link still works */
    private static function byLink(string $token): ?array
    {
        return Database::fetchOne(
            "SELECT *, (status = 'withdrawn' AND withdrawnAt > DATE_SUB(NOW(), INTERVAL ? DAY)) AS canUndo
             FROM tblParentApprovals
             WHERE linkHash = ? AND status NOT IN ('declined', 'blocked', 'cancelled')
               AND NOT EXISTS (SELECT 1 FROM tblUsers u
                   WHERE u.userID = tblParentApprovals.userID AND u.deletedAt IS NOT NULL)
               AND (status <> 'pending' OR expiresAt > NOW())",
            [self::undoDays(), self::linkHash($token)],
            'is'
        );
    }

    private static function undoDays(): int
    {
        return max(1, (int) getSetting('compliance.age_gate.close_days', 14));
    }

    private static function newCodeValue(): string
    {
        $code = '';
        for ($i = 0; $i < self::CODE_LENGTH; $i++) {
            $code .= self::CODE_LETTERS[random_int(0, strlen(self::CODE_LETTERS) - 1)];
        }

        return $code;
    }

    /** A code is short, so its hash is keyed; capitals, spaces and dashes do not matter */
    private static function codeHash(string $code): string
    {
        return self::hash('parent-code', strtoupper((string) preg_replace('/[\s-]+/', '', $code)));
    }

    private static function linkHash(string $token): string
    {
        return hash('sha256', $token);
    }

    private static function hash(string $purpose, string $value): string
    {
        $key = defined('ENCRYPTION_KEY') && ENCRYPTION_KEY !== '' ? ENCRYPTION_KEY : (string) getenv('ENCRYPTION_KEY');
        if ($key === '') {
            throw new RuntimeException('Encryption key not configured');
        }

        return hash_hmac('sha256', $purpose . ':' . $value, $key);
    }

    private static function link(string $token): string
    {
        return getSetting('url.base', 'https://SIGNula.id') . self::PAGE . '?token=' . $token;
    }

    /** @param array<string,int|string> $variables */
    private static function send(string $email, string $template, array $variables): bool
    {
        // No user ID: the parent's message is never tied to the child's account
        return EmailService::sendTemplateEmail($email, $template, $variables, null, 3);
    }

    /**
     * Run one at a time across the whole site (the scheduled work too).
     *
     * @param callable():string $work
     * @return string what $work returned, or 'unavailable' if the lock or
     *         migration 066 is missing
     */
    public static function locked(callable $work): string
    {
        $name = "CONCAT('signula_parent_', LEFT(SHA2(DATABASE(), 256), 32))";
        try {
            if ((int) (Database::fetchOne("SELECT GET_LOCK({$name}, 10) AS got")['got'] ?? 0) !== 1) {
                return 'unavailable';
            }
        } catch (\Throwable $e) {
            error_log('ParentApproval: ' . $e->getMessage());

            return 'unavailable';
        }
        try {
            return $work();
        } catch (\Throwable $e) {
            // The type and place only: a message could repeat an address
            error_log('ParentApproval: ' . get_class($e) . ' at ' . basename($e->getFile()) . ':' . $e->getLine());

            return 'unavailable';
        } finally {
            Database::fetchOne("SELECT RELEASE_LOCK({$name}) AS released");
        }
    }
}
