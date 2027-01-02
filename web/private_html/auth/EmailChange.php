<?php
/**
 * ============================================================================
 * 📧 SIGNula - Changing an account's e-mail address
 * ============================================================================
 *
 * The address on the account does not change until somebody opens the link
 * sent to the new one, so nothing (apps included) is ever given an address
 * nobody has confirmed. The old address is told when a change is asked for and
 * again when it happens. The waiting address lives in the 'email_change' row
 * of tblVerificationTokens.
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

class EmailChange
{
    /**
     * Ask for a change. The caller has already confirmed the password, checked
     * the address is well formed and that no other account has it.
     *
     * @param array $user the account as it is now (userID, email, displayName)
     */
    public static function request(array $user, string $newEmail): void
    {
        $userID = (int) $user['userID'];
        $minutes = (int) getSetting('security.email_verification_expiry_minutes', 1440);
        $token = SecurityUtils::generateToken();
        $code = SecurityUtils::generateNumericCode(6);

        self::cancel($userID); // only the newest request counts
        Database::query(
            "INSERT INTO tblVerificationTokens (userID, token, tokenType, email, code, expiresAt)
             VALUES (?, ?, 'email_change', ?, ?, DATE_ADD(NOW(), INTERVAL ? MINUTE))",
            [$userID, $token, $newEmail, $code, $minutes],
            'isssi'
        );

        $variables = [
            'displayName'      => ($user['displayName'] ?? '') ?: 'User',
            'oldEmail'         => $user['email'],
            'newEmail'         => $newEmail,
            'verificationUrl'  => getSetting('url.base', 'https://signula.id') . '/verify-email?token=' . rawurlencode($token),
            'verificationCode' => $code,
            'expiryMinutes'    => intdiv($minutes, 60) . ' hours',
        ];
        EmailService::sendTemplateEmail($newEmail, 'email_change_verification', $variables, $userID, 2);
        // The old address gets no link or code
        EmailService::sendTemplateEmail($user['email'], 'email_change_notice', array_intersect_key(
            $variables,
            ['displayName' => 0, 'oldEmail' => 0, 'newEmail' => 0]
        ), $userID, 2);

        ActivityLogger::log($userID, 'email_change', 'account', 'info', 'Email change requested to ' . $newEmail);
    }

    /** Forget a change that is still waiting */
    public static function cancel(int $userID): void
    {
        Database::query(
            "UPDATE tblVerificationTokens SET isUsed = TRUE, usedAt = NOW()
             WHERE userID = ? AND tokenType = 'email_change' AND isUsed = FALSE",
            [$userID],
            'i'
        );
    }

    /**
     * The link sent to a new address was opened.
     *
     * @return bool false when the token is not a usable change (nothing done)
     */
    public static function confirm(string $token): bool
    {
        $found = Database::fetchOne(
            "SELECT t.tokenID, t.userID, t.email, u.email AS oldEmail, u.displayName
             FROM tblVerificationTokens t
             JOIN tblUsers u ON u.userID = t.userID AND u.deletedAt IS NULL
                  AND u.accountStatus IN ('active', 'pending')
             WHERE t.token = ? AND t.tokenType = 'email_change'
               AND t.isUsed = FALSE AND t.expiresAt > NOW()",
            [$token],
            's'
        );
        if ($found === null) {
            return false;
        }
        $userID = (int) $found['userID'];

        Database::beginTransaction();
        try {
            Database::query(
                "UPDATE tblVerificationTokens SET isUsed = TRUE, usedAt = NOW() WHERE tokenID = ? AND isUsed = FALSE",
                [$found['tokenID']],
                'i'
            );
            // Somebody else may have taken the address while the link waited
            if (Database::getAffectedRows() !== 1 || Database::fetchOne(
                "SELECT userID FROM tblUsers WHERE email = ? AND userID <> ?",
                [$found['email'], $userID],
                'si'
            ) !== null) {
                Database::rollback();

                return false;
            }
            Database::query(
                "UPDATE tblUsers SET email = ?, emailVerified = TRUE, emailVerifiedAt = NOW(), updatedAt = NOW(),
                        accountStatus = IF(accountStatus = 'pending', 'active', accountStatus)
                 WHERE userID = ?",
                [$found['email'], $userID],
                'si'
            );
            // Links already sent to the old address must stop working
            Auth::voidEmailedTokens($userID);
            Database::commit();
        } catch (\Throwable $e) {
            Database::rollback();
            throw $e;
        }

        EmailService::sendTemplateEmail($found['oldEmail'], 'email_changed_notice', [
            'displayName' => $found['displayName'] ?: 'User',
            'oldEmail'    => $found['oldEmail'],
            'newEmail'    => $found['email'],
        ], $userID, 2);
        ActivityLogger::log($userID, 'email_changed', 'account', 'info', 'Email address changed and confirmed');

        return true;
    }
}
