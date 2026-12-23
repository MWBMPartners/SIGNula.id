<?php
/**
 * SIGNula - Universal Single Sign-On Authentication System
 * 
 * Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
 * 
 * This software is proprietary and confidential. Unauthorized copying,
 * distribution, or use is strictly prohibited.
 * 
 * @package SIGNula
 * @version 2.2.0-beta
 */

/**
 * ============================================================================
 * 🔐 SIGNula - Multi-Factor Authentication (MFA) Manager
 * ============================================================================
 *
 * Purpose: Centralized MFA management for all authentication methods
 * PHP Version: 8.3+
 *
 * Features:
 * - TOTP (Time-based OTP) management
 * - Backup/recovery code generation and verification
 * - Email OTP generation and verification
 * - SMS OTP support (infrastructure ready)
 * - Push notification support (infrastructure ready)
 * - Trusted device management
 * - MFA session handling
 *
 * @package    SIGNula
 * @subpackage Security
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
 * 🛡️ Multi-Factor Authentication Class
 *
 * Manages all MFA methods and provides unified interface for
 * authentication across different second-factor methods.
 */
class MFA
{
    /**
     * @var int Backup code count
     */
    private const BACKUP_CODE_COUNT = 10;

    /**
     * @var int Backup code length
     */
    private const BACKUP_CODE_LENGTH = 8;

    /**
     * @var int Email OTP code length
     */
    private const EMAIL_OTP_LENGTH = 6;

    /**
     * @var int Email OTP validity in seconds (default: 15 minutes)
     */
    private const EMAIL_OTP_VALIDITY = 900;

    /**
     * @var int SMS OTP code length
     */
    private const SMS_OTP_LENGTH = 6;

    /**
     * @var int SMS OTP validity in seconds (default: 10 minutes)
     */
    private const SMS_OTP_VALIDITY = 600;

    /**
     * @var int Trusted device cookie duration (default: 30 days)
     */
    private const TRUSTED_DEVICE_DURATION = 2592000;

    // ========================================================================
    // 🎫 TOTP MANAGEMENT
    // ========================================================================

    /**
     * 🔑 Enable TOTP for User
     *
     * Generates TOTP secret and stores in database.
     *
     * @param int $userID User ID
     * @return array Result with secret and provisioning URI
     * @throws RuntimeException If operation fails
     *
     * @example
     * ```php
     * $result = MFA::enableTOTP($userID);
     * echo $result['secret']; // Base32 secret
     * echo $result['qr_uri']; // otpauth:// URI for QR code
     * ```
     */
    public static function enableTOTP(int $userID): array
    {
        try {
            // 🔐 Generate TOTP secret
            $secret = TOTP::generateSecret();

            // 📧 Get user email for provisioning URI
            $user = Database::fetchOne(
                "SELECT email, username, displayName FROM tblUsers WHERE userID = ?",
                [$userID],
                'i'
            );

            if (!$user) {
                throw new RuntimeException('User not found');
            }

            // 🔒 Encrypt secret before storing
            $encryptedSecret = SecurityUtils::encrypt($secret);

            // 💾 Keep the new secret beside the active one, switched off until a
            //    code from it is confirmed. Only an earlier unfinished
            //    enrolment is thrown away: the working authenticator must stay,
            //    or starting (and abandoning) a setup would turn MFA off.
            Database::query(
                "DELETE FROM tblUserMFA WHERE userID = ? AND mfaType = 'totp'
                 AND NOT (mfaEnabled = 1 AND isVerified = 1)",
                [$userID],
                'i'
            );

            Database::query(
                "INSERT INTO tblUserMFA (userID, mfaType, mfaEnabled, mfaSecret, isVerified, createdAt)
                 VALUES (?, 'totp', 0, ?, 0, NOW())",
                [$userID, $encryptedSecret],
                'is'
            );

            // 📱 Generate provisioning URI for QR code
            $accountName = $user['email'];
            $issuer = getSetting('app.name', 'SIGNula');
            $provisioningUri = TOTP::getProvisioningUri($secret, $accountName, $issuer);

            // 📊 Log activity
            // 🔧 B-043: signature is (userID, activityType, category, severity,
            //    description). Previously the description sat in the category
            //    slot and truncated to '' under STRICT_ALL_TABLES. MFA is a
            //    security-domain event → category 'security'.
            ActivityLogger::log($userID, 'mfa_totp_setup_started', 'security', 'info', 'User started TOTP setup');

            return [
                'success' => true,
                'secret' => $secret,
                'qr_uri' => $provisioningUri,
                'message' => 'TOTP secret generated successfully'
            ];

        } catch (Exception $e) {
            error_log('TOTP enable error: ' . $e->getMessage());
            throw new RuntimeException('Failed to enable TOTP');
        }
    }

