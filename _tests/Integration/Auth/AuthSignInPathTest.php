<?php
/**
 * ============================================================================
 * 🧪 Auth::signIn() — the one sign-in path
 * ============================================================================
 *
 * Passkey, emailed-link and social sign-in call Auth::signIn(). These tests
 * prove it creates a real session, asks for MFA, and refuses locked,
 * suspended and deleted accounts; and that an emailed link works once.
 *
 * @package SIGNula\Tests\Integration\Auth
 */

namespace SIGNula\Tests\Integration\Auth;

use SIGNula\Tests\DatabaseTestCase;
use ReflectionClass;

requireSource('_config/database.php');
requireSource('private_html/security/SecurityUtils.php');
requireSource('private_html/security/TOTP.php');
requireSource('private_html/security/MFA.php');
requireSource('private_html/utils/ActivityLogger.php');
requireSource('private_html/utils/ErrorLogger.php');
requireSource('private_html/auth/Organization.php');
requireSource('private_html/auth/Auth.php');
requireSource('private_html/email/EmailService.php');
requireSource('private_html/auth/PasswordlessLoginHandler.php');

class AuthSignInPathTest extends DatabaseTestCase
{
    protected array $truncateTables = [
        'tblUsers', 'tblActivityLog', 'tblUserSessions', 'tblUserMFA',
        'tblPasswordlessTokens', 'tblMFAAttempts', 'tblVerificationTokens',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $_SESSION = [];
        $prop = (new ReflectionClass(\Auth::class))->getProperty('currentUserID');
        $prop->setAccessible(true);
        $prop->setValue(null, null);
        \Auth::$currentUser = null;
    }

    private function user(string $status = 'active', array $extra = []): int
    {
        return $this->insertRecord('tblUsers', array_merge([
            'userUUID' => self::generateTestUuid(),
            'email' => random_email('signin_path'),
            'username' => 'signin_' . uniqid(),
            'displayName' => 'Sign In Path',
            'accountStatus' => $status,
            'emailVerified' => 1,
            'createdAt' => date('Y-m-d H:i:s'),
        ], $extra));
    }

    public function testCreatesAResolvableSession(): void
    {
        $userID = $this->user();

        $result = \Auth::signIn($userID);

        $this->assertTrue($result['success'], $result['message']);
        $this->assertFalse($result['requiresMFA']);
        $this->assertSame($userID, \Auth::getCurrentUserID());
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('blockedStatuses')]
    public function testRefusesBlockedAccounts(string $status): void
    {
        $userID = $this->user($status);

        $result = \Auth::signIn($userID);

        $this->assertFalse($result['success']);
        $this->assertArrayNotHasKey('session_token', $_SESSION);
        $this->assertFalse(\Auth::loginOAuth($userID), 'the post-MFA route must refuse too');
    }

    public static function blockedStatuses(): array
    {
        return [['locked'], ['suspended'], ['deleted']];
    }

    public function testAsksForMfaBeforeCreatingASession(): void
    {
        $userID = $this->user();
        $this->insertRecord('tblUserMFA', [
            'userID' => $userID, 'mfaType' => 'totp', 'mfaEnabled' => 1,
            'mfaSecret' => 'x', 'isVerified' => 1,
        ]);

        $result = \Auth::signIn($userID, false, 'https://evil.example/');

        $this->assertTrue($result['requiresMFA']);
        $this->assertSame($userID, $_SESSION['mfa_user_id']);
        $this->assertArrayNotHasKey('user_id', $_SESSION);
        $this->assertArrayNotHasKey('userID', $_SESSION);
        $this->assertSame('/dashboard', $_SESSION['redirect_after_login']);
    }

