<?php
/**
 * 🧪 Signing in part way through an app's authorisation request ends back at
 * that request: by social sign-in, a second factor, or a new account and its
 * confirmation e-mail. Only a path on this site is ever carried.
 *
 * @package SIGNula\Tests\Integration\Pages
 */

namespace SIGNula\Tests\Integration\Pages;

require_once __DIR__ . '/PageTestCase.php';

requireSource('private_html/auth/OAuthClientManager.php');

class ReturnToAppPagesTest extends PageTestCase
{
    private const APP = '/oauth/authorize-idp?client_id=abc&redirect_uri=https%3A%2F%2Fapp.example.com%2Fcb&state=s%261';
    private const ELSEWHERE = ['https://evil.example/', '//evil.example/', '/\\evil.example', 'javascript:alert(1)'];

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        // Stands in for Google in the served copy only: the "code" it is given
        // is "providerUserID|email"
        file_put_contents(self::$web . '/private_html/auth/providers/GoogleOAuth.php', <<<'PHP'
<?php
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'OAuth.php';
class GoogleOAuth extends OAuth
{
    public function __construct() {
        $this->providerName = 'google';
        $this->clientId = $this->clientSecret = 'x';
        $this->redirectUri = '/oauth/callback';
        $this->authorizationEndpoint = 'https://provider.example/auth';
    }
    public function getDisplayName(): string { return 'Google'; }
    public function exchangeCodeForToken(string $code): array { return ['access_token' => $code, 'expires_in' => 3600]; }
    public function getUserInfo(string $accessToken): array {
        [$id, $email] = explode('|', $accessToken, 2);
        return ['provider_id' => $id, 'email' => $email, 'email_verified' => true,
            'name' => 'Fake Person', 'first_name' => 'Fake', 'last_name' => 'Person'];
    }
    protected function normalizeUserData(array $rawData): array { return $rawData; }
}
PHP);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->switchOnProvider('google');
    }

    /** Start at oauth/authorize, then come back from the provider */
    private function social(string $returnTo, string $code, string $browser = 'one'): array
    {
        $start = $this->http('GET', '/oauth/authorize?provider=google&purpose=signin&redirect=' . urlencode($returnTo), browser: $browser);
        parse_str((string) parse_url($start['location'], PHP_URL_QUERY), $sent);

        return $this->http('GET', '/oauth/callback?' . http_build_query(['state' => $sent['state'], 'code' => $code]),
            browser: $browser);
    }

    private function linked(array $user): string
    {
        $this->insertRecord('tblOAuthAccounts', [
            'userID' => $user['userID'], 'provider' => 'google', 'providerUserID' => "g-{$user['userID']}",
        ]);
        return "g-{$user['userID']}|{$user['email']}";
    }

    public function testSocialSignInReturnsToTheApp(): void
    {
        $user = $this->user();
        $this->assertSame(self::APP, $this->social(self::APP, $this->linked($user))['location']);
        $this->assertTrue($this->signedIn());
    }

    public function testANewSocialAccountReturnsToTheApp(): void
    {
        $email = 'new' . bin2hex(random_bytes(5)) . '@example.com';
        $this->assertSame(self::APP, $this->social(self::APP, "g-{$email}|{$email}")['location']);
    }

    public function testSocialSignInThenSecondFactorReturnsToTheApp(): void
    {
        $user = $this->user();
        $secret = $this->enrolTotp((int) $user['userID']);
        $this->assertSame('/mfa/verify', $this->social(self::APP, $this->linked($user))['location']);

        $answer = $this->post('/mfa/verify', ['code' => \TOTP::generateCode($secret), 'action' => 'verify_code']);
        $this->assertSame(self::APP, $answer['location'], substr(strip_tags($answer['body']), 0, 2000));
    }

    public function testSocialSignInNeverGoesToAnotherSite(): void
    {
        $user = $this->user();
        $code = $this->linked($user);
        foreach (self::ELSEWHERE as $i => $url) {
            $this->assertSame('/dashboard', $this->social($url, $code, "b{$i}")['location'], $url);
            $this->assertTrue($this->signedIn("b{$i}"));
        }
    }

    public function testTheSignInAndSignUpPagesKeepTheAddress(): void
    {
        $encoded = urlencode(self::APP);
        foreach (['/login', '/register'] as $path) {
            $body = $this->http('GET', "{$path}?redirect={$encoded}")['body'];
            $this->assertStringContainsString("purpose=signin&amp;redirect={$encoded}", $body, $path);
            $this->assertStringContainsString(($path === '/login' ? '/register' : '/login') . "?redirect={$encoded}", $body, $path);
            foreach (self::ELSEWHERE as $url) {
                $body = $this->http('GET', "{$path}?redirect=" . urlencode($url))['body'];
                $this->assertStringNotContainsString('redirect=', $body, "{$path} {$url}");
            }
        }
    }

    public function testSignUpAndEmailConfirmationReturnToTheApp(): void
    {
        $this->setting('security.form_protection.enabled', '0');
        $this->setting('security.captcha.provider', 'none');
        $name = 'n' . bin2hex(random_bytes(5));
        $email = "{$name}@example.com";
        // Other tests empty the templates; the message needs only the link
        $this->sql("INSERT IGNORE INTO tblEmailTemplates (templateKey, templateName, subject, bodyHTML, bodyText, isActive)
            VALUES ('email_verification', 'Email Verification', 'Confirm', '<a href=\"{{verificationUrl}}\">Confirm</a>', '{{verificationUrl}}', 1)");

        $page = $this->post('/register?redirect=' . urlencode(self::APP), [
            'email' => $email, 'username' => $name, 'password' => self::PASSWORD,
            'confirm_password' => self::PASSWORD, 'agree_terms' => '1',
        ])['body'];
        $this->assertStringContainsString('href="/login?redirect=' . urlencode(self::APP) . '"', $page);

        // The link in the e-mail that was queued
        $mail = (string) $this->value("SELECT bodyText FROM tblEmailQueue WHERE recipientEmail = ?
            ORDER BY emailID DESC LIMIT 1", [$email]);
        $this->assertSame(1, preg_match('~(/verify-email\?token=\S+)~', $mail, $link), $mail);

        $verified = $this->http('GET', $link[1])['body'];
        $this->assertStringContainsString('href="/login?redirect=' . urlencode(self::APP) . '"', $verified);

        $this->login((int) $this->value("SELECT userID FROM tblUsers WHERE email = ?", [$email]));
        $this->assertSame(self::APP, $this->http('GET', '/login?redirect=' . urlencode(self::APP))['location']);
        $this->assertSame(self::APP, $this->http('GET', '/verify-required?redirect=' . urlencode(self::APP))['location']);
    }

    public function testAnUnconfirmedAccountGetsNoCodeWhereConfirmationIsRequired(): void
    {
        $this->setting('oidc.enabled', '1');
        $this->setting('email_verification.allow_login_unverified', '0');
        $uri = 'https://app.example.com/cb';
        $made = \OAuthClientManager::registerClient(null, 'Web', 'public', [$uri], ['openid'], ['isFirstParty' => true]);
        $query = ['response_type' => 'code', 'client_id' => $made['clientIdentifier'], 'redirect_uri' => $uri,
            'scope' => 'openid', 'state' => 's&1', 'code_challenge' => str_repeat('a', 43), 'code_challenge_method' => 'S256'];
        $request = '/oauth/authorize-idp?' . http_build_query($query);
        $user = $this->user(['emailVerified' => 0]);
        $this->login((int) $user['userID']);

        $expected = '/verify-required?redirect=' . urlencode($request);
        $this->assertSame($expected, $this->http('GET', $request)['location']);

        // Pressing a button instead of opening the address is no way round
        $pressed = $this->post('/oauth/authorize-idp', $query + ['decision' => 'approve'])['location'];
        parse_str((string) parse_url($pressed, PHP_URL_QUERY), $carried);
        $this->assertStringStartsWith('/verify-required?', $pressed);
        parse_str((string) parse_url($carried['redirect'], PHP_URL_QUERY), $again);
        $this->assertSame($query, array_merge($query, $again));

        $this->sql("UPDATE tblUsers SET emailVerified = 1 WHERE userID = ?", [$user['userID']]);
        $this->assertStringStartsWith("{$uri}?code=", $this->http('GET', $request)['location']);
    }

    public function testPasswordSignInTakesTheAddressToTheConfirmPage(): void
    {
        $this->setting('security.form_protection.enabled', '0');
        $this->setting('security.captcha.provider', 'none');
        $this->setting('email_verification.allow_login_unverified', '0');
        $user = $this->user(['emailVerified' => 0]);

        $answer = $this->post('/login?redirect=' . urlencode(self::APP),
            ['identifier' => $user['email'], 'password' => self::PASSWORD]);
        $this->assertSame('/verify-required?just_logged_in=1&redirect=' . urlencode(self::APP), $answer['location']);
    }

    public function testSendingTheConfirmationAgainKeepsTheAddress(): void
    {
        $this->sql("INSERT IGNORE INTO tblEmailTemplates (templateKey, templateName, subject, bodyHTML, bodyText, isActive)
            VALUES ('email_verification', 'Email Verification', 'Confirm', '<a href=\"{{verificationUrl}}\">Confirm</a>', '{{verificationUrl}}', 1)");
        $user = $this->user(['emailVerified' => 0]);
        $this->login((int) $user['userID']);
        $path = '/resend-verification?redirect=' . urlencode(self::APP);
        $this->assertStringContainsString('action="' . $path . '"', $this->http('GET', $path)['body']);

        $page = $this->post($path, [])['body'];
        $mail = (string) $this->value("SELECT bodyText FROM tblEmailQueue WHERE recipientEmail = ?
            ORDER BY emailID DESC LIMIT 1", [$user['email']]);
        $this->assertStringContainsString('redirect=' . urlencode(self::APP), $mail);
        // The button goes back to the app, so it does not claim to be the dashboard
        $this->assertStringContainsString('Continue', $page);
        $this->assertStringNotContainsString('Go to Dashboard', $page);
    }

    public function testOddCallbackParametersGetTheUsualError(): void
    {
        foreach (['state=returnTo&code=x', 'state=token&code=x', 'state=provider&code=x', 'state[]=a&code=x', 'state=a&code[]=x'] as $i => $query) {
            $this->http('GET', '/oauth/authorize?provider=google&purpose=signin&redirect=' . urlencode(self::APP), browser: "o{$i}");
            $answer = $this->http('GET', "/oauth/callback?{$query}", browser: "o{$i}");
            $this->assertSame(302, $answer['status'], $query);
            $this->assertStringStartsWith('/login?oauth_error=', $answer['location'], $query);
        }
    }
}
