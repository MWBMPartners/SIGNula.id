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
    protected function setUp(): void
    {
        parent::setUp();
        // Other tests empty the template table
        $this->sql("INSERT IGNORE INTO tblEmailTemplates (templateKey, templateName, subject, bodyHTML, bodyText)
            VALUES ('mfa_code', 'MFA code', 'Your code', '<p>{{mfaCode}}</p>', 'Your code is {{mfaCode}}')");
    }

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

        $this->post('/mfa/setup', ['action' => 'setup_totp', 'password' => self::PASSWORD]);

        $this->assertSame($secret, $this->activeTotpSecret($user['userID']));
    }

    public function testConfirmingSwapsAuthenticatorsAndTheCodeCannotBeUsedAgain(): void
    {
        $user = $this->user();
        $old = $this->enrolTotp($user['userID']);
        $this->login($user['userID']);
        $this->post('/mfa/setup', ['action' => 'setup_totp', 'password' => self::PASSWORD]);
        $new = $this->session()['totp_secret'];

        $code = \TOTP::generateCode($new);
        $this->post('/mfa/setup', ['action' => 'verify_totp', 'code' => $code,
            'password' => self::PASSWORD]);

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

    public function testTurningMfaOnNeedsThePasswordOnThePage(): void
    {
        $user = $this->user();
        $this->login($user['userID']);
        $this->post('/mfa/setup', ['action' => 'setup_totp', 'password' => self::PASSWORD]);
        $page = $this->http('GET', '/mfa/setup?step=verify');
        $new = $this->session()['totp_secret'];
        $this->assertStringContainsString('name="password"', $page['body']);

        foreach ([[], ['password' => 'not-the-password']] as $proof) {
            $this->post('/mfa/setup?step=verify',
                $proof + ['action' => 'verify_totp', 'code' => \TOTP::generateCode($new)]);
            $this->assertNull($this->activeTotpSecret($user['userID']));
        }

        $this->post('/mfa/setup?step=verify', ['action' => 'verify_totp',
            'code' => \TOTP::generateCode($new), 'password' => self::PASSWORD]);
        $this->assertSame($new, $this->activeTotpSecret($user['userID']));
    }

    public function testAnAccountWithoutAPasswordTurnsMfaOnWithAnEmailedCode(): void
    {
        $user = $this->user([], '');
        $this->login($user['userID']);
        $this->post('/mfa/setup', ['action' => 'setup_totp']);
        $page = $this->http('GET', '/mfa/setup?step=verify');
        $new = $this->session()['totp_secret'];
        $this->assertStringContainsString('name="email_code"', $page['body']);
        $emailed = $this->emailedCode($user['email']);

        foreach ([[], ['email_code' => $emailed === '000000' ? '111111' : '000000']] as $proof) {
            $this->post('/mfa/setup?step=verify',
                $proof + ['action' => 'verify_totp', 'code' => \TOTP::generateCode($new)]);
            $this->assertNull($this->activeTotpSecret($user['userID']));
        }

        $this->post('/mfa/setup?step=verify', ['action' => 'verify_totp',
            'code' => \TOTP::generateCode($new), 'email_code' => $emailed]);
        $this->assertSame($new, $this->activeTotpSecret($user['userID']));
        $this->assertSame(0, (int) $this->value("SELECT COUNT(*) FROM tblVerificationTokens
            WHERE userID = ? AND tokenType = 'mfa_setup' AND isUsed = 0", [$user['userID']]));
    }

    public function testTheApiNeedsTheSameProofToTurnMfaOn(): void
    {
        foreach ([self::PASSWORD, ''] as $password) {
            $browser = $password === '' ? 'none' : 'with';
            $user = $this->user([], $password);
            $this->login($user['userID'], $browser);
            $start = $this->api('POST', '/mfa/enable',
                $password === '' ? ['code' => ''] : ['password' => $password], $browser);
            $secret = $start['json']['data']['secret'] ?? null;
            $this->assertNotNull($secret, $start['body']);

            $this->api('POST', '/mfa/enable', ['code' => \TOTP::generateCode($secret)], $browser);
            $this->assertNull($this->activeTotpSecret($user['userID']), $browser);

            $proof = $password === ''
                ? ['email_code' => $this->emailedCode($user['email'])]
                : ['password' => $password];
            $done = $this->api('POST', '/mfa/enable',
                $proof + ['code' => \TOTP::generateCode($secret)], $browser);
            $this->assertSame($secret, $this->activeTotpSecret($user['userID']), $done['body']);
        }
    }

    /** The six-digit code in the newest email to this address */
    private function emailedCode(string $email): string
    {
        $text = (string) $this->value(
            "SELECT bodyText FROM tblEmailQueue WHERE recipientEmail = ? ORDER BY emailID DESC LIMIT 1", [$email]);
        $this->assertSame(1, preg_match('/\b\d{6}\b/', $text, $m), "No code emailed to {$email}");
        return $m[0];
    }

    public function testAnAbandonedEnrolmentCannotBeFinishedWithTheSessionAlone(): void
    {
        $user = $this->user();
        $old = $this->enrolTotp($user['userID']);
        $this->login($user['userID']);
        $this->post('/mfa/setup', ['action' => 'setup_totp', 'password' => self::PASSWORD]);

        // Later, someone holding the session reads the pending secret
        $page = $this->http('GET', '/mfa/setup?step=verify');
        $new = $this->session()['totp_secret'];
        $this->assertStringContainsString($new, $page['body']);

        $this->post('/mfa/setup?step=verify',
            ['action' => 'verify_totp', 'code' => \TOTP::generateCode($new)]);
        $this->post('/mfa/setup?step=verify', ['action' => 'verify_totp',
            'code' => \TOTP::generateCode($new), 'password' => 'not-the-password']);
        $this->assertSame($old, $this->activeTotpSecret($user['userID']));
        $this->assertStringContainsString('name="password"', $page['body']);

        // The owner can still finish with a code from the old authenticator
        $this->post('/mfa/setup?step=verify', ['action' => 'verify_totp',
            'code' => \TOTP::generateCode($new), 'mfa_code' => \TOTP::generateCode($old)]);
        $this->assertSame($new, $this->activeTotpSecret($user['userID']));
    }
}
