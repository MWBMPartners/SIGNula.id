<?php
/**
 * 🧪 A redirect to the age check must stop the page, even when output has
 * already started (#170). redirect() only exits while headers can still be
 * sent, so the served copy here writes a byte at the end of config.php when a
 * test asks for it.
 *
 * @package SIGNula\Tests\Integration\Pages
 */

namespace SIGNula\Tests\Integration\Pages;

require_once __DIR__ . '/PageTestCase.php';

class AgeRedirectOutputTest extends PageTestCase
{
    private const EARLY = ['X-Test-Output-First: 1'];

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::allowFakeProvider();
        file_put_contents(
            self::$web . '/_config/config.php',
            "\nif (!empty(\$_SERVER['HTTP_X_TEST_OUTPUT_FIRST'])) { echo 'early'; while (ob_get_level()) { ob_end_flush(); } flush(); }\n",
            FILE_APPEND
        );
        file_put_contents(self::$web . '/private_html/auth/providers/FakeidpOAuth.php', <<<'PHP'
<?php
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'OAuth.php';
class FakeidpOAuth extends OAuth
{
    public function __construct() { $this->providerName = 'fakeidp'; }
    public function getDisplayName(): string { return 'Fake IdP'; }
    public function exchangeCodeForToken(string $code): array { return ['access_token' => $code, 'expires_in' => 3600]; }
    public function getUserInfo(string $accessToken): array {
        return ['provider_id' => 'n-1', 'email' => $accessToken, 'email_verified' => true,
            'name' => 'New Person', 'first_name' => 'New', 'last_name' => 'Person'];
    }
    protected function normalizeUserData(array $rawData): array { return $rawData; }
}
PHP);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->switchOnProvider('fakeidp');
        $this->setting('compliance.age_gate.enabled', '1');
    }

    public function testSocialSignUpWithoutAnAnswerMakesNothing(): void
    {
        $this->http('GET', '/__oauth_state?p=fakeidp');
        $answer = $this->http('GET', '/oauth/callback?state=st&code=nobody%40example.test', headers: self::EARLY);

        $this->assertStringStartsWith('early', $answer['body']);
        $this->assertSame(0, (int) $this->value("SELECT COUNT(*) FROM tblUsers WHERE email = 'nobody@example.test'"));
        $this->assertSame(0, (int) $this->value("SELECT COUNT(*) FROM tblOAuthAccounts WHERE providerUserID = 'n-1'"));
    }

    public function testRegistrationFormIsNotShownWithoutAnAnswer(): void
    {
        $answer = $this->http('GET', '/register', headers: self::EARLY);

        $this->assertStringStartsWith('early', $answer['body']);
        $this->assertStringNotContainsString('name="email"', $answer['body']);
    }

    public function testDateFormIsNotShownWhereThePageRedirects(): void
    {
        $this->login($this->user()['userID']);
        $answer = $this->http('GET', '/age-check', headers: self::EARLY);

        $this->assertStringStartsWith('early', $answer['body']);
        $this->assertStringNotContainsString('name="birth_date"', $answer['body']);
    }
}