    /**
     * ✅ Verify and Activate TOTP
     *
     * Verifies TOTP code and activates MFA for user.
     *
     * @param int $userID User ID
     * @param string $code 6-digit TOTP code
     * @return array Verification result with backup codes
     *
     * @example
     * ```php
     * $result = MFA::verifyAndActivateTOTP($userID, '123456');
     * if ($result['success']) {
     *     // Show backup codes to user
     *     foreach ($result['backup_codes'] as $code) {
     *         echo $code . "\n";
     *     }
     * }
     * ```
     */
    public static function verifyAndActivateTOTP(int $userID, string $code): array
    {
        try {
            // 🔍 Get encrypted secret from database
            $mfaData = Database::fetchOne(
                "SELECT mfaID, mfaSecret FROM tblUserMFA
                 WHERE userID = ? AND mfaType = 'totp' AND mfaEnabled = 0 AND isVerified = 0
                 ORDER BY mfaID DESC LIMIT 1",
                [$userID],
                'i'
            );

            if (!$mfaData) {
                return ['success' => false, 'message' => 'TOTP not set up for this account'];
            }

            // 🔓 Decrypt secret
            $secret = SecurityUtils::decrypt($mfaData['mfaSecret']);

            // ✅ Verify TOTP code, remembering which time step it belongs to
            $step = TOTP::matchTimeStep($secret, $code);
            if ($step === null) {
                // 📊 Log failed verification
                // 🔧 B-043: corrected arg order — category 'security',
                //    severity 'warning' (a failed verification attempt).
                ActivityLogger::log($userID, 'mfa_totp_verification_failed', 'security', 'warning', 'Failed TOTP verification attempt');

                return ['success' => false, 'message' => 'Invalid verification code'];
            }

            // 🎲 A new set of backup codes replaces any old set
            $backupCodes = self::generateBackupCodes($userID, true);

            // ✅ Switch the new authenticator on, then drop the one it replaces
            Database::query(
                // lastTotpStep: the confirming code is used up, so it cannot be
                // entered again at sign-in
                "UPDATE tblUserMFA SET mfaEnabled = 1, isVerified = 1, lastTotpStep = ?, updatedAt = NOW()
                 WHERE mfaID = ?",
                [$step, $mfaData['mfaID']],
                'ii'
            );
            Database::query(
                "DELETE FROM tblUserMFA WHERE userID = ? AND mfaType = 'totp' AND mfaID <> ?",
                [$userID, $mfaData['mfaID']],
                'ii'
            );

            // 📊 Log successful activation
            // 🔧 B-043: corrected arg order — category 'security', severity 'info'.
            ActivityLogger::log($userID, 'mfa_totp_activated', 'security', 'info', 'TOTP authentication activated successfully');

            return [
                'success' => true,
                'message' => 'TOTP activated successfully',
                'backup_codes' => $backupCodes
            ];

        } catch (Exception $e) {
            error_log('TOTP verification error: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Verification failed'];
        }
    }

