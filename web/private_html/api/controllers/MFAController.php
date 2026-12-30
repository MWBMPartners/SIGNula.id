<?php
/**
 * ============================================================================
 * 🔐 SIGNula - MFA API Controller
 * ============================================================================
 *
 * Handles Multi-Factor Authentication endpoints.
 *
 * Endpoints:
 * - POST /api/v1/mfa/enable - Enable MFA
 * - POST /api/v1/mfa/disable - Disable MFA
 * - POST /api/v1/mfa/verify - Verify MFA code
 * - GET /api/v1/mfa/setup - Get MFA setup information
 * - GET /api/v1/mfa/backup-codes - Get backup codes
 * - POST /api/v1/mfa/backup-codes/regenerate - Regenerate backup codes
 * - POST /api/v1/mfa/backup-codes/verify - Verify backup code
 *
 * @package    SIGNula
 * @subpackage API\Controllers
 * @version    1.0.0
 * @link       https://SIGNula.id
 * ============================================================================
 */

// 🚫 Prevent direct access
if (!defined('SIGNULA_INIT')) {
    http_response_code(403);
    die('Direct access not permitted');
}

/**
 * Class MFAController
 *
 * Handles MFA API endpoints
 */
class MFAController extends BaseController
{
    /** Two-step set-up and backup codes are never read with a read-only token */
    protected string $readScope = 'user:write';

    /**
     * ✅ POST /api/v1/mfa/enable
     *
     * Enable two-factor authentication
     *
     * @param array $params Route parameters
     * @return void (exits via Response)
     */
    public function enable(array $params): void
    {
        $user = $this->requireAuth();
        $code = trim((string) $this->input('code', ''));
        $userID = (int) $user['userID'];

        try {
            if (MFA::isEnabled($userID)) {
                $this->error('MFA is already enabled', Response::HTTP_BAD_REQUEST);
                return;
            }

            $password = (string) $this->input('password', '');
            $needsEmailCode = MFA::needsEmailedSetupCode($userID);

            // Step 1 (no code): make a secret. It stays off until step 2
            // proves the authenticator app has it. An account without a
            // password is emailed the code that step 2 asks for.
            if ($code === '') {
                $proof = MFA::confirmChange($userID, $password, '');
                if (!$proof['success']) {
                    $this->error($proof['message'], Response::HTTP_UNAUTHORIZED);
                    return;
                }
                $setup = MFA::enableTOTP($userID);
                $sent = $needsEmailCode ? MFA::sendSetupCode($userID) : null;
                $this->success([
                    'mfa_enabled' => false,
                    'secret' => $setup['secret'],
                    'qr_code_data' => $setup['qr_uri'],
                    'email_code_required' => $needsEmailCode,
                    'email_code_message' => $sent['message'] ?? null,
                    'message' => 'Scan the QR code, then call this again with the 6-digit code',
                ], 'MFA setup started');
                return;
            }

            // Switching it on needs the password, or the emailed code
            $proof = MFA::confirmEnable($userID, $password, '',
                trim((string) $this->input('email_code', '')));
            if (!$proof['success']) {
                $this->error($proof['message'], Response::HTTP_UNAUTHORIZED);
                return;
            }

            // Step 2: check the code and switch it on
            if (!MFA::registerCodeAttempt($userID)) {
                $this->error('Too many failed MFA attempts. Please wait and try again.',
                    Response::HTTP_TOO_MANY_REQUESTS);
                return;
            }
            $result = MFA::verifyAndActivateTOTP($userID, $code);
            if (!$result['success']) {
                $this->error($result['message'], Response::HTTP_BAD_REQUEST);
                return;
            }
            MFA::clearCodeAttempts($userID);
            MFA::useUpSetupCodes($userID);
            Database::query("UPDATE tblUsers SET mfaEnabled = 1 WHERE userID = ?", [$userID], 'i');

            $this->success([
                'mfa_enabled' => true,
                'backup_codes' => $result['backup_codes'],
                'message' => 'Save these backup codes. They cannot be shown again.',
            ], 'MFA enabled successfully');

        } catch (Exception $e) {
            ErrorLogger::log($e);
            $this->error('Failed to enable MFA', Response::HTTP_INTERNAL_ERROR);
        }
    }

