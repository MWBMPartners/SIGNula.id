<?php
/**
 * 🧪 With "confirm your e-mail first" on, an unconfirmed account is given
 * nothing: no page behind sign-in, no API answer, no token, no authorisation
 * code, no user details and no SAML success response (#181).
 *
 * Every check is made over real HTTP, and each is also made with the account
 * confirmed, so a refusal for some other reason cannot pass as this rule.
 *
 * @package SIGNula\Tests\Integration\Pages
 */

namespace SIGNula\Tests\Integration\Pages;

require_once __DIR__ . '/PageTestCase.php';

class EmailConfirmFirstTest extends PageTestCase
{
    private const CALLBACK = 'https://rp.example.test/cb';
    private const VERIFIER = 'verifier-0123456789-0123456789-0123456789-abc';

    /** @var array<string,string> */
    private static array $app = [];

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        // Stands in for the admin screens, in the served copy only
        file_put_contents(self::$web . '/public_html/zz-setup.php', <<<'PHP'
<?php
require_once dirname(__DIR__) . '/_config/config.php';
try { KeyManager::getActiveKey(); } catch (RuntimeException $e) { KeyManager::generateKey(true); }
try { SamlKeyManager::getActiveKey(); } catch (Throwable $e) { SamlKeyManager::generateKey(true); }
$run = bin2hex(random_bytes(4));
$client = OAuthClientManager::registerClient(null, "Confirm first {$run}", 'confidential', [$_GET['cb']],
    ['openid', 'email', 'offline_access'], ['isFirstParty' => true]);
$sp = SamlServiceProviderManager::registerServiceProvider(null, "https://{$run}.example.test/meta", "SP {$run}",
    ["https://{$run}.example.test/acs"], ['isFirstParty' => true, 'attributeMap' => ['email' => 'email']]);
SamlServiceProviderManager::activate($sp['spID']);
echo json_encode(['id' => $client['clientIdentifier'], 'secret' => $client['clientSecret'],
    'entity' => "https://{$run}.example.test/meta"]);
PHP);
    }

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['saml.enabled' => '1', 'oidc.enabled' => '1', 'api.password_login.enabled' => '1', 'oidc.issuer' => self::$base,
                  'jwt.issuer' => self::$base, 'email_verification.required' => '1'] as $key => $value) {
            $this->setting($key, $value);
        }
        $this->rule(true);
        self::$app = json_decode($this->http('GET', '/zz-setup?cb=' . urlencode(self::CALLBACK), browser: 'admin')['body'], true);
        $this->assertNotEmpty(self::$app['id'] ?? null);
    }

    // ------------------------------------------------------------------ helpers

    private function rule(bool $on): void
    {
        $this->setting('email_verification.allow_login_unverified', $on ? '0' : '1');
    }

    private function unconfirmed(): array
    {
        return $this->user(['emailVerified' => 0, 'accountStatus' => 'active']);
    }

    private function confirm(int $userID, int $confirmed = 1): void
    {
        $this->sql("UPDATE tblUsers SET emailVerified = ? WHERE userID = ?", [$confirmed, $userID]);
        $this->sql("DELETE FROM tblRateLimits");
    }

    private function authorize(string $browser = 'one'): array
    {
        return $this->http('GET', '/oauth/authorize-idp?' . http_build_query([
            'response_type' => 'code', 'client_id' => self::$app['id'], 'redirect_uri' => self::CALLBACK,
            'scope' => 'openid email offline_access', 'state' => 's', 'code_challenge_method' => 'S256',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', self::VERIFIER, true)), '+/', '-_'), '='),
        ]), browser: $browser);
    }

    /** A code, from the consent screen or the "Continue" redirect */
    private function code(): string
    {
        $reply = $this->authorize();
        parse_str((string) parse_url($reply['location'], PHP_URL_QUERY), $sent);
        $this->assertArrayHasKey('code', $sent, $reply['location'] . $reply['body']);
        return $sent['code'];
    }

    private function token(array $fields): array
    {
        $this->sql("DELETE FROM tblRateLimits");
        $reply = $this->http('POST', '/oauth/token',
            $fields + ['client_id' => self::$app['id'], 'client_secret' => self::$app['secret']], browser: 'app');
        return [$reply['status'], json_decode($reply['body'], true)];
    }

    private function redeem(string $code): array
    {
        return $this->token(['grant_type' => 'authorization_code', 'code' => $code,
            'redirect_uri' => self::CALLBACK, 'code_verifier' => self::VERIFIER]);
    }

    private function userinfo(string $access): int
    {
        return $this->http('GET', '/oauth/userinfo', headers: ["Authorization: Bearer {$access}"], browser: 'app')['status'];
    }

    private function json(string $method, string $path, array $data = [], array $headers = [], string $browser = 'app'): array
    {
        $this->sql("DELETE FROM tblRateLimits");
        $reply = $this->http($method, "/api/v1{$path}", $data === [] ? null : json_encode($data),
            array_merge(['Content-Type: application/json'], $headers), $browser);
        $reply['json'] = json_decode($reply['body'], true);
        return $reply;
    }

    /** Send an AuthnRequest and follow to what the person is shown */
    private function saml(bool $passive = false, string $browser = 'one'): array
    {
        $this->sql("DELETE FROM tblRateLimits");
        $xml = sprintf('<samlp:AuthnRequest xmlns:samlp="urn:oasis:names:tc:SAML:2.0:protocol" '
            . 'xmlns:saml="urn:oasis:names:tc:SAML:2.0:assertion" ID="_%s" Version="2.0" IssueInstant="%s"%s>'
            . '<saml:Issuer>%s</saml:Issuer></samlp:AuthnRequest>', bin2hex(random_bytes(16)),
            gmdate('Y-m-d\TH:i:s\Z'), $passive ? ' IsPassive="true"' : '', self::$app['entity']);
        $reply = $this->http('GET', '/saml/sso?SAMLRequest=' . urlencode(base64_encode(gzdeflate($xml))), browser: $browser);
        while (str_starts_with($reply['location'], '/saml/sso?resume=')) {
            $reply = $this->http('GET', $reply['location'], browser: $browser);
        }
        return $reply;
    }

    private static function samlAnswer(array $reply): string
    {
        preg_match('/name="SAMLResponse" value="([^"]+)"/', $reply['body'], $m);
        return isset($m[1]) ? (string) base64_decode(html_entity_decode($m[1])) : '';
    }

    private function assertAsksToConfirm(array $reply, string $what): void
    {
        $this->assertStringStartsWith('/verify-required', $reply['location'], "{$what}: {$reply['status']}");
    }

    // ------------------------------------------------------------------- pages

    /** @return array<string, array{string}> */
    public static function signedInPages(): array
    {
        return [
            'dashboard' => ['/dashboard'], 'account' => ['/account'], 'privacy' => ['/settings/privacy'],
            'connected apps' => ['/settings/connected-apps'], 'partner apps' => ['/partners/admin/oauth-clients'],
            'MFA set-up' => ['/mfa/setup'], 'checkout' => ['/checkout'], 'already signed in: login' => ['/login'],
            'already signed in: register' => ['/register'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('signedInPages')]
    public function testAPageSendsAnUnconfirmedAccountToConfirm(string $page): void
    {
        $user = $this->unconfirmed();
        $this->login($user['userID']);

        $this->assertAsksToConfirm($this->http('GET', $page), $page);
    }

    public function testAjaxAddressesAndAdminPagesRefuseAnUnconfirmedAccount(): void
    {
        $user = $this->unconfirmed();
        $this->sql("UPDATE tblUsers SET isSuperAdmin = 1 WHERE userID = ?", [$user['userID']]);
        $this->login($user['userID']);
        // a new passkey, a notification, an admin AJAX address, an admin page
        $ask = fn (): array => [
            $this->post('/api/webauthn/register-options', [])['status'],
            $this->post('/api/notification-actions', ['action' => 'mark_all_read'])['status'],
            $this->http('GET', '/admin/api/user-actions?action=list')['status'],
            $this->http('GET', '/admin')['status'],
        ];

        [$passkey, $notification, $adminApi, $adminPage] = $ask();
        $this->assertSame([403, 403], [$passkey, $notification]);
        $this->assertNotSame(200, $adminApi);
        $this->assertNotSame(200, $adminPage);

        $this->confirm($user['userID']);
        $this->assertNotContains(403, array_slice($ask(), 0, 2));
        $this->assertSame(200, $this->http('GET', '/admin')['status']);
    }

    public function testNothingChangesWithTheRuleOffOrTheAddressConfirmed(): void
    {
        $user = $this->unconfirmed();
        $this->login($user['userID']);

        $this->rule(false);
        $this->assertSame(200, $this->http('GET', '/dashboard')['status']);
        $this->rule(true);
        $this->confirm($user['userID']);
        $this->assertSame(200, $this->http('GET', '/dashboard')['status']);
    }

    // --------------------------------------------------------------------- API

    public function testTheApiRefusesAnUnconfirmedSessionButLetsItSignOut(): void
    {
        $user = $this->unconfirmed();
        $this->login($user['userID']);

        $this->assertSame(403, $this->api('GET', '/user/profile')['status']);
        $this->assertSame(403, $this->api('POST', '/auth/token', ['scope' => 'user:read'])['status'], 'token from a session');
        $this->assertSame(0, (int) $this->value("SELECT COUNT(*) FROM tblRefreshTokens WHERE userID = ?", [$user['userID']]));
        $this->assertSame(200, $this->api('POST', '/auth/logout')['status']);
    }

    public function testNoTokenOrSessionTokenForAPassword(): void
    {
        $user = $this->unconfirmed();
        $sign = ['email' => $user['email'], 'password' => self::PASSWORD];

        foreach (['/auth/token' => 'a', '/auth/login' => 'b'] as $path => $browser) {
            $reply = $this->json('POST', $path, $sign, browser: $browser);
            $this->assertSame(403, $reply['status'], "{$path} {$reply['body']}");
            $this->assertStringNotContainsString('session_token', $reply['body']);
            $this->assertStringNotContainsString('access_token', $reply['body']);
        }
        // the API login's own session is ended again
        $this->assertSame(401, $this->json('GET', '/user/profile', browser: 'b')['status']);

        $this->confirm($user['userID']);
        $this->assertSame(200, $this->json('POST', '/auth/token', $sign, browser: 'c')['status']);
        $this->assertSame(200, $this->json('POST', '/auth/login', $sign, browser: 'd')['status']);
    }

    public function testNoSessionTokenWithASecondFactor(): void
    {
        $user = $this->unconfirmed();
        $this->enrolTotp($user['userID']);
        $reply = $this->json('POST', '/auth/login', ['email' => $user['email'], 'password' => self::PASSWORD]);

        $this->assertSame(403, $reply['status'], $reply['body']);
        $this->assertStringNotContainsString('mfa_token', $reply['body']);
    }

    public function testBearerAndRefreshTokensStopWorking(): void
    {
        $user = $this->user();
        $first = $this->json('POST', '/auth/token', ['email' => $user['email'], 'password' => self::PASSWORD]);
        $this->assertSame(200, $first['status'], $first['body']);
        $pair = $first['json']['data'];
        $bearer = ["Authorization: Bearer {$pair['access_token']}"];
        $profile = fn (): int => $this->json('GET', '/user/profile', headers: $bearer, browser: 'bearer')['status'];
        $refresh = fn (): int => $this->json('POST', '/auth/refresh',
            ['refresh_token' => $pair['refresh_token']], browser: 'bearer')['status'];
        $this->assertSame(200, $profile());

        $this->confirm($user['userID'], 0); // as after a change of address
        $this->assertSame(403, $profile());
        $this->assertSame(401, $refresh());

        $this->confirm($user['userID']);
        $this->assertSame(200, $refresh(), 'the refused refresh token was not spent');
    }

    // -------------------------------------------------------------------- OIDC

    public function testNoCodeTokenOrUserDetailsForApps(): void
    {
        $user = $this->unconfirmed();
        $this->login($user['userID']);
        $reply = $this->authorize();
        $this->assertAsksToConfirm($reply, 'authorize');

        $this->confirm($user['userID']);
        $pending = $this->code();
        [$status, $tokens] = $this->redeem($this->code());
        $this->assertSame(200, $status, json_encode($tokens));
        $this->assertSame(200, $this->userinfo($tokens['access_token']));
        $refresh = fn (): array => $this->token(['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token']]);

        $this->confirm($user['userID'], 0);
        $this->assertSame(401, $this->userinfo($tokens['access_token']));
        [$status, $body] = $refresh();
        $this->assertSame([400, 'invalid_grant'], [$status, $body['error'] ?? null]);
        [$status, $body] = $this->redeem($pending);
        $this->assertSame([400, 'invalid_grant'], [$status, $body['error'] ?? null], 'a code issued earlier');

        $this->confirm($user['userID']);
        $this->assertSame(200, $refresh()[0], 'the refused refresh token was not spent');
    }

    // -------------------------------------------------------------------- SAML

    public function testNoSamlSuccessResponse(): void
    {
        $user = $this->unconfirmed();
        $this->login($user['userID']);

        $reply = $this->saml();
        $this->assertAsksToConfirm($reply, 'SAML');
        $this->assertSame('', self::samlAnswer($reply));

        $passive = self::samlAnswer($this->saml(passive: true));
        $this->assertStringContainsString('status:NoPassive', $passive);
        $this->assertStringNotContainsString('status:Success', $passive);
        $this->assertStringNotContainsString('Assertion', $passive);

        // the way back after confirming answers the request that was waiting
        parse_str((string) parse_url($reply['location'], PHP_URL_QUERY), $query);
        $this->confirm($user['userID']);
        $this->assertStringContainsString('status:Success', self::samlAnswer($this->http('GET', $query['redirect'])));
    }

    public function testAConsentAnswerPostedByAnUnconfirmedAccountGetsNoAssertion(): void
    {
        $this->sql("UPDATE tblSAMLServiceProviders SET isFirstParty = 0, requireConsent = 1 WHERE entityID = ?",
            [self::$app['entity']]);
        $user = $this->user();
        $this->login($user['userID']);
        $screen = $this->saml();
        $this->assertStringContainsString('name="decision"', $screen['body']);
        preg_match('/name="resume" value="([^"]+)"/', $screen['body'], $resume);

        $this->confirm($user['userID'], 0);
        $reply = $this->post('/saml/sso', ['resume' => $resume[1], 'decision' => 'approve']);

        $this->assertAsksToConfirm($reply, 'consent');
        $this->assertSame('', self::samlAnswer($reply));
    }

    public function testSigningInDuringASamlRequestStillNeedsConfirmation(): void
    {
        $user = $this->unconfirmed();
        $reply = $this->saml();
        $this->assertStringStartsWith('/login?redirect=', $reply['location']);
        parse_str((string) parse_url($reply['location'], PHP_URL_QUERY), $query);

        $this->login($user['userID']); // any way of signing in ends in this session
        $this->assertAsksToConfirm($this->http('GET', $query['redirect']), 'SAML resume');
    }
}