    public function testSocialAutoLinkIsOffByDefaultAndGoogleAppleOnlyWhenOn(): void
    {
        $userID = $this->user();
        $may = static fn (string $p, mixed $v = true): bool => \Auth::mayAutoLinkSocialAccount($p, $v, $userID);

        setTestSetting('auth.social.auto_link_verified_email', false);
        $this->assertFalse($may('google'));

        setTestSetting('auth.social.auto_link_verified_email', true);
        $this->assertTrue($may('google'));
        $this->assertTrue($may('apple', 'true'));
        $this->assertFalse($may('apple', 'false'));
        $this->assertFalse($may('microsoft'));
        $this->assertFalse($may('facebook'));

        $this->insertRecord('tblUserMFA', [
            'userID' => $userID, 'mfaType' => 'totp', 'mfaEnabled' => 1,
            'mfaSecret' => 'x', 'isVerified' => 1,
        ]);
        $this->assertFalse($may('google'), 'never for an account that uses MFA');
        setTestSetting('auth.social.auto_link_verified_email', false);
    }

    public function testSocialAutoLinkNeedsTheExistingAccountsEmailToBeVerified(): void
    {
        setTestSetting('auth.social.auto_link_verified_email', true);
        // Anyone can register an account with somebody else's address
        $userID = $this->user('active', ['emailVerified' => 0]);

        $this->assertFalse(\Auth::mayAutoLinkSocialAccount('google', true, $userID));

        $this->db->query("UPDATE tblUsers SET emailVerified = 1 WHERE userID = {$userID}");
        $this->assertTrue(\Auth::mayAutoLinkSocialAccount('google', true, $userID));
        setTestSetting('auth.social.auto_link_verified_email', false);
    }

    public function testSecondFactorAttemptsAreLimitedPerAccount(): void
    {
        setTestSetting('mfa.verify.max_attempts', 3);
        $userID = $this->user();

        foreach ([true, true, true, false, false] as $expected) {
            $this->assertSame($expected, \MFA::registerCodeAttempt($userID));
        }

        \MFA::clearCodeAttempts($userID);
        $this->assertTrue(\MFA::registerCodeAttempt($userID));
    }

    public function testAnAuthenticatorCodeIsAcceptedOnlyOnce(): void
    {
        $userID = $this->user();
        $secret = \TOTP::generateSecret();
        $this->insertRecord('tblUserMFA', [
            'userID' => $userID, 'mfaType' => 'totp', 'mfaEnabled' => 1,
            'mfaSecret' => \SecurityUtils::encrypt($secret), 'isVerified' => 1,
        ]);
        $code = \TOTP::generateCode($secret);

        $this->assertTrue(\MFA::verifyTOTP($userID, $code));
        $this->assertFalse(\MFA::verifyTOTP($userID, $code));
        $this->assertFalse(\MFA::verifyTOTP($userID, \TOTP::generateCode($secret, time() - 30)),
            'nor an older one');
    }

    public function testAnEmailedCodeIsAcceptedOnce(): void
    {
        $userID = $this->user();
        $this->insertRecord('tblVerificationTokens', [
            'userID' => $userID, 'tokenType' => 'email_otp',
            'token' => \SecurityUtils::hashPassword('123456'),
            'expiresAt' => date('Y-m-d H:i:s', time() + 900),
        ]);

        $this->assertFalse(\MFA::mayUseEmailCode($userID), 'off unless enabled');
        $this->assertTrue(\MFA::verifyEmailOTP($userID, '123456'));
        $this->assertFalse(\MFA::verifyEmailOTP($userID, '123456'));
    }

    public function testEmailedLinkWorksExactlyOnce(): void
    {
        $userID = $this->user();
        $token = bin2hex(random_bytes(32));
        $this->insertRecord('tblPasswordlessTokens', [
            'userID' => $userID, 'email' => 'x@example.test',
            'token' => hash('sha256', $token), 'tokenHash' => hash('sha256', $token),
            'expiresAt' => date('Y-m-d H:i:s', time() + 900),
        ]);
        $handler = new \PasswordlessLoginHandler();

        $first = $handler->verifyLoginToken($token);
        $second = $handler->verifyLoginToken($token);

        $this->assertTrue($first['success'], $first['error'] ?? '');
        $this->assertSame($userID, (int) $first['userID']);
        $this->assertFalse($second['success']);
    }
}