    /**
     * 🔓 Verify TOTP Code (for login)
     *
     * Verifies TOTP code during login process.
     *
     * @param int $userID User ID
     * @param string $code 6-digit TOTP code
     * @return bool True if code is valid
     */
    public static function verifyTOTP(int $userID, string $code): bool
    {
        try {
            // 🔍 Get encrypted secret
            $mfaData = Database::fetchOne(
                "SELECT mfaSecret FROM tblUserMFA
                 WHERE userID = ? AND mfaType = 'totp' AND mfaEnabled = 1",
                [$userID],
                'i'
            );

            if (!$mfaData) {
                return false;
            }

            // 🔓 Decrypt secret
            $secret = SecurityUtils::decrypt($mfaData['mfaSecret']);

            // ✅ Verify code, and accept each one only once
            $step = TOTP::matchTimeStep($secret, $code);
            $isValid = $step !== null && self::consumeTotpStep($userID, $step);

            // 📊 Log verification attempt
            if ($isValid) {
                // 🔧 B-043: corrected arg order — category 'security', severity 'info'.
                ActivityLogger::log($userID, 'mfa_totp_verified', 'security', 'info', 'TOTP code verified successfully');
            } else {
                // 🔧 B-043: corrected arg order — category 'security', severity 'warning'.
                ActivityLogger::log($userID, 'mfa_totp_failed', 'security', 'warning', 'Invalid TOTP code entered');
            }

            return $isValid;

        } catch (Exception $e) {
            error_log('TOTP verification error: ' . $e->getMessage());
            return false;
        }
    }

    // ========================================================================
    // 🔢 ATTEMPT LIMIT AND SINGLE USE
    // ========================================================================

    /**
     * 🔢 Count one code attempt and say whether it may be checked
     *
     * Counted per ACCOUNT, before the code is checked, so neither a new
     * session nor many requests at once gets extra guesses. A successful
     * sign-in clears the count.
     *
     * @return bool False when the account has used up its attempts
     */
    public static function registerCodeAttempt(int $userID): bool
    {
        $max = (int) getSetting('mfa.verify.max_attempts', 5);
        $window = max(60, (int) getSetting('mfa.verify.window_seconds', 900));
        if ($max <= 0) {
            $max = 5; // a limit cannot be switched off by mistake
        }

        // attempts is assigned first, so it still sees the old windowStart.
        Database::query(
            "INSERT INTO tblMFAAttempts (userID, attempts, windowStart) VALUES (?, 1, NOW())
             ON DUPLICATE KEY UPDATE
                attempts = IF(windowStart < NOW() - INTERVAL ? SECOND, 1, attempts + 1),
                windowStart = IF(attempts = 1, NOW(), windowStart)",
            [$userID, $window],
            'ii'
        );

        $row = Database::fetchOne("SELECT attempts FROM tblMFAAttempts WHERE userID = ?", [$userID], 'i');

        return $row !== null && (int) $row['attempts'] <= $max;
    }

    /**
     * 🔏 Fresh proof before MFA is changed or switched off
     *
     * A signed-in session is not enough (it may be borrowed or stolen), so
     * every page and API route that changes MFA asks this first. Either the
     * account password or a current code (authenticator or backup) will do;
     * both kinds of guess are counted and limited. An account with no password
     * and no MFA (social or passkey only) has nothing to ask for here; the
     * step that switches MFA on asks confirmEnable() instead.
     *
     * @return array{success: bool, message: string}
     */
    public static function confirmChange(int $userID, string $password, string $code): array
    {
        $hasPassword = Auth::getPasswordHash($userID) !== '';
        $mfaOn = self::isEnabled($userID);

        if ($password !== '' && $hasPassword) {
            return Auth::confirmPassword($userID, $password);
        }

        if ($code !== '' && $mfaOn) {
            if (!self::registerCodeAttempt($userID)) {
                return ['success' => false, 'message' => 'Too many wrong codes. Please wait and try again.'];
            }
            if (self::verifyTOTP($userID, $code) || self::verifyBackupCode($userID, $code)) {
                self::clearCodeAttempts($userID);
                return ['success' => true, 'message' => ''];
            }
            return ['success' => false, 'message' => 'That code is not correct.'];
        }

        if (!$hasPassword && !$mfaOn) {
            return ['success' => true, 'message' => ''];
        }

        return ['success' => false,
            'message' => 'Enter your password or a current authenticator code to make this change.'];
    }

    /**
     * ✉️ Must this account be sent a code before MFA can be switched on?
     * True when it has no password to ask for and no MFA yet.
     */
    public static function needsEmailedSetupCode(int $userID): bool
    {
        return Auth::getPasswordHash($userID) === '' && !self::isEnabled($userID);
    }

