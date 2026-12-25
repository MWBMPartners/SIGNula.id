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
 * 🚪 What the age rule (#170) does with an answer from /age-check
 * ============================================================================
 *
 * /age-check works out the answer with AgeRule and leaves behind one of:
 *   - a pass in the session, good for 30 minutes and one new account, holding
 *     only childUntil and when it runs out; or
 *   - for somebody too young, a signed cookie holding only when it runs out,
 *     which stops new sign-ups from that browser for 24 hours; or
 *   - for somebody who needs a parent, the two year-end dates for 30 minutes,
 *     so that they can ask one or type a parent's code. A code that is taken
 *     turns into a pass holding its ticket: the account is made as
 *     'waiting_parent' and only ParentApproval::use() opens it.
 *
 * Neither holds the date of birth or the country.
 *
 * An existing account's answer is written to the account instead
 * (answerForAccount()).
 *
 * 🔒 EVERY code path that creates an account must ask forNewAccount() first and
 *    write the columns it returns (AccountCreationGateTest checks this).
 */

// 🚫 Prevent direct access
if (!defined('SIGNULA_INIT')) {
    http_response_code(403);
    die('Direct access not permitted');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'AgeRule.php';

class AgeGate
{
    public const SESSION_KEY = 'age_pass';
    public const PARENT_KEY = 'age_parent';
    /** A random value that stays with the browser, for the parent limits */
    public const BROWSER_COOKIE = 'SIGNULA_PARENT_ASK';
    public const PASS_SECONDS = 1800;
    public const BLOCK_COOKIE = 'SIGNULA_AGE_WAIT';
    public const BLOCK_SECONDS = 86400;
    /** Marks a deletion this rule scheduled, apart from one the person asked for */
    public const DELETION_REASON = 'age_rule';

    public const UNAVAILABLE_MESSAGE = 'New accounts are not available at the moment. If you already have one, you can still sign in.';

    /**
     * May an account be created in this request?
     *
     * @return array<string,?string>|null null: no. An empty array: yes, the rule
     *         is off and nothing extra is stored. Otherwise: yes, and the new
     *         row must be given these columns (ageStatus, childUntil). After the
     *         row exists, call accountCreated().
     */
    public static function forNewAccount(): ?array
    {
        if (!AgeRule::isOn()) {
            return [];
        }
        // Without the columns the answer cannot be stored
        if (!AgeRule::ready() || self::isBlocked()) {
            return null;
        }

        $pass = $_SESSION[self::SESSION_KEY] ?? null;
        if (!is_array($pass) || (int) ($pass['expires'] ?? 0) <= time()) {
            unset($_SESSION[self::SESSION_KEY]);
            return null;
        }

        $childUntil = $pass['childUntil'] ?? null;
        // With a parent's code the account waits until the approval is tied to it
        if (isset($pass['ticket'])) {
            return ['ageStatus' => 'waiting_parent', 'childUntil' => $childUntil];
        }

        return ['ageStatus' => $childUntil === null ? 'adult' : 'child', 'childUntil' => $childUntil];
    }

    /** Somebody has passed the check: they may create one account */
    public static function grant(?string $childUntil): void
    {
        $_SESSION[self::SESSION_KEY] = ['childUntil' => $childUntil, 'expires' => time() + self::PASS_SECONDS];
    }

    /** Forget the pass: it has been used, or a later answer replaces it */
    public static function clear(): void
    {
        unset($_SESSION[self::SESSION_KEY], $_SESSION[self::PARENT_KEY]);
    }

    /** This browser's own answer needs a parent: remember only the two dates */
    public static function needsParent(?string $childUntil, ?string $parentUntil): void
    {
        self::clear();
        $_SESSION[self::PARENT_KEY] = [
            'childUntil' => $childUntil, 'parentUntil' => $parentUntil, 'expires' => time() + self::PASS_SECONDS,
        ];
    }

    /** @return array{childUntil:?string, parentUntil:?string}|null */
    public static function parentPending(): ?array
    {
        $pending = $_SESSION[self::PARENT_KEY] ?? null;

        return is_array($pending) && (int) ($pending['expires'] ?? 0) > time() ? $pending : null;
    }

    /**
     * A parent's code has been taken: one account may be made. The dates are
     * the later of the child's own and the code's.
     */
    public static function grantWithApproval(
        #[\SensitiveParameter] string $ticket,
        ?string $childUntil,
        ?string $parentUntil
    ): void {
        self::clear();
        $_SESSION[self::SESSION_KEY] = [
            'childUntil' => $childUntil, 'parentUntil' => $parentUntil, 'ticket' => $ticket,
            'expires' => time() + self::PASS_SECONDS,
        ];
    }

    /**
     * Call once the new account is stored (and committed): ties a parent's
     * approval to it and forgets the pass.
     *
     * @return bool false if the account needed an approval and did not get one:
     *         it is left waiting for a parent, with a deletion date
     */
    public static function accountCreated(int $userID): bool
    {
        $pass = $_SESSION[self::SESSION_KEY] ?? null;
        self::clear();
        if (!is_array($pass) || !isset($pass['ticket'])) {
            return true;
        }
        try {
            Database::query(
                "UPDATE tblUsers SET parentUntil = ? WHERE userID = ? AND ageStatus = 'waiting_parent'",
                [$pass['parentUntil'], $userID],
                'si'
            );
            self::scheduleWaitingDeletion($userID);
            require_once __DIR__ . DIRECTORY_SEPARATOR . 'ParentApproval.php';

            return ParentApproval::use((string) $pass['ticket'], $userID) === 'ok';
        } catch (\Throwable $e) {
            // The account exists and stays closed to use
            error_log('AgeGate::accountCreated: ' . get_class($e));

            return false;
        }
    }

    /**
     * An account waiting for a parent is deleted if none approves in time. The
     * date is set once, so that asking for deletion and cancelling cannot push
     * it back. A deletion the person already asked for keeps its own date.
     */
    public static function scheduleWaitingDeletion(int $userID): void
    {
        $days = max(1, (int) getSetting('compliance.age_gate.waiting_days', 30));
        Database::query(
            "UPDATE tblUsers SET ageDeadline = DATE_ADD(NOW(), INTERVAL ? DAY)
             WHERE userID = ? AND ageStatus = 'waiting_parent' AND ageDeadline IS NULL",
            [$days, $userID],
            'ii'
        );
        Database::query(
            "UPDATE tblUsers
             SET deletionRequestedAt = NOW(), deletionScheduledFor = ageDeadline, deletionReason = ?
             WHERE userID = ? AND ageStatus = 'waiting_parent' AND deletionRequestedAt IS NULL",
            [self::DELETION_REASON, $userID],
            'si'
        );
    }

    /** The key the parent limits count this browser by; sets the cookie if new */
    public static function browserKey(): string
    {
        $key = $_COOKIE[self::BROWSER_COOKIE] ?? null;
        if (!is_string($key) || preg_match('/^[0-9a-f]{32}\z/', $key) !== 1) {
            $key = bin2hex(random_bytes(16));
            setcookie(self::BROWSER_COOKIE, $key, [
                'expires' => time() + 30 * 86400,
                'path' => '/',
                'secure' => defined('ENVIRONMENT') && ENVIRONMENT === 'production',
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
            $_COOKIE[self::BROWSER_COOKIE] = $key;
        }

        return $key;
    }

    /** Too young: no new sign-up from this browser for 24 hours */
    public static function block(): void
    {
        self::clear();

        $value = self::signedExpiry(time() + self::BLOCK_SECONDS);
        setcookie(self::BLOCK_COOKIE, $value, [
            'expires' => time() + self::BLOCK_SECONDS,
            'path' => '/',
            'secure' => defined('ENVIRONMENT') && ENVIRONMENT === 'production',
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        $_COOKIE[self::BLOCK_COOKIE] = $value;
    }

    public static function isBlocked(): bool
    {
        $value = $_COOKIE[self::BLOCK_COOKIE] ?? null;
        if (!is_string($value)) {
            return false;
        }
        $expires = (int) strtok($value, '.');

        return $expires > time() && hash_equals(self::signedExpiry($expires), $value);
    }

    /**
     * For a refused person who came from an app: the address that sends them
     * back with "access_denied" and no reason. Null unless the request they came
     * with is still a valid one from a registered app.
     */
    public static function backToApp(string $returnTo): ?string
    {
        if (parse_url($returnTo, PHP_URL_PATH) !== '/oauth/authorize-idp') {
            return null;
        }
        parse_str((string) parse_url($returnTo, PHP_URL_QUERY), $params);
        foreach ($params as $value) {
            if (!is_string($value)) {
                return null;
            }
        }

        $clientID = $params['client_id'] ?? '';
        $client = $clientID !== '' ? OAuthClientManager::getClient($clientID) : null;
        $check = OAuthAuthorizeService::validateAuthorizeRequest($params, $client);
        if (!$check['ok']) {
            return null;
        }

        return OAuthAuthorizeService::buildRedirectUrl((string) $check['redirectUri'], [
            'error' => 'access_denied',
            'state' => $check['state'],
        ]);
    }

    /**
     * Record a signed-in, never-asked account's answer.
     *
     * @param array{outcome:string, childUntil:?string, parentUntil:?string} $result from AgeRule::decide()
     * @return string 'account' (nothing stops it, or it was answered already,
     *         for example from a second browser), 'waiting', 'closed', or
     *         'review' for a super administrator under age, whose account is
     *         left as it was
     */
    public static function answerForAccount(int $userID, array $result): string
    {
        if ($result['outcome'] === AgeRule::ACCOUNT) {
            Database::query(
                "UPDATE tblUsers SET ageStatus = ?, childUntil = ? WHERE userID = ? AND ageStatus IS NULL",
                [$result['childUntil'] === null ? 'adult' : 'child', $result['childUntil'], $userID],
                'ssi'
            );
            ActivityLogger::log($userID, 'age_checked', 'security', 'info', 'Age check answered');

            return 'account';
        }

        $user = Database::fetchOne("SELECT email, isSuperAdmin FROM tblUsers WHERE userID = ?", [$userID], 'i');

        // Never close or restrict the people who run the site: tell them instead
        if ((int) ($user['isSuperAdmin'] ?? 0) === 1) {
            self::alertSuperAdministrators($userID);

            return 'review';
        }

        if ($result['outcome'] === AgeRule::NEEDS_PARENT) {
            Database::query(
                "UPDATE tblUsers SET ageStatus = 'waiting_parent', childUntil = ?, parentUntil = ?
                 WHERE userID = ? AND ageStatus IS NULL",
                [$result['childUntil'], $result['parentUntil'], $userID],
                'ssi'
            );
            if (Database::getAffectedRows() !== 1) {
                return 'account';
            }
            self::scheduleWaitingDeletion($userID);
            ActivityLogger::log($userID, 'age_needs_parent', 'security', 'info', 'Parent approval needed');
            // Apps end this child's sessions and tokens; SIGNula itself stays
            // signed in, so the data can still be exported or deleted
            LogoutService::everythingEnded($userID, self::DELETION_REASON);

            return 'waiting';
        }

        return self::closeAccount($userID, (string) ($user['email'] ?? '')) ? 'closed' : 'account';
    }

    /**
     * Too young: stop the account now, delete it after the usual grace period,
     * sign it out everywhere and say how to correct a mistake. A deletion the
     * person already asked for keeps its own date and reason.
     *
     * @return bool false, having done nothing, if the account was answered
     *         already
     */
    private static function closeAccount(int $userID, string $email): bool
    {
        Database::query(
            "UPDATE tblUsers SET ageStatus = 'refused' WHERE userID = ? AND ageStatus IS NULL",
            [$userID],
            'i'
        );
        if (Database::getAffectedRows() !== 1) {
            return false;
        }
        $days = max(1, (int) getSetting('gdpr.deletion.grace_period_days', 30));
        Database::query(
            "UPDATE tblUsers
             SET deletionRequestedAt = NOW(), deletionScheduledFor = DATE_ADD(NOW(), INTERVAL ? DAY),
                 deletionReason = ?
             WHERE userID = ? AND deletionRequestedAt IS NULL",
            [$days, self::DELETION_REASON, $userID],
            'isi'
        );
        ActivityLogger::log($userID, 'age_account_closed', 'security', 'warning', 'Account closed by the age rule');

        // Apps first, then this browser
        LogoutService::accountClosed($userID, self::DELETION_REASON);
        Auth::logout();

        $deleteOn = Database::fetchOne(
            "SELECT deletionScheduledFor AS d FROM tblUsers WHERE userID = ?",
            [$userID],
            'i'
        )['d'] ?? null;
        $support = getSetting('support.email_address', 'support@signula.id');
        if ($email !== '') {
            // They cannot sign in, so the data request form is the public one
            $dataRequest = getSetting('url.base', 'https://SIGNula.id') . '/legal/data-request';
            EmailService::queueEmail(
                recipientEmail: $email,
                subject: 'Your SIGNula account has been closed',
                bodyHTML: null,
                bodyText: "Our age check means we have closed your SIGNula account, and signed you out of it "
                    . "and of the apps that use it.\n\n"
                    . ($deleteOn !== null
                        ? 'It will be deleted on ' . date('j F Y', strtotime($deleteOn)) . ".\n\n"
                        : '')
                    . "If you typed your date of birth wrongly, we can put it right. Write to {$support} "
                    . "from this e-mail address before then.\n\n"
                    . "To get a copy of your data, or ask anything else about it, use this form:\n"
                    . "{$dataRequest}\n",
                userID: $userID,
                priority: 2
            );
        }

        return true;
    }

    private static function alertSuperAdministrators(int $userID): void
    {
        $message = "A super administrator (account #{$userID}) answered the age check as under the age "
            . 'allowed without a parent. Nothing was changed: please check the account.';
        ActivityLogger::log($userID, 'age_super_admin_review', 'security', 'critical', $message);

        $to = array_column(Database::fetchAll(
            "SELECT email FROM tblUsers WHERE isSuperAdmin = 1 AND accountStatus = 'active' AND deletedAt IS NULL"
        ) ?? [], 'email');
        $to[] = (string) getSetting('admin.email', '');
        foreach (array_unique(array_filter($to)) as $recipient) {
            EmailService::queueEmail(
                recipientEmail: $recipient,
                subject: 'SIGNula: a super administrator needs an age check review',
                bodyHTML: null,
                bodyText: $message,
                priority: 2
            );
        }
    }

    private static function signedExpiry(int $expires): string
    {
        $key = defined('ENCRYPTION_KEY') && ENCRYPTION_KEY !== '' ? ENCRYPTION_KEY : (string) getenv('ENCRYPTION_KEY');
        if ($key === '') {
            throw new RuntimeException('Encryption key not configured');
        }

        return $expires . '.' . hash_hmac('sha256', 'age-wait:' . $expires, $key);
    }
}
