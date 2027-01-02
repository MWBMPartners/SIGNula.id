<?php
/**
 * ============================================================================
 * 🚪 SIGNula - Telling apps that somebody has signed out
 * ============================================================================
 *
 * One place for everything that happens to apps when a sign-in ends:
 *   - the "sid" each app is given for a session
 *   - revoking refresh tokens and unused authorisation codes
 *   - OpenID Connect Back-Channel Logout: queue, sign, deliver, retry
 *
 * Every public "ended" method swallows its own errors: a sign-out or password
 * reset must never fail because an app could not be told.
 *
 * Which refresh tokens go (Back-Channel Logout 1.0 section 2.7): ending ONE
 * session revokes that session's tokens except those granted offline_access,
 * which exist to outlive the session (the setting
 * oidc.logout.revoke_offline_access changes that). Password reset or change,
 * a closed or suspended account and "sign out everywhere" revoke them all.
 *
 * A deleted account's message also says so (the RISC "account purged" event),
 * and is retried for days rather than hours. An app that does not know the
 * event still just signs the person out.
 *
 * Front-channel logout is not offered: it depends on the browser loading every
 * app in hidden frames, which third-party cookie blocking makes unreliable.
 *
 * Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
 *
 * @package    SIGNula
 * @subpackage Auth
 * ============================================================================
 */

if (!defined('SIGNULA_INIT')) {
    http_response_code(403);
    die('Direct access not permitted');
}

class LogoutService
{
    public const EVENT = 'http://schemas.openid.net/event/backchannel-logout';
    /** Added beside EVENT when the SIGNula account has been deleted (OpenID RISC) */
    public const PURGED_EVENT = 'https://schemas.openid.net/secevent/risc/event-type/account-purged';
    /** The stored reason of a message about a deleted account */
    private const DELETED = 'account_deleted';

    /** How post() starts its reason when the app did answer */
    private const ANSWERED = 'The app answered HTTP ';

    /** Seconds to wait after the 1st, 2nd ... failed attempt; then give up */
    private const RETRY_DELAYS = [60, 300, 1800, 7200, 43200];
    /** A deletion cannot be told again later, so it is tried for about 4.5 days */
    private const DELETED_RETRY_DELAYS = [60, 300, 1800, 7200, 43200, 86400, 86400, 86400, 86400];

    private static ?bool $ready = null;

    /** @var int[] deliveries queued by this request, sent when it finishes */
    private static array $queued = [];
    private static bool $shutdownRegistered = false;

    /** Has migration 063 been applied? Until then sign-in works as before. */
    public static function ready(): bool
    {
        if (self::$ready === null) {
            try {
                $row = Database::fetchOne(
                    "SELECT COUNT(*) AS n FROM information_schema.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME IN ('userSessionID', 'backchannelLogoutURI')
                       AND TABLE_NAME IN ('tblOAuthAuthCodes', 'tblRefreshTokens', 'tblOAuthClients')"
                );
                self::$ready = (int) ($row['n'] ?? 0) === 3;
            } catch (\Throwable $e) {
                return false;
            }
        }

        return self::$ready;
    }

    /** The sid one app knows one session by; made on first use */
    public static function sidFor(int $userID, int $userSessionID, int $clientID, string $sub): string
    {
        Database::query(
            "INSERT INTO tblOAuthSessions (sid, userSessionID, userID, clientID, sub)
             VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE endedAt = NULL, sub = VALUES(sub)",
            [bin2hex(random_bytes(16)), $userSessionID, $userID, $clientID, $sub],
            'siiis'
        );
        $row = Database::fetchOne(
            "SELECT sid FROM tblOAuthSessions WHERE userSessionID = ? AND clientID = ?",
            [$userSessionID, $clientID],
            'ii'
        );

        return (string) $row['sid'];
    }