    /**
     * ❌ POST /api/v1/mfa/disable
     *
     * Disable two-factor authentication
     *
     * @param array $params Route parameters
     * @return void (exits via Response)
     */
    public function disable(array $params): void
    {
        $user = $this->requireAuth();
        $userID = (int) $user['userID'];

        try {
            if (!MFA::isEnabled($userID)) {
                $this->error('MFA is not enabled', Response::HTTP_BAD_REQUEST);
                return;
            }

            $proof = MFA::confirmChange($userID,
                (string) $this->input('password', ''), trim((string) $this->input('mfa_code', '')));
            if (!$proof['success']) {
                $this->error($proof['message'], Response::HTTP_UNAUTHORIZED);
                return;
            }

            // Authenticator and backup codes are both rows in tblUserMFA
            Database::query("DELETE FROM tblUserMFA WHERE userID = ?", [$userID], 'i');
            Database::query("UPDATE tblUsers SET mfaEnabled = 0 WHERE userID = ?", [$userID], 'i');

            ActivityLogger::log($userID, 'mfa_disabled', 'security', 'warning', 'MFA disabled via API');

            $this->success([
                'mfa_enabled' => false,
            ], 'MFA disabled successfully');

        } catch (Exception $e) {
            ErrorLogger::log($e);
            $this->error('Failed to disable MFA', Response::HTTP_INTERNAL_ERROR);
        }
    }

    /**
     * ✔️ POST /api/v1/mfa/verify
     *
     * Verify MFA code
     *
     * @param array $params Route parameters
     * @return void (exits via Response)
     */
    public function verify(array $params): void
    {
        // ✅ Validate input
        $data = $this->validate([
            'mfa_token' => 'required',
            'code' => 'required|string',
        ]);

        try {
            // Check MFA pending session
            if (!isset($_SESSION['mfa_pending'])) {
                $this->error('No MFA verification pending', Response::HTTP_BAD_REQUEST);
                return;
            }

            $mfaPending = $_SESSION['mfa_pending'];

            // Check token match
            if (!hash_equals($mfaPending['token'], hash('sha256', $data['mfa_token']))) {
                $this->error('Invalid MFA token', Response::HTTP_UNAUTHORIZED);
                return;
            }

            // Check expiration
            if ($mfaPending['expires'] < time()) {
                unset($_SESSION['mfa_pending']);
                $this->error('MFA token expired', Response::HTTP_UNAUTHORIZED);
                return;
            }

            $userId = $mfaPending['user_id'];

            // 🛡️ CAP-API Bucket B (#3) — TOTP/backup-code attempt counter.
            // The global RateLimitMiddleware tier only throttles by IP/
            // session/API-key volume, not by "how many times has THIS
            // pending MFA challenge been guessed" — a 6-digit TOTP (±1
            // window tolerance, see verifyTOTP()) is brute-forceable within
            // that coarse budget. This counter is scoped to the single
            // `mfa_pending` challenge itself (stored in the session, right
            // alongside the token/expiry it already carries) so it locks
            // ONLY this login attempt, not the user's account as a whole.
            // Settings-driven so ops can tune it without a code change.
            if ($this->isMfaChallengeLocked($mfaPending)) {
                // 🧹 Burn the challenge — force the caller back through
                // primary auth (email+password) to mint a fresh one, exactly
                // like an expired token.
                unset($_SESSION['mfa_pending']);

                ActivityLogger::log(
                    $userId,
                    'mfa_locked',
                    'security',
                    'warning',
                    'MFA verification locked after too many failed attempts on one challenge'
                );

                $this->error(
                    'Too many failed MFA attempts. Please log in again.',
                    Response::HTTP_TOO_MANY_REQUESTS
                );
                return;
            }

            // 🔢 The counter above is per challenge; this one is per account,
            //    so signing in again does not give fresh guesses.
            if (!MFA::registerCodeAttempt((int) $userId)) {
                unset($_SESSION['mfa_pending']);
                $this->error('Too many failed MFA attempts. Please wait and log in again.',
                    Response::HTTP_TOO_MANY_REQUESTS);
                return;
            }

            // The authenticator secret is stored encrypted; the MFA class
            // decrypts it and accepts each code only once
            $isValid = MFA::verifyTOTP((int) $userId, $data['code'])
                || MFA::verifyBackupCode((int) $userId, $data['code'])
                || (MFA::mayUseEmailCode((int) $userId) && MFA::verifyEmailOTP((int) $userId, $data['code']));

            if (!$isValid) {
                // 📈 Record this failure against the pending challenge BEFORE
                // responding, so the NEXT attempt (if any) sees the
                // incremented count. Fails open — a counter malfunction must
                // never block a legitimately correct code on a LATER retry.
                $attemptsSoFar = $this->registerMfaChallengeFailure();

                ActivityLogger::log(
                    $userId,
                    'mfa_failed',
                    'security',
                    'warning',
                    'Invalid MFA code (attempt ' . $attemptsSoFar . ')'
                );
                $this->error('Invalid MFA code', Response::HTTP_UNAUTHORIZED);
                return;
            }

            MFA::clearCodeAttempts((int) $userId);

            // 📧 The rule may have come in since the password step (#181)
            if (SignInGate::emailConfirmationDue((int) $userId)) {
                unset($_SESSION['mfa_pending']);
                $this->forbidden(SignInGate::message(SignInGate::EMAIL));
                return;
            }

            // Creates the session; refuses a suspended or locked account
            if (!Auth::loginOAuth((int) $userId)) {
                unset($_SESSION['mfa_pending']);
                $this->error('Sign-in is not available for this account', Response::HTTP_FORBIDDEN);
                return;
            }
            unset($_SESSION['mfa_pending']);

            $user = $this->getUserById((int) $userId);

            $this->success([
                'user_id' => $user['userID'],
                'email' => $user['email'],
                'display_name' => $user['displayName'],
                'session_token' => $_SESSION['session_token'],
            ], 'MFA verification successful');

        } catch (Exception $e) {
            ErrorLogger::log($e);
            $this->error('MFA verification failed', Response::HTTP_INTERNAL_ERROR);
        }
    }

