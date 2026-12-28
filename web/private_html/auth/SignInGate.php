<?php
/**
 * ============================================================================
 * 🚧 SIGNula - What a signed-in account must do before it is given anything
 * ============================================================================
 *
 * One rule for every door: pages, the API, tokens, authorisation codes, user
 * details and SAML assertions. Signing in (password, passkey, e-mailed link,
 * social) still makes a session, so the person can reach the page where they do
 * what is owed; whatever uses that session, or a token made from it, asks here.
 *
 * Two things can be owed: the age check (#170, AgeRule) and, where the operator
 * requires it, confirming the e-mail address (#181). "Requires it" means
 * email_verification.required is on AND
 * email_verification.allow_login_unverified is off.
 *
 * Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
 *
 * @package    SIGNula
 * @subpackage Auth
 * ============================================================================
 */

// 🚫 Prevent direct access
if (!defined('SIGNULA_INIT')) {
    http_response_code(403);
    die('Direct access not permitted');
}

require_once __DIR__ . '/AgeRule.php';

final class SignInGate
{
    public const AGE = 'age';
    public const EMAIL = 'email';

    /** Must this account confirm its e-mail address before it is given anything? */
    public static function emailConfirmationDue(?int $userID): bool
    {
        if ($userID === null
            || !filter_var(getSetting('email_verification.required', true), FILTER_VALIDATE_BOOLEAN)
            || filter_var(getSetting('email_verification.allow_login_unverified', true), FILTER_VALIDATE_BOOLEAN)
        ) {
            return false;
        }

        $user = Database::fetchOne(
            "SELECT emailVerified FROM tblUsers WHERE userID = ? AND deletedAt IS NULL",
            [$userID],
            'i'
        );

        return $user !== null && empty($user['emailVerified']);
    }

    /** What is owed: self::AGE, self::EMAIL, or null for nothing. Age first. */
    public static function holds(?int $userID): ?string
    {
        if (AgeRule::isDue($userID)) {
            return self::AGE;
        }

        return self::emailConfirmationDue($userID) ? self::EMAIL : null;
    }

    /** What to tell an API or AJAX caller */
    public static function message(string $hold): string
    {
        return $hold === self::AGE
            ? 'Please open SIGNula and answer the age check first.'
            : 'Please confirm your e-mail address first.';
    }
}