    /**
     * Particular sessions ended (sign out, or one session terminated).
     *
     * @param int[] $userSessionIDs
     */
    public static function sessionsEnded(int $userID, array $userSessionIDs, string $reason = 'logout'): void
    {
        try {
            if (!self::ready()) {
                return;
            }
            $all = filter_var(getSetting('oidc.logout.revoke_offline_access', false), FILTER_VALIDATE_BOOLEAN);

            foreach (array_filter(array_map('intval', $userSessionIDs)) as $sessionID) {
                Database::query(
                    "UPDATE tblRefreshTokens SET revoked = 1, revokedReason = ?
                     WHERE userID = ? AND userSessionID = ? AND revoked = 0"
                    . ($all ? '' : " AND CONCAT(' ', COALESCE(scope, ''), ' ') NOT LIKE '% offline_access %'"),
                    [TokenService::REASON_LOGOUT, $userID, $sessionID],
                    'sii'
                );
                // A code issued just before sign-out must not become tokens after it
                Database::query(
                    "UPDATE tblOAuthAuthCodes SET consumedAt = NOW()
                     WHERE userID = ? AND userSessionID = ? AND consumedAt IS NULL",
                    [$userID, $sessionID],
                    'ii'
                );

                $rows = Database::fetchAll(
                    "SELECT sid, clientID, sub FROM tblOAuthSessions
                     WHERE userID = ? AND userSessionID = ? AND endedAt IS NULL",
                    [$userID, $sessionID],
                    'ii'
                );
                foreach ($rows as $row) {
                    self::queue((int) $row['clientID'], $userID, $row['sub'], $row['sid'], $reason);
                }
                Database::query(
                    "UPDATE tblOAuthSessions SET endedAt = NOW() WHERE userID = ? AND userSessionID = ? AND endedAt IS NULL",
                    [$userID, $sessionID],
                    'ii'
                );
            }
        } catch (\Throwable $e) {
            app_log('LogoutService::sessionsEnded: ' . $e->getMessage());
        }
    }

    /**
     * Everything ended: password reset or change, account closed or
     * suspended, or "sign out everywhere". With $keepSessionID the person
     * stays signed in on that one session, so apps using it are told only
     * about the other sessions.
     */
    public static function everythingEnded(int $userID, string $reason, ?int $keepSessionID = null): void
    {
        try {
            // "This was not me" is answered by changing the password, signing out
            // everywhere or closing the account: each drops a waiting address change
            require_once __DIR__ . DIRECTORY_SEPARATOR . 'EmailChange.php';
            EmailChange::cancel($userID);
            // Older tokens are dealt with even before migration 063
            if (!self::ready()) {
                TokenService::revokeAllForUser($userID, TokenService::REASON_ADMIN);
                return;
            }
            $keep = (int) $keepSessionID;

            if ($keep === 0) {
                TokenService::revokeAllForUser($userID, TokenService::REASON_ADMIN);
            } else {
                Database::query(
                    "UPDATE tblRefreshTokens SET revoked = 1, revokedReason = ?
                     WHERE userID = ? AND revoked = 0 AND COALESCE(userSessionID, 0) <> ?",
                    [TokenService::REASON_ADMIN, $userID, $keep],
                    'sii'
                );
                Database::query("UPDATE tblUsers SET tokensInvalidBefore = NOW() WHERE userID = ?", [$userID], 'i');
            }
            Database::query(
                "UPDATE tblOAuthAuthCodes SET consumedAt = NOW()
                 WHERE userID = ? AND consumedAt IS NULL AND COALESCE(userSessionID, 0) <> ?",
                [$userID, $keep],
                'ii'
            );

            // Every app that has ever been given an identity for this person
            $subjects = Database::fetchAll(
                "SELECT clientID, subjectHash AS sub FROM tblOAuthSubjects WHERE userID = ?",
                [$userID],
                'i'
            );
            foreach ($subjects as $subject) {
                $clientID = (int) $subject['clientID'];
                $usesKept = $keep !== 0 && Database::fetchOne(
                    "SELECT 1 AS x FROM tblOAuthSessions WHERE userSessionID = ? AND clientID = ?",
                    [$keep, $clientID],
                    'ii'
                ) !== null;

                if (!$usesKept) {
                    // No sid: the app ends every session it has for this subject
                    self::queue($clientID, $userID, $subject['sub'], null, $reason);
                    continue;
                }
                $others = Database::fetchAll(
                    "SELECT sid, sub FROM tblOAuthSessions
                     WHERE userID = ? AND clientID = ? AND userSessionID <> ? AND endedAt IS NULL",
                    [$userID, $clientID, $keep],
                    'iii'
                );
                foreach ($others as $other) {
                    self::queue($clientID, $userID, $other['sub'], $other['sid'], $reason);
                }
            }
            Database::query(
                "UPDATE tblOAuthSessions SET endedAt = NOW()
                 WHERE userID = ? AND userSessionID <> ? AND endedAt IS NULL",
                [$userID, $keep],
                'ii'
            );
        } catch (\Throwable $e) {
            app_log('LogoutService::everythingEnded: ' . $e->getMessage());
        }
    }