    /**
     * 🔏 Fresh proof before a new authenticator is switched on
     *
     * With MFA already on this is confirmChange(). Turning it on for the
     * first time needs the account password, or, for an account without one,
     * the one-time code from sendSetupCode(). Otherwise anyone holding the
     * session could add their own authenticator and lock the owner out.
     *
     * The emailed code is spent by useUpSetupCodes() once MFA is on, so a
     * mistyped authenticator code does not cost the owner a new email.
     *
     * @return array{success: bool, message: string}
     */
    public static function confirmEnable(int $userID, string $password, string $code, string $emailCode): array
    {
        if (self::isEnabled($userID)) {
            return self::confirmChange($userID, $password, $code);
        }

        if (Auth::getPasswordHash($userID) !== '') {
            return $password !== ''
                ? Auth::confirmPassword($userID, $password)
                : ['success' => false, 'message' => 'Enter your password to turn this on.'];
        }

        $emailCode = str_replace([' ', '-'], '', $emailCode);
        if ($emailCode === '') {
            return ['success' => false, 'message' => 'Enter the code we emailed to you to turn this on.'];
        }
        if (!self::registerCodeAttempt($userID)) {
            return ['success' => false, 'message' => 'Too many wrong codes. Please wait and try again.'];
        }
        $tokens = Database::fetchAll(
            "SELECT token FROM tblVerificationTokens
             WHERE userID = ? AND tokenType = 'mfa_setup' AND isUsed = 0 AND expiresAt > NOW()
             ORDER BY createdAt DESC LIMIT 3",
            [$userID],
            'i'
        );
        foreach ($tokens as $token) {
            if (SecurityUtils::verifyPassword($emailCode, $token['token'])) {
                self::clearCodeAttempts($userID);
                return ['success' => true, 'message' => ''];
            }
        }

        return ['success' => false, 'message' => 'That emailed code is wrong or has expired.'];
    }

    /**
     * 📧 Email the one-time code that confirmEnable() asks for
     *
     * @return array{success: bool, message: string}
     */
    public static function sendSetupCode(int $userID): array
    {
        if (!self::needsEmailedSetupCode($userID)) {
            return ['success' => false, 'message' => 'No emailed code is needed for this account'];
        }

        return self::emailOneTimeCode($userID, 'mfa_setup');
    }

    /**
     * 🗑️ An emailed set-up code works for one switch-on only
     */
    public static function useUpSetupCodes(int $userID): void
    {
        Database::query(
            "UPDATE tblVerificationTokens SET isUsed = 1, usedAt = NOW()
             WHERE userID = ? AND tokenType = 'mfa_setup' AND isUsed = 0",
            [$userID],
            'i'
        );
    }

    /**
     * 🧹 Forget the attempt count after a correct code
     */
    public static function clearCodeAttempts(int $userID): void
    {
        Database::query("DELETE FROM tblMFAAttempts WHERE userID = ?", [$userID], 'i');
    }

    /**
     * 🎟️ Use up an authenticator time step
     *
     * @return bool False when this or a later code has already been used
     */
    public static function consumeTotpStep(int $userID, int $step): bool
    {
        Database::query(
            "UPDATE tblUserMFA SET lastTotpStep = ?, lastUsedAt = NOW()
             WHERE userID = ? AND mfaType = 'totp' AND mfaEnabled = 1
               AND (lastTotpStep IS NULL OR lastTotpStep < ?)",
            [$step, $userID, $step],
            'iii'
        );

        return Database::getAffectedRows() > 0;
    }

    // ========================================================================
    // 🎲 BACKUP CODES MANAGEMENT
    // ========================================================================