    /**
     * 🔒 Has this pending MFA challenge already hit the failed-attempt cap?
     *
     * Settings-driven via `mfa.verify.max_attempts` (tblSettings, default 5)
     * — matches the pattern `security.login.max_attempts` already uses for
     * primary-credential lockout (see Auth::login()). Fails OPEN (returns
     * false = "not locked") on any error reading the setting or the session
     * structure — a malfunction in the counter itself must never lock a
     * legitimate user out of a login they would otherwise complete
     * successfully.
     *
     * @param array $mfaPending The `$_SESSION['mfa_pending']` structure
     * @return bool True only if attempts-so-far >= the configured cap
     */
    private function isMfaChallengeLocked(array $mfaPending): bool
    {
        try {
            $maxAttempts = (int) getSetting('mfa.verify.max_attempts', 5);

            // 🛡️ A non-positive configured max would lock EVERY attempt —
            // treat that as "not configured" rather than a hard lockout.
            if ($maxAttempts <= 0) {
                return false;
            }

            $attemptsSoFar = (int) ($mfaPending['attempts'] ?? 0);

            return $attemptsSoFar >= $maxAttempts;

        } catch (\Throwable $e) {
            // 🔓 Fail OPEN — never let the lockout check itself become a
            // denial-of-service vector against a legitimate login.
            if (class_exists('ErrorLogger')) {
                ErrorLogger::log($e);
            }
            return false;
        }
    }