    /**
     * Other companies' apps may no longer be used by this account (#170): take
     * back their tokens and unused codes, and tell them to end their sessions.
     * SIGNula's own apps and the person's SIGNula sign-in are left alone.
     */
    public static function otherAppsEnded(int $userID, string $reason): void
    {
        try {
            $apps = Database::fetchAll(
                "SELECT clientID FROM tblOAuthClients WHERE isFirstParty = 0"
            );
            foreach ($apps as $app) {
                $clientID = (int) $app['clientID'];
                TokenService::revokeClientForUser($userID, $clientID, TokenService::REASON_ADMIN);
                Database::query(
                    "UPDATE tblOAuthAuthCodes SET consumedAt = NOW()
                     WHERE userID = ? AND clientID = ? AND consumedAt IS NULL",
                    [$userID, $clientID],
                    'ii'
                );
                if (!self::ready()) {
                    continue;
                }
                $subject = Database::fetchOne(
                    "SELECT subjectHash AS sub FROM tblOAuthSubjects WHERE userID = ? AND clientID = ? LIMIT 1",
                    [$userID, $clientID],
                    'ii'
                );
                if ($subject !== null) {
                    self::queue($clientID, $userID, $subject['sub'], null, $reason);
                    Database::query(
                        "UPDATE tblOAuthSessions SET endedAt = NOW()
                         WHERE userID = ? AND clientID = ? AND endedAt IS NULL",
                        [$userID, $clientID],
                        'ii'
                    );
                }
            }
        } catch (\Throwable $e) {
            app_log('LogoutService::otherAppsEnded: ' . $e->getMessage());
        }
    }

    /** An account was suspended, locked or deleted: end it everywhere */
    public static function accountClosed(int $userID, string $reason): void
    {
        try {
            Database::query("UPDATE tblUserSessions SET isActive = FALSE WHERE userID = ?", [$userID], 'i');
        } catch (\Throwable $e) {
            app_log('LogoutService::accountClosed: ' . $e->getMessage());
        }
        self::everythingEnded($userID, $reason);
    }

    // ========================================================================
    // 📮 QUEUE AND DELIVERY
    // ========================================================================

    private static function queue(int $clientID, int $userID, string $sub, ?string $sid, string $reason): void
    {
        $client = Database::fetchOne(
            "SELECT 1 AS x FROM tblOAuthClients
             WHERE clientID = ? AND isActive = 1 AND COALESCE(backchannelLogoutURI, '') <> ''",
            [$clientID],
            'i'
        );
        if ($client === null) {
            return;
        }

        self::$queued[] = (int) Database::insert(
            "INSERT INTO tblOAuthLogoutDeliveries (clientID, userID, sub, sid, reason, nextAttemptAt)
             VALUES (?, ?, ?, ?, ?, NOW())",
            [$clientID, $userID, $sub, $sid, substr($reason, 0, 40)],
            'iisss'
        );

        // Command line (cron, tests) leaves delivery to cron/logout-delivery.php
        if (!self::$shutdownRegistered && PHP_SAPI !== 'cli') {
            self::$shutdownRegistered = true;
            register_shutdown_function([self::class, 'deliverQueued']);
        }
    }

