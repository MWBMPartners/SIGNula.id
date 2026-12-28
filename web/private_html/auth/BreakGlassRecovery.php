<?php
/**
 * ============================================================================
 * 🚨 Emergency ("break glass") recovery for global administrators
 * ============================================================================
 *
 * Lets someone who can already write files on the server get a locked-out
 * global administrator back in. Organisation administrators have no such route.
 *
 * The person creates web/_private/break-glass.txt:
 *
 *     email: admin@example.org
 *     code: <32 to 200 random characters, no spaces>
 *     expires: 2026-01-31 14:20 UTC
 *
 * and types the same code into /recover with a new password.
 *
 * The file is refused unless ALL of these hold:
 *   - it was changed in the last 15 minutes, and its "expires" time is still
 *     to come and no more than 15 minutes away. Both are needed: copying or
 *     deploying a file again (including one committed by mistake) gives it a
 *     fresh modification time, but cannot move the time written inside it;
 *   - the code is long, varied and not the example, and matches what was typed;
 *   - that code has never been used (its hash is kept in tblBreakGlassUsed, so
 *     reuse is refused even when the file could not be deleted);
 *   - the address belongs to an account that is already an active global
 *     administrator. Nothing here creates an account, grants a role or brings
 *     back a suspended or deleted one. (The temporary lock after wrong
 *     passwords leaves the account "active", so such an account qualifies.)
 *
 * It does not depend on email, a second factor, the login session, the session
 * fingerprint, the IP blocklist or the database rate-limit tables.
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

final class BreakGlassRecovery
{
    public const LIFETIME = 900;            // 15 minutes
    private const CLOCK_SLACK = 60;         // allowed clock drift, seconds
    private const MIN_CODE = 32;
    private const MAX_CODE = 200;
    private const MIN_DISTINCT = 12;        // refuses "aaaa…" and the like
    private const PLACEHOLDER = 'PASTE-A-LONG-RANDOM-CODE-HERE';
    private const ATTEMPTS_PER_IP = 10;     // per 15 minutes
    private const ALERT_EVERY = 900;        // at most one "failed attempt" email per this long

    /** The one answer for every refusal, so nothing about the file leaks */
    public const FAILED = 'Recovery was not carried out. Make a new recovery file with a new code, then try again. '
        . 'After several tries, wait 15 minutes.';

    public static function filePath(): string
    {
        return PRIVATE_DIR . DIRECTORY_SEPARATOR . 'break-glass.txt';
    }

    public static function filePresent(): bool
    {
        clearstatcache(true, self::filePath());
        return is_file(self::filePath());
    }

    /**
     * Try a recovery.
     *
     * @return array{ok:bool,errors:string[],fileRemoved:bool}
     */
    public static function attempt(string $code, string $password, string $confirm, string $ip): array
    {
        if (!self::allowAttempt($ip)) {
            return self::refused();
        }

        // These two depend only on what was typed, so saying why gives nothing away
        if ($password !== $confirm) {
            return self::refused(['The two passwords do not match.']);
        }
        $policy = SecurityUtils::validatePassword($password);
        if (!$policy['valid']) {
            return self::refused($policy['errors']);
        }

        if (!self::filePresent()) {
            // error_log, not app_log: a security event keeps the whole address (#186)
            error_log('[SIGNula] Emergency recovery attempted with no recovery file, from ' . $ip);
            return self::refused();
        }

        try {
            return self::recover(trim($code), $password, $ip);
        } catch (Throwable $e) {
            // Message only: a stack trace could carry the password
            app_log('[SIGNula] Emergency recovery failed: ' . $e->getMessage());
            return self::refused();
        }
    }

    /** A refused form token counts as a failed attempt when a file is waiting */
    public static function refuseForgedRequest(string $ip): array
    {
        if (self::allowAttempt($ip) && self::filePresent()) {
            self::reportFailure('the form token was missing or wrong', null, $ip);
        }
        return self::refused();
    }

    private static function refused(array $errors = [self::FAILED]): array
    {
        return ['ok' => false, 'errors' => $errors, 'fileRemoved' => false];
    }

    /** The three lines of the file, or null if it is not in that shape */
    private static function readFile(): ?array
    {
        $path = self::filePath();
        if (is_link($path) || filesize($path) > 4096) {
            return null;
        }
        $text = file_get_contents($path);
        if ($text === false) {
            return null;
        }
        $found = [];
        // Some editors add a byte-order mark
        foreach (preg_split('/\R/', preg_replace('/^\xEF\xBB\xBF/', '', $text)) as $line) {
            if (preg_match('/^\s*(email|code|expires)\s*:\s*(.*?)\s*$/i', $line, $m) === 1) {
                $found[strtolower($m[1])] = $m[2];
            }
        }
        if (!isset($found['email'], $found['code'], $found['expires'])
            || preg_match('/^(\d{4}-\d\d-\d\d \d\d:\d\d)(?::\d\d)?(?: ?(?:UTC|Z))?$/i', $found['expires'], $m) !== 1) {
            return null;
        }
        $when = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $m[1], new DateTimeZone('UTC'));
        if ($when === false || $when->format('Y-m-d H:i') !== $m[1]) {
            return null;
        }
        $found['expires'] = $when->getTimestamp();
        $found['modified'] = (int) filemtime($path);
        return $found;
    }

    private static function recover(string $typed, string $password, string $ip): array
    {
        $file = self::readFile();
        if ($file === null) {
            self::reportFailure('the recovery file is not in the expected form', null, $ip);
            return self::refused();
        }

        $conn = Database::getConnection();
        $admin = self::eligibleAdmin($conn, $file['email']);
        $now = time();

        $reason = null;
        if (strlen($file['code']) < self::MIN_CODE || strlen($file['code']) > self::MAX_CODE
            || preg_match('/^[\x21-\x7E]+$/', $file['code']) !== 1
            || count(count_chars($file['code'], 1)) < self::MIN_DISTINCT
            || $file['code'] === self::PLACEHOLDER) {
            $reason = 'the code in the file is too short or too simple';
        } elseif (!hash_equals(hash('sha256', $file['code']), hash('sha256', $typed))) {
            $reason = 'the wrong code was typed';
        } elseif ($now - $file['modified'] > self::LIFETIME || $file['modified'] > $now + self::CLOCK_SLACK) {
            $reason = 'the recovery file is more than 15 minutes old, or dated in the future';
        } elseif ($file['expires'] <= $now || $file['expires'] > $now + self::LIFETIME + self::CLOCK_SLACK) {
            $reason = 'the "expires" time has passed, or is more than 15 minutes ahead';
        } elseif (self::alreadyUsed($conn, $file['code'])) {
            $reason = 'the code has already been used';
        } elseif ($admin === null) {
            $reason = 'the address is not an active global administrator';
        }
        if ($reason !== null) {
            self::reportFailure($reason, $admin, $ip);
            return self::refused();
        }

        // Only someone holding the right code gets this far
        $userID = (int) $admin['userID'];
        if ((string) $admin['passwordHash'] !== '' && password_verify($password, $admin['passwordHash'])) {
            return self::refused(['New password must be different from the current one.']);
        }
        $history = Auth::checkPasswordHistory($userID, $password);
        if (!$history['allowed']) {
            return self::refused([$history['message']]);
        }
        $newHash = SecurityUtils::hashPassword($password);

        // The same definition as the migration, for a copy whose files were
        // uploaded but whose database updates nobody can now sign in to run
        $conn->query(
            'CREATE TABLE IF NOT EXISTS tblBreakGlassUsed (
                codeHash CHAR(64) NOT NULL PRIMARY KEY,
                userID BIGINT UNSIGNED NOT NULL,
                usedAt DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                ipAddress VARCHAR(45) NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );

        $conn->begin_transaction();
        try {
            // Claiming the code first makes it single use, even with two requests at once
            try {
                self::run($conn, 'INSERT INTO tblBreakGlassUsed (codeHash, userID, ipAddress) VALUES (?, ?, ?)',
                    'sis', [hash('sha256', $file['code']), $userID, $ip]);
            } catch (mysqli_sql_exception $e) {
                if ($e->getCode() !== 1062) {
                    throw $e;
                }
                $conn->rollback();
                self::reportFailure('the code has already been used', $admin, $ip);
                return self::refused();
            }
            self::resetAccount($conn, $admin, $newHash, $ip);
            $conn->commit();
        } catch (Throwable $e) {
            $conn->rollback();
            throw $e;
        }

        // Tell apps, after the commit so a problem there cannot undo the recovery
        LogoutService::everythingEnded($userID, 'password_reset');

        // Best effort: the used-code record is what stops a second use
        @unlink(self::filePath());
        $removed = !self::filePresent();

        self::audit($userID, 'break_glass_recovery', $ip, ['fileRemoved' => $removed]);
        ActivityLogger::log($userID, 'break_glass_recovery', 'security', 'critical',
            'Emergency recovery used: password set, second factors, passkeys and linked sign-ins removed, sessions ended');
        self::emailAdmins(
            'SIGNula: emergency recovery was used',
            "Emergency recovery was used for the global administrator {$admin['email']}.\n\n"
            . 'When: ' . gmdate('Y-m-d H:i') . " UTC\nFrom: {$ip}\n\n"
            . "Their password was replaced, their second factors, passkeys and linked sign-ins were removed "
            . "and they were signed out everywhere.\n\n"
            . "If you were not expecting this, someone has access to the files on the server. "
            . "Change the server, database and administrator passwords now.",
            $admin['email']
        );

        return ['ok' => true, 'errors' => [], 'fileRemoved' => $removed];
    }

    private static function alreadyUsed(mysqli $conn, string $code): bool
    {
        $stmt = self::run($conn, 'SELECT 1 FROM tblBreakGlassUsed WHERE codeHash = ?', 's', [hash('sha256', $code)], true);
        return $stmt !== null && $stmt->get_result()->num_rows > 0;
    }

    private static function eligibleAdmin(mysqli $conn, string $email): ?array
    {
        $stmt = self::run($conn,
            "SELECT userID, username, email, passwordHash FROM tblUsers
             WHERE email = ? AND isSuperAdmin = 1 AND accountStatus = 'active' AND deletedAt IS NULL",
            's', [$email]);
        return $stmt->get_result()->fetch_assoc() ?: null;
    }

    /** New password, lock cleared, e-mail confirmed, every other way in removed */
    private static function resetAccount(mysqli $conn, array $admin, string $newHash, string $ip): void
    {
        $userID = (int) $admin['userID'];
        if ((string) $admin['passwordHash'] !== '') {
            Auth::recordPasswordHistory($userID, $admin['passwordHash'], 'system', 'admin_reset');
        }

        // Only the columns this database has, so an un-updated copy still works
        $columns = [];
        $result = $conn->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblUsers'");
        foreach ($result->fetch_all() as $row) {
            $columns[$row[0]] = true;
        }
        $set = ['passwordHash = ?'];
        foreach ([
            'failedLoginAttempts' => '0', 'lastFailedLogin' => 'NULL', 'lockedUntil' => 'NULL',
            'lockoutCount' => '0', 'requiresPasswordChange' => '0', 'mfaEnabled' => '0',
            'webauthnEnabled' => '0', 'passwordlessEnabled' => '0', 'tokensInvalidBefore' => 'NOW()',
            // Server file access is stronger proof than an e-mailed link. Without
            // this, "confirm your e-mail first" (#181) could shut a sole global
            // administrator out of the settings that turn it off.
            'emailVerified' => '1',
        ] as $column => $value) {
            if (isset($columns[$column])) {
                $set[] = "{$column} = {$value}";
            }
        }
        self::run($conn, 'UPDATE tblUsers SET ' . implode(', ', $set) . ' WHERE userID = ?', 'si', [$newHash, $userID]);

        // A table an older copy does not have is skipped; any other error undoes everything
        foreach ([
            'DELETE FROM tblUserMFA WHERE userID = ?',
            'DELETE FROM tblMFAAttempts WHERE userID = ?',
            'DELETE FROM tblWebAuthnCredentials WHERE userID = ?',
            'DELETE FROM tblWebAuthnChallenges WHERE userID = ?',
            'DELETE FROM tblOAuthAccounts WHERE userID = ?',
            'DELETE FROM tblOAuthAuthCodes WHERE userID = ?',
            'UPDATE tblUserSessions SET isActive = FALSE WHERE userID = ?',
            'UPDATE tblVerificationTokens SET isUsed = TRUE, usedAt = NOW() WHERE userID = ? AND isUsed = FALSE',
            'UPDATE tblPasswordlessTokens SET isUsed = 1 WHERE userID = ?',
        ] as $sql) {
            self::run($conn, $sql, 'i', [$userID], true);
        }
        self::run($conn, 'UPDATE tblRefreshTokens SET revoked = 1, revokedReason = ? WHERE userID = ? AND revoked = 0',
            'si', [TokenService::REASON_ADMIN, $userID], true);

        // Forget what the request limiters hold against this address and this
        // account, or the next sign-in could still be refused. One address has
        // more than one record: the sign-in page counts under '/login' and
        // Auth::login() under 'login'. The API limiters also count under
        // "id:<email or username>" and the account number. Blocks that do not
        // come from a request limit (an administrator's IP blocklist, IP
        // reputation) are not touched.
        self::run($conn,
            "DELETE FROM tblRateLimits
             WHERE (identifierType = 'ip' AND identifier IN (?, ?, ?))
                OR (identifierType = 'user' AND identifier = ?)",
            'ssss',
            [$ip, 'id:' . strtolower($admin['email']), 'id:' . strtolower((string) $admin['username']), (string) $userID],
            true);
    }

    private static function run(mysqli $conn, string $sql, string $types, array $params, bool $optional = false): ?mysqli_stmt
    {
        try {
            $stmt = $conn->prepare($sql);
            $stmt->bind_param($types, ...$params);
            $stmt->execute();
            return $stmt;
        } catch (mysqli_sql_exception $e) {
            if ($optional && $e->getCode() === 1146) { // no such table
                return null;
            }
            throw $e;
        }
    }

    // ------------------------------------------------------------------ records

    private static function audit(int $userID, string $action, string $ip, array $details): void
    {
        try {
            self::run(Database::getConnection(),
                "INSERT INTO tblAdminAuditLog (userID, adminLevel, action, targetType, targetID, changes, ipAddress, userAgent)
                 VALUES (?, 'super-admin', ?, 'user', ?, ?, ?, ?)",
                'isisss', [$userID, $action, $userID, json_encode($details), $ip, getUserAgent()]);
        } catch (Throwable $e) {
            app_log('[SIGNula] Could not write the recovery audit entry: ' . $e->getMessage());
        }
    }

    private static function reportFailure(string $reason, ?array $admin, string $ip): void
    {
        // error_log, not app_log: a security event keeps the whole address (#186)
        error_log("[SIGNula] Emergency recovery refused ({$reason}), from {$ip}");
        try {
            $userID = $admin === null ? null : (int) $admin['userID'];
            ActivityLogger::log($userID, 'break_glass_failed', 'security', 'critical',
                'Emergency recovery refused: ' . $reason);
            if ($userID !== null) {
                self::audit($userID, 'break_glass_failed', $ip, ['reason' => $reason]);
            }
            if (self::alertDue()) {
                self::emailAdmins(
                    'SIGNula: an emergency recovery attempt failed',
                    "A recovery file is on the server and an attempt to use it was refused.\n\n"
                    . "Reason: {$reason}\nWhen: " . gmdate('Y-m-d H:i') . " UTC\nFrom: {$ip}\n\n"
                    . "If nobody is recovering an account, delete web/_private/break-glass.txt and check who can "
                    . "change files on the server. Further failures in the next 15 minutes are logged but not emailed."
                );
            }
        } catch (Throwable $e) {
            app_log('[SIGNula] Could not report the refused recovery: ' . $e->getMessage());
        }
    }

    /** Queue one message to every active global administrator. Never throws. */
    private static function emailAdmins(string $subject, string $text, ?string $also = null): void
    {
        try {
            $rows = Database::fetchAll(
                "SELECT email FROM tblUsers WHERE isSuperAdmin = 1 AND accountStatus = 'active' AND deletedAt IS NULL"
            );
            $addresses = array_column($rows, 'email');
            if ($also !== null) {
                $addresses[] = $also;
            }
            foreach (array_unique($addresses) as $address) {
                EmailService::queueEmail($address, $subject, null, $text, null, null, null, null, null, 1);
            }
        } catch (Throwable $e) {
            app_log('[SIGNula] Could not queue the recovery email: ' . $e->getMessage());
        }
    }

    // ------------------------------------------------------------------ limits

    /**
     * Counted in a file, not the database, so a broken or full rate-limit table
     * cannot stop recovery. There is deliberately no limit across all addresses:
     * a stranger could use it up and shut the real administrator out, and a
     * random code of 32+ characters cannot be guessed however many try.
     */
    private static function allowAttempt(string $ip): bool
    {
        // One IPv6 customer holds a whole /64
        $packed = @inet_pton($ip);
        $who = hash('sha256', $packed !== false && strlen($packed) === 16 ? substr($packed, 0, 8) : $ip);

        return self::withState(static function (array &$state) use ($who): bool {
            $since = time() - self::LIFETIME;
            foreach ($state['tries'] ?? [] as $key => $times) {
                $state['tries'][$key] = array_values(array_filter($times, static fn (int $t): bool => $t > $since));
                if ($state['tries'][$key] === []) {
                    unset($state['tries'][$key]);
                }
            }
            if (count($state['tries'][$who] ?? []) >= self::ATTEMPTS_PER_IP) {
                return false;
            }
            $state['tries'][$who][] = time();
            return true;
        });
    }

    private static function alertDue(): bool
    {
        return self::withState(static function (array &$state): bool {
            if (time() - (int) ($state['alerted'] ?? 0) < self::ALERT_EVERY) {
                return false;
            }
            $state['alerted'] = time();
            return true;
        });
    }

    /** Read, change and save the small state file under a lock; true if it cannot be opened */
    private static function withState(callable $change): bool
    {
        $handle = @fopen(LOGS_DIR . DIRECTORY_SEPARATOR . 'break-glass-state.json', 'c+');
        if ($handle === false || !flock($handle, LOCK_EX)) {
            app_log('[SIGNula] Emergency recovery limits cannot be saved; check that _private/logs is writable');
            return true;
        }
        $state = json_decode((string) stream_get_contents($handle), true);
        $state = is_array($state) ? $state : [];
        $answer = $change($state);
        ftruncate($handle, 0);
        rewind($handle);
        fwrite($handle, json_encode($state));
        fflush($handle);
        flock($handle, LOCK_UN);
        fclose($handle);
        return $answer;
    }
}
