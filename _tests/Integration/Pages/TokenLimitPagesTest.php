<?php
/**
 * 🧪 /oauth/token and /oauth/revoke limits: calls that do not identify a
 * client count against the caller's address only.
 *
 * @package SIGNula\Tests\Integration\Pages
 */

namespace SIGNula\Tests\Integration\Pages;

require_once __DIR__ . '/PageTestCase.php';

requireSource('private_html/auth/OAuthClientManager.php');
requireSource('private_html/auth/OAuthAuthorizeService.php');

class TokenLimitPagesTest extends PageTestCase
{
    private const FIRST  = '93.184.216.10';
    private const SECOND = '93.184.216.20';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setting('oidc.enabled', '1');
        // The test server is its own proxy, so a test can choose the address
        $this->setting('security.trusted_proxies', '127.0.0.1');
    }

    private function client(string $type): array
    {
        $made = \OAuthClientManager::registerClient(null, 'Limit test', $type,
            ['https://app.example.com/cb'], ['openid']);
        $this->assertIsArray($made);
        return $made;
    }

    private function call(string $path, string $from, array $fields): int
    {
        return $this->http('POST', $path, $fields, ["X-Forwarded-For: {$from}"])['status'];
    }

    private function refresh(string $from, array $client, ?string $secret): int
    {
        $fields = ['grant_type' => 'refresh_token', 'refresh_token' => 'none', 'client_id' => $client['clientIdentifier']];
        if ($secret !== null) {
            $fields['client_secret'] = $secret;
        }
        return $this->call('/oauth/token', $from, $fields);
    }

    public function testWrongSecretsFromOneAddressDoNotUseTheAppsAllowance(): void
    {
        $this->setting('oauth.rate_limit.token_per_ip', '5');
        $this->setting('oauth.rate_limit.token_per_client', '5');
        $app = $this->client('confidential');

        for ($i = 0; $i < 8; $i++) {
            $last = $this->refresh(self::FIRST, $app, 'wrong');
        }
        $this->assertSame(429, $last);
        // The app itself, elsewhere: identified, and the grant is what is refused
        $this->assertSame(400, $this->refresh(self::SECOND, $app, $app['clientSecret']));
    }

    public function testAPublicClientIsCountedPerAddress(): void
    {
        $this->setting('oauth.rate_limit.token_per_ip', '50');
        $this->setting('oauth.rate_limit.token_per_client', '3');
        $app = $this->client('public');

        for ($i = 0; $i < 5; $i++) {
            $last = $this->refresh(self::FIRST, $app, null);
        }
        $this->assertSame(429, $last);
        $this->assertSame(400, $this->refresh(self::SECOND, $app, null));
    }

    public function testAnAppCanRevokeAtEverySignOut(): void
    {
        $app = $this->client('confidential');
        $fields = ['token' => 'none', 'client_id' => $app['clientIdentifier'], 'client_secret' => $app['clientSecret']];

        for ($i = 0; $i < 100; $i++) {
            $this->assertSame(200, $this->call('/oauth/revoke', self::FIRST, $fields), "call {$i}");
        }
        for ($i = 0; $i < 20; $i++) {
            $this->call('/oauth/revoke', self::SECOND, ['token' => 'x', 'client_id' => $app['clientIdentifier'], 'client_secret' => 'wrong']);
        }
        $this->assertSame(200, $this->call('/oauth/revoke', self::FIRST, $fields));
    }
}