    /** First attempt, after the person has their page where PHP allows that */
    public static function deliverQueued(): void
    {
        try {
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close(); // do not hold the person's next request up
            }
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
                self::deliver(self::$queued, 30);
            } else {
                self::deliver(self::$queued, 8); // cron picks up what is left
            }
        } catch (\Throwable $e) {
            app_log('LogoutService::deliverQueued: ' . $e->getMessage());
        }
    }

    /**
     * Send whatever is due (cron).
     *
     * @return array{delivered:int,failed:int}
     */
    public static function deliverDue(int $limit = 200, int $budgetSeconds = 240): array
    {
        if (!self::ready()) {
            return ['delivered' => 0, 'failed' => 0];
        }
        $rows = Database::fetchAll(
            "SELECT deliveryID FROM tblOAuthLogoutDeliveries
             WHERE deliveredAt IS NULL AND failedAt IS NULL AND nextAttemptAt <= NOW()
             ORDER BY nextAttemptAt, deliveryID LIMIT ?",
            [$limit],
            'i'
        );

        return self::deliver(array_map(static fn (array $r): int => (int) $r['deliveryID'], $rows), $budgetSeconds);
    }

    /** Old finished rows, rows never sent, and old session ids */
    public static function purge(): void
    {
        if (!self::ready()) {
            return;
        }
        // A month-old message that was never sent (no cron job) is of no use either
        Database::query("DELETE FROM tblOAuthLogoutDeliveries
                         WHERE COALESCE(deliveredAt, failedAt) < NOW() - INTERVAL 30 DAY
                            OR (deliveredAt IS NULL AND failedAt IS NULL AND createdAt < NOW() - INTERVAL 30 DAY)");
        self::forgetDeleted();
        // An old row is kept while its sign-in is still open: the app holds that sid
        Database::query("DELETE o FROM tblOAuthSessions o
                         LEFT JOIN tblUserSessions s ON s.sessionID = o.userSessionID
                              AND s.isActive = TRUE AND s.expiresAt > NOW()
                         WHERE o.endedAt < NOW() - INTERVAL 30 DAY
                            OR (s.sessionID IS NULL AND o.createdAt < NOW() - INTERVAL 30 DAY)");
    }

    /** A deleted account's finished messages are not kept (they hold its user number and sub) */
    private static function forgetDeleted(?int $deliveryID = null): void
    {
        Database::query(
            "DELETE d FROM tblOAuthLogoutDeliveries d INNER JOIN tblUsers u ON u.userID = d.userID
             WHERE u.accountStatus = 'deleted' AND (d.deliveredAt IS NOT NULL OR d.failedAt IS NOT NULL)"
            . ($deliveryID === null ? '' : ' AND d.deliveryID = ?'),
            $deliveryID === null ? [] : [$deliveryID],
            $deliveryID === null ? '' : 'i'
        );
    }

    /**
     * An "end everything" message carries no sid, so an app would also end a
     * session opened AFTER the event if it arrives late (the token cannot say
     * when the event happened). If the person has since signed in to the app
     * again, swap it for one message per session the event ended.
     *
     * It can still go too far: if the person signed out normally more than a
     * minute before the event, and the app was down until they signed in
     * again, the retry ends that newer app session too.
     *
     * @return int[]|null the messages that replace it, or null to send it as it is
     */
    private static function replaceIfOvertaken(array $row): ?array
    {
        $newer = Database::fetchOne(
            "SELECT 1 AS x FROM tblOAuthSessions
             WHERE userID = ? AND clientID = ? AND endedAt IS NULL AND createdAt >= ?",
            [(int) $row['userID'], (int) $row['clientID'], $row['createdAt']],
            'iis'
        );
        if ($newer === null) {
            return null;
        }
        $ended = Database::fetchAll(
            "SELECT sid FROM tblOAuthSessions
             WHERE userID = ? AND clientID = ? AND createdAt <= ? AND endedAt >= ? - INTERVAL 1 MINUTE",
            [(int) $row['userID'], (int) $row['clientID'], $row['createdAt'], $row['createdAt']],
            'iiss'
        );
        // No older sid on record (sessions from before database update 063, or
        // cleared away): send it as it is. Ending the new session too is better
        // than leaving the old one open
        if ($ended === []) {
            return null;
        }
        $ids = [];
        foreach ($ended as $session) {
            $ids[] = (int) Database::insert(
                "INSERT INTO tblOAuthLogoutDeliveries (clientID, userID, sub, sid, reason, nextAttemptAt, createdAt)
                 VALUES (?, ?, ?, ?, ?, NOW(), ?)",
                [(int) $row['clientID'], (int) $row['userID'], $row['sub'], $session['sid'], $row['reason'], $row['createdAt']],
                'iissss'
            );
        }
        Database::query(
            "UPDATE tblOAuthLogoutDeliveries SET failedAt = NOW(), lastError = 'Not sent: the person has signed in to the app again'
             WHERE deliveryID = ?",
            [(int) $row['deliveryID']],
            'i'
        );

        return $ids;
    }

    /** @param int[] $ids */
    private static function deliver(array $ids, int $budgetSeconds): array
    {
        $done = ['delivered' => 0, 'failed' => 0];
        $stopAt = time() + $budgetSeconds;

        // Not foreach: a replaced message adds to the list as we go
        for ($i = 0; $i < count($ids); $i++) {
            if (time() >= $stopAt) {
                break;
            }
            $id = $ids[$i];
            // Claim it, so cron and a web request cannot both send it. The
            // attempt is counted now, so one that kills the process still counts.
            Database::query(
                "UPDATE tblOAuthLogoutDeliveries SET nextAttemptAt = NOW() + INTERVAL 2 MINUTE, attempts = attempts + 1
                 WHERE deliveryID = ? AND deliveredAt IS NULL AND failedAt IS NULL AND nextAttemptAt <= NOW()",
                [$id],
                'i'
            );
            if (Database::getAffectedRows() !== 1) {
                continue;
            }
            $row = Database::fetchOne(
                "SELECT d.*, c.backchannelLogoutURI, c.clientIdentifier, c.isActive
                 FROM tblOAuthLogoutDeliveries d LEFT JOIN tblOAuthClients c ON c.clientID = d.clientID
                 WHERE d.deliveryID = ?",
                [$id],
                'i'
            );

            $attempts = (int) $row['attempts'];
            $deleted = $row['reason'] === self::DELETED;
            $delays = $deleted ? self::DELETED_RETRY_DELAYS : self::RETRY_DELAYS;
            if ($attempts > count($delays) + 1) {
                // Every attempt was used up without one ever reporting back
                Database::query(
                    "UPDATE tblOAuthLogoutDeliveries SET failedAt = NOW(), lastError = 'Gave up: sending never finished'
                     WHERE deliveryID = ?",
                    [$id],
                    'i'
                );
                self::forgetDeleted($id);
                $done['failed']++;
                continue;
            }

            $error = null;
            try {
                if (empty($row['isActive']) || (string) $row['backchannelLogoutURI'] === '') {
                    Database::query(
                        "UPDATE tblOAuthLogoutDeliveries SET failedAt = NOW(), lastError = 'App no longer receives logouts'
                         WHERE deliveryID = ?",
                        [$id],
                        'i'
                    );
                    self::forgetDeleted($id);
                    continue;
                }
                if ($row['sid'] === null) {
                    $replacements = self::replaceIfOvertaken($row);
                    if ($replacements !== null) {
                        array_push($ids, ...$replacements);
                        self::forgetDeleted($id);
                        continue;
                    }
                }
                $token = self::logoutToken($row['clientIdentifier'], $row['sub'], $row['sid'], $deleted);
                $error = self::post($row['backchannelLogoutURI'], ['logout_token' => $token]);
            } catch (\Throwable $e) {
                $error = $e->getMessage();
            }

            if ($error === null) {
                Database::query(
                    "UPDATE tblOAuthLogoutDeliveries SET deliveredAt = NOW(), lastError = NULL WHERE deliveryID = ?",
                    [$id],
                    'i'
                );
                self::forgetDeleted($id);
                $done['delivered']++;
                continue;
            }

            $delay = $delays[$attempts - 1] ?? null;
            Database::query(
                "UPDATE tblOAuthLogoutDeliveries
                 SET lastError = ?, failedAt = IF(?, NOW(), NULL), nextAttemptAt = NOW() + INTERVAL ? SECOND
                 WHERE deliveryID = ?",
                [substr($error, 0, 255), $delay === null ? 1 : 0, (int) $delay, $id],
                'siii'
            );
            if ($delay === null) {
                self::forgetDeleted($id);
            }
            // No answer at all (dead or slow): do not let the app's other
            // messages hold up everybody else's in this run
            if (!str_starts_with($error, self::ANSWERED)) {
                Database::query(
                    "UPDATE tblOAuthLogoutDeliveries SET nextAttemptAt = NOW() + INTERVAL 5 MINUTE
                     WHERE clientID = ? AND deliveredAt IS NULL AND failedAt IS NULL AND nextAttemptAt <= NOW()",
                    [(int) $row['clientID']],
                    'i'
                );
            }
            $done['failed']++;
        }

        return $done;
    }

    /** A logout token: short-lived, no nonce (Back-Channel Logout 1.0 section 2.4) */
    public static function logoutToken(string $clientIdentifier, string $sub, ?string $sid, bool $purged = false): string
    {
        $claims = ['sub' => $sub, 'events' => [self::EVENT => new \stdClass()]];
        if ($purged) {
            $claims['events'][self::PURGED_EVENT] = new \stdClass();
        }
        if ($sid !== null && $sid !== '') {
            $claims['sid'] = $sid;
        }

        return Jwt::signLogoutToken($claims, $clientIdentifier);
    }

    // ========================================================================
    // 🛡️ OUTBOUND REQUEST (the address is chosen by someone else)
    // ========================================================================

    /**
     * Why an address may not be used for back-channel logout, or null. Checks
     * the form only; where the name points is checked at each delivery.
     */
    public static function uriError(string $uri): ?string
    {
        if (strlen($uri) > 500 || preg_match('/[\x00-\x20\x7F\\\\#]/', $uri) === 1) {
            return 'The address is too long or contains characters that are not allowed.';
        }
        $parts = parse_url($uri);
        if ($parts === false || strtolower($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || filter_var($uri, FILTER_VALIDATE_URL) === false) {
            return 'The back-channel address must be a plain https address.';
        }
        $host = strtolower($parts['host']);
        $bare = trim($host, '[]');
        if (filter_var($bare, FILTER_VALIDATE_IP) !== false) {
            return self::isPublicAddress($bare) ? null : 'That address is not on the public internet.';
        }
        // A name whose last part has a letter, so number forms like 2130706433 are refused
        if (preg_match('/^([a-z0-9]([a-z0-9-]*[a-z0-9])?\.)+[a-z0-9-]*[a-z][a-z0-9-]*$/', $host) !== 1
            || preg_match('/(^|\.)(localhost|local|internal)$/', $host) === 1) {
            return 'The back-channel address needs a public host name.';
        }

        return null;
    }

    /** Not private, loopback, link-local, carrier-grade, multicast or reserved */
    public static function isPublicAddress(string $ip): bool
    {
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return false;
        }
        if (strlen($packed) === 4) {
            $blocked = ['0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16',
                '172.16.0.0/12', '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24', '192.168.0.0/16',
                '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/3'];
        } else {
            // Only global unicast, less the ranges that carry an IPv4 address inside
            if ((ord($packed[0]) & 0xE0) !== 0x20) {
                return false;
            }
            $blocked = ['2001::/32', '2001:db8::/32', '2002::/16'];
        }
        foreach ($blocked as $range) {
            [$net, $bits] = explode('/', $range);
            $net = inet_pton($net);
            if (strlen($net) !== strlen($packed)) {
                continue;
            }
            $bytes = intdiv((int) $bits, 8);
            $rest = (int) $bits % 8;
            $mask = $rest === 0 ? 0 : (0xFF << (8 - $rest)) & 0xFF;
            if (substr($packed, 0, $bytes) === substr($net, 0, $bytes)
                && ($rest === 0 || (ord($packed[$bytes]) & $mask) === (ord($net[$bytes]) & $mask))) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param callable|null $resolve name => addresses; only the tests pass one
     * @return string|null why it failed, or null when the app accepted it
     */
    public static function post(string $uri, array $fields, ?callable $resolve = null): ?string
    {
        $answer = self::send($uri, http_build_query($fields),
            ['Content-Type: application/x-www-form-urlencoded', 'Expect:'], $resolve);
        $status = $answer['status'];
        if ($answer['refused']) {
            return $answer['error'];
        }
        if ($status === 200 || $status === 204) {
            return null;
        }

        return $status > 0 ? self::ANSWERED . $status : ($answer['error'] !== '' ? $answer['error'] : 'No answer');
    }

    /**
     * POST to an address somebody else typed in (back-channel logout and both
     * kinds of webhook). Only public https addresses are reached: the name is
     * resolved here, every answer is checked, the connection goes to those
     * addresses only, and redirects are not followed.
     *
     * @param string[] $headers
     * @return array{refused:bool,status:int,body:string,error:string} "refused"
     *         means nothing was sent; status 0 means no HTTP answer
     */
    public static function send(string $uri, string $body, array $headers, ?callable $resolve = null, int $timeout = 5): array
    {
        $refuse = static fn (string $why): array => ['refused' => true, 'status' => 0, 'body' => '', 'error' => $why];
        $invalid = self::uriError($uri);
        if ($invalid !== null) {
            return $refuse($invalid);
        }
        $parts = parse_url($uri);
        $host = strtolower($parts['host']);
        $port = (int) ($parts['port'] ?? 443);
        $bare = trim($host, '[]');

        if (filter_var($bare, FILTER_VALIDATE_IP) !== false) {
            $addresses = [$bare];
        } elseif ($resolve !== null) {
            $addresses = $resolve($host);
        } else {
            $addresses = gethostbynamel($host) ?: [];
            foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $record) {
                $addresses[] = $record['ipv6'];
            }
        }
        if ($addresses === []) {
            return $refuse('The host name could not be resolved.');
        }
        foreach ($addresses as $address) {
            if (!self::isPublicAddress($address)) {
                return $refuse('The host resolves to an address that is not on the public internet.');
            }
        }

        $ch = curl_init($uri);
        $received = '';
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_HTTPHEADER     => $headers,
            // Connect only to the addresses just checked (no second DNS answer)
            CURLOPT_RESOLVE        => filter_var($bare, FILTER_VALIDATE_IP) !== false ? [] : [
                $host . ':' . $port . ':' . implode(',', $addresses),
            ],
            CURLOPT_PROXY          => '',     // a proxy would resolve the name itself
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_NOSIGNAL       => true,
            CURLOPT_WRITEFUNCTION  => static function ($ch, string $data) use (&$received): int {
                $received .= $data;
                return strlen($received) > 65536 ? 0 : strlen($data); // enough to keep
            },
        ]);
        curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $connected = (string) curl_getinfo($ch, CURLINFO_PRIMARY_IP);
        $error = curl_error($ch);
        curl_close($ch);

        if ($connected !== '' && !self::isPublicAddress($connected)) {
            return $refuse('Connected to an address that is not on the public internet.');
        }

        return ['refused' => false, 'status' => $status, 'body' => $received, 'error' => $error];
    }
}
