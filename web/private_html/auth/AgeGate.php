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
 * 🚪 What the age rule (#170) asks of a new sign-up
 * ============================================================================
 *
 * /age-check works out the answer with AgeRule and leaves behind one of:
 *   - a pass in the session, good for 30 minutes and one new account, holding
 *     only childUntil and when it runs out; or
 *   - for somebody too young, a signed cookie holding only when it runs out,
 *     which stops new sign-ups from that browser for 24 hours.
 *
 * Neither holds the date of birth or the country.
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
    public const PASS_SECONDS = 1800;
    public const BLOCK_COOKIE = 'SIGNULA_AGE_WAIT';
    public const BLOCK_SECONDS = 86400;

    public const UNAVAILABLE_MESSAGE = 'New accounts are not available at the moment. If you already have one, you can still sign in.';

    /**
     * May an account be created in this request?
     *
     * @return array<string,?string>|null null: no. An empty array: yes, the rule
     *         is off and nothing extra is stored. Otherwise: yes, and the new
     *         row must be given these columns (ageStatus, childUntil).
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
        unset($_SESSION[self::SESSION_KEY]);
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

    private static function signedExpiry(int $expires): string
    {
        $key = defined('ENCRYPTION_KEY') && ENCRYPTION_KEY !== '' ? ENCRYPTION_KEY : (string) getenv('ENCRYPTION_KEY');
        if ($key === '') {
            throw new RuntimeException('Encryption key not configured');
        }

        return $expires . '.' . hash_hmac('sha256', 'age-wait:' . $expires, $key);
    }
}