    /**
     * 📈 Increment (and persist) the failed-attempt counter for the current
     * pending MFA challenge.
     *
     * Writes the incremented count back into `$_SESSION['mfa_pending']` so
     * the NEXT call to verify() (and isMfaChallengeLocked() above) sees it.
     * Fails open — if the session write somehow fails, we log it and still
     * let the (already-failed) verification response proceed normally
     * rather than raising a second, unrelated error.
     *
     * @return int The attempt count AFTER this increment (for logging)
     */
    private function registerMfaChallengeFailure(): int
    {
        try {
            $attemptsSoFar = (int) ($_SESSION['mfa_pending']['attempts'] ?? 0);
            $attemptsSoFar++;

            $_SESSION['mfa_pending']['attempts'] = $attemptsSoFar;

            return $attemptsSoFar;

        } catch (\Throwable $e) {
            // 🔓 Fail OPEN — a counter-persistence failure must not block
            // the (already-in-flight) error response for this request.
            if (class_exists('ErrorLogger')) {
                ErrorLogger::log($e);
            }
            return 0;
        }
    }

    /**
     * 📋 GET /api/v1/mfa/setup
     *
     * Get MFA setup information
     *
     * @param array $params Route parameters
     * @return void (exits via Response)
     */
    public function getSetup(array $params): void
    {
        $user = $this->requireAuth();
        $userID = (int) $user['userID'];

        try {
            // The secret is only shown by enable(), never read back here: a
            // borrowed session must not be able to copy the authenticator
            if (!MFA::isEnabled($userID)) {
                $this->success([
                    'mfa_enabled' => false,
                    'setup_required' => true,
                ], 'MFA not configured');
                return;
            }

            $this->success([
                'mfa_enabled' => true,
                'mfa_methods' => MFA::getEnabledMethods($userID),
                'backup_codes_count' => (int) MFA::getRemainingBackupCodes($userID),
            ], 'MFA setup information retrieved');

        } catch (Exception $e) {
            ErrorLogger::log($e);
            $this->error('Failed to get MFA setup', Response::HTTP_INTERNAL_ERROR);
        }
    }

    /**
     * 🎫 GET /api/v1/mfa/backup-codes
     *
     * Get backup codes (masked)
     *
     * @param array $params Route parameters
     * @return void (exits via Response)
     */
    public function getBackupCodes(array $params): void
    {
        $user = $this->requireAuth();

        try {
            $count = (int) MFA::getRemainingBackupCodes((int) $user['userID']);

            $this->success([
                'backup_codes_count' => $count,
                'message' => 'Backup codes are encrypted and cannot be retrieved. You can regenerate new codes if needed.',
            ], 'Backup codes information retrieved');

        } catch (Exception $e) {
            ErrorLogger::log($e);
            $this->error('Failed to get backup codes', Response::HTTP_INTERNAL_ERROR);
        }
    }

    /**
     * 🔄 POST /api/v1/mfa/backup-codes/regenerate
     *
     * Regenerate backup codes
     *
     * @param array $params Route parameters
     * @return void (exits via Response)
     */
    public function regenerateBackupCodes(array $params): void
    {
        $user = $this->requireAuth();

        try {
            $proof = MFA::confirmChange((int) $user['userID'],
                (string) $this->input('password', ''), trim((string) $this->input('mfa_code', '')));
            if (!$proof['success']) {
                $this->error($proof['message'], Response::HTTP_UNAUTHORIZED);
                return;
            }

            // MFA must be enabled
            if (!MFA::isEnabled((int) $user['userID'])) {
                $this->error('MFA is not enabled', Response::HTTP_BAD_REQUEST);
                return;
            }

            // Replaces the old codes
            $backupCodes = MFA::generateBackupCodes((int) $user['userID'], true);

            ActivityLogger::log($user['userID'], 'backup_codes_regenerated', 'security', 'info', 'Backup codes regenerated via API');

            $this->success([
                'backup_codes' => $backupCodes,
                'message' => 'Save these codes in a secure location. They cannot be retrieved again.',
            ], 'Backup codes regenerated successfully');

        } catch (Exception $e) {
            ErrorLogger::log($e);
            $this->error('Failed to regenerate backup codes', Response::HTTP_INTERNAL_ERROR);
        }
    }

    /**
     * 🔍 Get user by ID (helper)
     *
     * @param int $userId User ID
     * @return array|null User data
     */
    private function getUserById(int $userId): ?array
    {
        $query = "SELECT * FROM tblUsers WHERE userID = ?";
        $result = Database::query($query, [$userId], 'i');
        return $result ? $result->fetch_assoc() : null;
    }
}
