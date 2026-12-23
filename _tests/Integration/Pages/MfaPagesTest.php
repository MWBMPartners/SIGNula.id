<?php
/**
 * 🧪 The MFA pages, driven over HTTP
 *
 * @package SIGNula\Tests\Integration\Pages
 */

namespace SIGNula\Tests\Integration\Pages;

require_once __DIR__ . '/PageTestCase.php';

class MfaPagesTest extends PageTestCase
{
    public function testTheSetupPageRenders(): void
    {
        $user = $this->user();
        $this->login($user['userID']);

        $page = $this->http('GET', '/mfa/setup');

        $this->assertSame(200, $page['status'], substr($page['body'], 0, 300));
        $this->assertStringContainsString('</html>', $page['body']);
    }

    public function testStartingEnrolmentLeavesTheActiveAuthenticatorWorking(): void
    {
        $user = $this->user();
        $secret = $this->enrolTotp($user['userID']);
        $this->login($user['userID']);

        $this->post('/mfa/setup', ['action' => 'setup_totp', 'current_password' => self::PASSWORD]);

        $this->assertSame($secret, $this->activeTotpSecret($user['userID']));
    }

    public function testConfirmingSwapsAuthenticatorsAndTheCodeCannotBeUsedAgain(): void
    {
        $user = $this->user();
        $old = $this->enrolTotp($user['userID']);
        $this->login($user['userID']);
        $this->post('/mfa/setup', ['action' => 'setup_totp', 'current_password' => self::PASSWORD]);
        $new = $this->session()['totp_secret'];

        $code = \TOTP::generateCode($new);
        $this->post('/mfa/setup', ['action' => 'verify_totp', 'code' => $code]);

        $this->assertSame($new, $this->activeTotpSecret($user['userID']));
        $this->assertNotSame($old, $new);
        $this->assertSame(1, (int) $this->value(
            "SELECT COUNT(*) FROM tblUserMFA WHERE userID = ? AND mfaType = 'totp'", [$user['userID']]));

        // Sign-in asks for a second factor: the enrolment code must not do
        $step = (int) $this->value(
            "SELECT lastTotpStep FROM tblUserMFA WHERE userID = ? AND mfaType = 'totp'", [$user['userID']]);
        $this->assertGreaterThanOrEqual(intdiv(time(), 30) - 1, $step);
        $this->assertNotNull(\TOTP::matchTimeStep($new, $code));
        $this->assertLessThanOrEqual($step, \TOTP::matchTimeStep($new, $code));
    }
}