    /**
     * 🎲 Generate Backup Codes
     *
     * Generates and stores backup recovery codes for user.
     * Returns plain codes to display to user (store securely!).
     *
     * @param int $userID User ID
     * @param bool $regenerate Whether to regenerate (invalidates old codes)
     * @return array Array of backup codes
     *
     * @example
     * ```php
     * $codes = MFA::generateBackupCodes($userID);
     * // Display these codes to user ONCE - they cannot be retrieved again
     * ```
     */
    public static function generateBackupCodes(int $userID, bool $regenerate = false): array
    {
        try {
            // 🗑️ Remove old codes if regenerating
            if ($regenerate) {
                Database::query(
                    "DELETE FROM tblUserMFA WHERE userID = ? AND mfaType = 'backup_codes'",
                    [$userID],
                    'i'
                );
            }

            // 🎲 Generate backup codes
            $backupCodes = SecurityUtils::generateBackupCodes(
                self::BACKUP_CODE_COUNT,
                self::BACKUP_CODE_LENGTH
            );

            // 💾 Store hashed codes in database
            foreach ($backupCodes as $code) {
                // 🔒 Hash code before storing (one-way hash, cannot retrieve)
                $hashedCode = SecurityUtils::hashPassword($code);

                $query = "
                    INSERT INTO tblUserMFA
                    (userID, mfaType, mfaSecret, mfaEnabled, isVerified, createdAt)
                    VALUES (?, 'backup_codes', ?, 1, 1, NOW())
                ";

                Database::query(
                    $query,
                    [$userID, $hashedCode],
                    'is'
                );
            }

            // 📊 Log activity
            $action = $regenerate ? 'mfa_backup_codes_regenerated' : 'mfa_backup_codes_generated';
            // 🔧 B-043: corrected arg order — category 'security', severity 'info'.
            ActivityLogger::log($userID, $action, 'security', 'info', 'Backup codes ' . ($regenerate ? 'regenerated' : 'generated'));

            // ✅ Return plain codes (display to user only once!)
            return $backupCodes;

        } catch (Exception $e) {
            error_log('Backup code generation error: ' . $e->getMessage());
            throw new RuntimeException('Failed to generate backup codes');
        }
    }

    /**
     * ✅ Verify Backup Code
     *
     * Verifies backup code and marks it as used (single-use).
     *
     * @param int $userID User ID
     * @param string $code Backup code
     * @return bool True if code is valid
     */
    public static function verifyBackupCode(int $userID, string $code): bool
    {
        try {
            // 🧹 Clean input
            $code = strtoupper(str_replace([' ', '-'], '', $code));

            // 🔍 Get all unused backup codes for user
            $query = "
                SELECT mfaID, mfaSecret
                FROM tblUserMFA
                WHERE userID = ?
                AND mfaType = 'backup_codes'
                AND mfaEnabled = 1
                AND isVerified = 1
            ";

            $codes = Database::fetchAll($query, [$userID], 'i');

            if (empty($codes)) {
                return false;
            }

            // 🔐 Check against each hashed code
            foreach ($codes as $row) {
                if (SecurityUtils::verifyPassword($code, $row['mfaSecret'])) {
                    // ✅ Code is valid - mark as used (disable it)
                    Database::query(
                        "UPDATE tblUserMFA SET mfaEnabled = 0, updatedAt = NOW() WHERE mfaID = ? AND mfaEnabled = 1",
                        [$row['mfaID']],
                        'i'
                    );
                    if (Database::getAffectedRows() !== 1) {
                        return false; // another request used it first
                    }

                    // 📊 Log usage
                    // 🔧 B-043: corrected arg order — category 'security', severity 'info'.
                    ActivityLogger::log($userID, 'mfa_backup_code_used', 'security', 'info', 'Backup code used successfully');

                    // ⚠️ Check remaining codes and warn if low
                    $remaining = Database::fetchOne(
                        "SELECT COUNT(*) as count FROM tblUserMFA WHERE userID = ? AND mfaType = 'backup_codes' AND mfaEnabled = 1",
                        [$userID],
                        'i'
                    );

                    if ($remaining['count'] < 3) {
                        // 🚨 Log warning about low backup codes
                        // 🔧 B-043: corrected arg order — category 'security',
                        //    severity 'warning' (low remaining backup codes).
                        ActivityLogger::log($userID, 'mfa_backup_codes_low', 'security', 'warning', "Only {$remaining['count']} backup codes remaining");
                    }

                    return true;
                }
            }

            // 📊 Log failed attempt
            // 🔧 B-043: corrected arg order — category 'security', severity 'warning'.
            ActivityLogger::log($userID, 'mfa_backup_code_failed', 'security', 'warning', 'Invalid backup code entered');

            return false;

        } catch (Exception $e) {
            error_log('Backup code verification error: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * 📊 Get Remaining Backup Codes Count
     *
     * Returns count of unused backup codes.
     *
     * @param int $userID User ID
     * @return int Count of unused codes
     */
    public static function getRemainingBackupCodes(int $userID): int
    {
        try {
            $result = Database::fetchOne(
                "SELECT COUNT(*) as count FROM tblUserMFA WHERE userID = ? AND mfaType = 'backup_codes' AND mfaEnabled = 1",
                [$userID],
                'i'
            );

            return $result['count'] ?? 0;

        } catch (Exception $e) {
            error_log('Get backup codes count error: ' . $e->getMessage());
            return 0;
        }
    }

    // ========================================================================
    // 📧 EMAIL OTP MANAGEMENT
    // ========================================================================

    /**
     * ❓ May this account use an emailed code as its second factor?
     *
     * Yes when email is one of its MFA methods. For other accounts (for
     * example authenticator app only) it is a weaker way round their method,
     * so it needs the global setting mfa.email_otp.as_fallback, off by default.
     */
    public static function mayUseEmailCode(int $userID): bool
    {
        return in_array('email', self::getEnabledMethods($userID), true)
            || filter_var(getSetting('mfa.email_otp.as_fallback', false), FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * 📧 Send Email OTP
     *
     * Generates and sends OTP code via email.
     *
     * @param int $userID User ID
     * @return array Result ['success' => bool, 'message' => string]
     */
    public static function sendEmailOTP(int $userID): array
    {
        if (!self::mayUseEmailCode($userID)) {
            return ['success' => false, 'message' => 'Email codes are not available for this account'];
        }

        return self::emailOneTimeCode($userID, 'email_otp');
    }

    /**
     * 📨 Make, store and email a one-time code of one kind
     *
     * @return array{success: bool, message: string}
     */
    private static function emailOneTimeCode(int $userID, string $tokenType): array
    {
        try {
            // 📧 Get user email
            $user = Database::fetchOne(
                "SELECT email, username, displayName FROM tblUsers WHERE userID = ?",
                [$userID],
                'i'
            );

            if (!$user) {
                return ['success' => false, 'message' => 'User not found'];
            }

            // 🚦 Stop the button being used to flood the mailbox
            $recent = Database::fetchOne(
                "SELECT COUNT(*) AS count FROM tblVerificationTokens
                 WHERE userID = ? AND tokenType = ? AND createdAt > NOW() - INTERVAL 15 MINUTE",
                [$userID, $tokenType],
                'is'
            );
            if ((int) ($recent['count'] ?? 0) >= 3) {
                return ['success' => false, 'message' => 'Too many codes requested. Please wait 15 minutes.'];
            }

            // 🔢 Generate numeric OTP
            $otp = SecurityUtils::generateNumericCode(self::EMAIL_OTP_LENGTH);

            // 🔒 Hash OTP before storing
            $hashedOTP = SecurityUtils::hashPassword($otp);

            // 💾 Store OTP in database with expiration
            $expiresAt = new DateTime();
            $expiresAt->modify('+' . self::EMAIL_OTP_VALIDITY . ' seconds');

            $query = "
                INSERT INTO tblVerificationTokens
                (userID, tokenType, token, expiresAt, createdAt)
                VALUES (?, ?, ?, ?, NOW())
            ";

            Database::query(
                $query,
                [$userID, $tokenType, $hashedOTP, $expiresAt->format('Y-m-d H:i:s')],
                'isss'
            );

            // 📨 Send email (template "mfa_code")
            $emailSent = EmailService::sendTemplateEmail(
                $user['email'],
                'mfa_code',
                [
                    'displayName' => $user['displayName'] ?: $user['username'],
                    'mfaCode' => $otp,
                    'expiryMinutes' => intdiv(self::EMAIL_OTP_VALIDITY, 60)
                ],
                $userID,
                1
            );

            if (!$emailSent) {
                return ['success' => false, 'message' => 'Failed to send verification email'];
            }

            // 📊 Log activity
            // 🔧 B-043: corrected arg order — category 'security', severity 'info'.
            ActivityLogger::log($userID, 'mfa_email_otp_sent', 'security', 'info', 'Email OTP sent to ' . $user['email']);

            return [
                'success' => true,
                'message' => 'Verification code sent to your email'
            ];

        } catch (Exception $e) {
            error_log('Email OTP send error: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to send verification code'];
        }
    }

    /**
     * ✅ Verify Email OTP
     *
     * Verifies email OTP code.
     *
     * @param int $userID User ID
     * @param string $code OTP code
     * @return bool True if code is valid
     */
    public static function verifyEmailOTP(int $userID, string $code): bool
    {
        try {
            // 🧹 Clean input
            $code = str_replace([' ', '-'], '', $code);

            // 🔍 Get recent OTP tokens
            $query = "
                SELECT tokenID, token
                FROM tblVerificationTokens
                WHERE userID = ?
                AND tokenType = 'email_otp'
                AND isUsed = 0
                AND expiresAt > NOW()
                ORDER BY createdAt DESC
                LIMIT 5
            ";

            $tokens = Database::fetchAll($query, [$userID], 'i');

            if (empty($tokens)) {
                // 🔧 B-043: corrected arg order — category 'security', severity 'warning'.
                ActivityLogger::log($userID, 'mfa_email_otp_failed', 'security', 'warning', 'No valid email OTP found');
                return false;
            }

            // 🔐 Check against each token
            foreach ($tokens as $token) {
                if (SecurityUtils::verifyPassword($code, $token['token'])) {
                    // ✅ Valid - mark as used
                    Database::query(
                        "UPDATE tblVerificationTokens SET isUsed = 1, usedAt = NOW() WHERE tokenID = ? AND isUsed = 0",
                        [$token['tokenID']],
                        'i'
                    );
                    if (Database::getAffectedRows() !== 1) {
                        return false; // another request used it first
                    }

                    // 🗑️ Invalidate other OTP tokens for this user
                    Database::query(
                        "UPDATE tblVerificationTokens SET isUsed = 1 WHERE userID = ? AND tokenType = 'email_otp' AND tokenID != ?",
                        [$userID, $token['tokenID']],
                        'ii'
                    );

                    // 📊 Log success
                    // 🔧 B-043: corrected arg order — category 'security', severity 'info'.
                    ActivityLogger::log($userID, 'mfa_email_otp_verified', 'security', 'info', 'Email OTP verified successfully');

                    return true;
                }
            }

            // 📊 Log failure
            // 🔧 B-043: corrected arg order — category 'security', severity 'warning'.
            ActivityLogger::log($userID, 'mfa_email_otp_failed', 'security', 'warning', 'Invalid email OTP entered');

            return false;

        } catch (Exception $e) {
            error_log('Email OTP verification error: ' . $e->getMessage());
            return false;
        }
    }

    // ========================================================================
    // 🔍 MFA STATUS & MANAGEMENT
    // ========================================================================

    /**
     * ❓ Check if User Has MFA Enabled
     *
     * Checks if user has any MFA method enabled.
     *
     * @param int $userID User ID
     * @return bool True if MFA is enabled
     */
    public static function isEnabled(int $userID): bool
    {
        try {
            $result = Database::fetchOne(
                "SELECT COUNT(*) as count FROM tblUserMFA WHERE userID = ? AND mfaType != 'backup_codes' AND mfaEnabled = 1 AND isVerified = 1",
                [$userID],
                'i'
            );

            return ($result['count'] ?? 0) > 0;

        } catch (Exception $e) {
            error_log('MFA status check error: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * 📊 Get User MFA Methods
     *
     * Returns list of enabled MFA methods for user.
     *
     * @param int $userID User ID
     * @return array Array of enabled MFA types
     */
    public static function getEnabledMethods(int $userID): array
    {
        try {
            $query = "
                SELECT mfaType
                FROM tblUserMFA
                WHERE userID = ?
                AND mfaType != 'backup_codes'
                AND mfaEnabled = 1
                AND isVerified = 1
            ";

            $results = Database::fetchAll($query, [$userID], 'i');

            return array_column($results, 'mfaType');

        } catch (Exception $e) {
            error_log('Get MFA methods error: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * 🚫 Disable MFA Method
     *
     * Disables specific MFA method for user.
     *
     * @param int $userID User ID
     * @param string $method MFA method type (totp, email, sms, etc.)
     * @return bool True if successful
     */
    public static function disableMethod(int $userID, string $method): bool
    {
        try {
            Database::query(
                "UPDATE tblUserMFA SET mfaEnabled = 0, updatedAt = NOW() WHERE userID = ? AND mfaType = ?",
                [$userID, $method],
                'is'
            );

            // 📊 Log activity
            // 🔧 B-043: corrected arg order — category 'security',
            //    severity 'warning' (disabling an MFA method reduces protection).
            ActivityLogger::log($userID, 'mfa_method_disabled', 'security', 'warning', "MFA method '{$method}' disabled");

            return true;

        } catch (Exception $e) {
            error_log('MFA disable error: ' . $e->getMessage());
            return false;
        }
    }

    // ========================================================================
    // 🖥️ TRUSTED DEVICES
    // ========================================================================

    /**
     * ✅ Mark Device as Trusted
     *
     * Marks current device as trusted to skip MFA.
     *
     * @param int $userID User ID
     * @param string $deviceFingerprint Unique device identifier
     * @return bool True if successful
     */
    public static function trustDevice(int $userID, string $deviceFingerprint): bool
    {
        try {
            // 🍪 Set secure cookie
            $tokenValue = SecurityUtils::generateToken(64);
            $hashedToken = SecurityUtils::hashPassword($tokenValue);

            // 💾 Store in database
            $expiresAt = new DateTime();
            $expiresAt->modify('+' . self::TRUSTED_DEVICE_DURATION . ' seconds');

            $query = "
                INSERT INTO tblVerificationTokens
                (userID, tokenType, token, expiresAt, createdAt)
                VALUES (?, 'trusted_device', ?, ?, NOW())
            ";

            Database::query(
                $query,
                [$userID, $hashedToken, $expiresAt->format('Y-m-d H:i:s')],
                'iss'
            );

            // 🍪 Set cookie on client
            setcookie(
                'mfa_trust_' . $userID,
                $tokenValue,
                [
                    'expires' => time() + self::TRUSTED_DEVICE_DURATION,
                    'path' => '/',
                    'domain' => '',
                    'secure' => true,
                    'httponly' => true,
                    'samesite' => 'Strict'
                ]
            );

            // 📊 Log activity
            // 🔧 B-043: corrected arg order — category 'security', severity 'info'.
            ActivityLogger::log($userID, 'mfa_device_trusted', 'security', 'info', 'Device marked as trusted');

            return true;

        } catch (Exception $e) {
            error_log('Trust device error: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * ❓ Check if Device is Trusted
     *
     * Checks if current device is trusted for this user.
     *
     * @param int $userID User ID
     * @return bool True if device is trusted
     */
    public static function isDeviceTrusted(int $userID): bool
    {
        try {
            // 🍪 Check for trust cookie
            $cookieName = 'mfa_trust_' . $userID;

            if (empty($_COOKIE[$cookieName])) {
                return false;
            }

            $tokenValue = $_COOKIE[$cookieName];

            // 🔍 Get tokens from database
            $query = "
                SELECT token
                FROM tblVerificationTokens
                WHERE userID = ?
                AND tokenType = 'trusted_device'
                AND isUsed = 0
                AND expiresAt > NOW()
            ";

            $tokens = Database::fetchAll($query, [$userID], 'i');

            // 🔐 Check against stored hashes
            foreach ($tokens as $row) {
                if (SecurityUtils::verifyPassword($tokenValue, $row['token'])) {
                    return true;
                }
            }

            return false;

        } catch (Exception $e) {
            error_log('Trust device check error: ' . $e->getMessage());
            return false;
        }
    }
}

// ✅ MFA class loaded successfully
