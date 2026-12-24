<?php
/**
 * 🧪 Who is signed in to an app without pressing anything: a first-party
 * website, never a phone or desktop app.
 *
 * @package SIGNula\Tests\Integration\Pages
 */

namespace SIGNula\Tests\Integration\Pages;

require_once __DIR__ . '/PageTestCase.php';

requireSource('private_html/auth/OAuthClientManager.php');
requireSource('private_html/auth/OAuthAuthorizeService.php');

class AppConsentPagesTest extends PageTestCase
{
    /** A first-party app; returns the query of an authorisation request for it */
    private function app(string $redirectUri): array
    {
        $made = \OAuthClientManager::registerClient(null, 'My & App', 'public', [$redirectUri], ['openid'],
            ['isFirstParty' => true]);
        $this->assertIsArray($made);

        return [
            'response_type' => 'code', 'client_id' => $made['clientIdentifier'], 'redirect_uri' => $redirectUri,
            'scope' => 'openid', 'state' => 's1', 'code_challenge' => str_repeat('a', 43), 'code_challenge_method' => 'S256',
        ];
    }

    public function testAPhoneAppNeedsOneTapEvenWhenFirstParty(): void
    {
        $this->setting('oidc.enabled', '1');
        $user = $this->user(['displayName' => 'Ann Example']);
        $this->login((int) $user['userID']);

        foreach (['com.example.app:/cb', 'http://127.0.0.1:8100/cb', 'https://localhost/cb'] as $uri) {
            $query = $this->app($uri);
            $url = '/oauth/authorize-idp?' . http_build_query($query);
            // Twice: a consent already on record does not remove the tap either
            foreach ([1, 2] as $time) {
                $page = $this->http('GET', $url);
                $this->assertSame([200, ''], [$page['status'], $page['location']], $uri);
                $this->assertStringContainsString('Continue to My &amp; App as Ann Example?', $page['body']);
                $this->assertStringContainsString('Use a different account', $page['body']);

                $done = $this->post('/oauth/authorize-idp', $query + ['decision' => 'approve']);
                $this->assertStringStartsWith($uri . '?', $done['location']);
                $this->assertStringContainsString('code=', $done['location']);
            }
        }
    }

    public function testAnEmptyDisplayNameIsPassedOver(): void
    {
        $this->setting('oidc.enabled', '1');
        $user = $this->user(['displayName' => '']);
        $this->login((int) $user['userID']);
        $name = htmlspecialchars((string) $user['username'], ENT_QUOTES, 'UTF-8');

        $page = $this->http('GET', '/oauth/authorize-idp?' . http_build_query($this->app('com.example.app:/cb')));
        $this->assertStringContainsString("Continue to My &amp; App as {$name}?", $page['body']);
    }

    public function testAFirstPartyWebsiteStillSkipsIt(): void
    {
        $this->setting('oidc.enabled', '1');
        $this->login((int) $this->user()['userID']);
        $query = $this->app('https://app.example.com/cb');

        $answer = $this->http('GET', '/oauth/authorize-idp?' . http_build_query($query));
        $this->assertStringStartsWith('https://app.example.com/cb?code=', $answer['location']);
    }

    public function testWhichRedirectAddressesAreWebsites(): void
    {
        foreach (['https://app.example.com/cb', 'https://a.b.co.uk./cb', 'https://shop.xn--p1ai/cb'] as $uri) {
            $this->assertTrue(\OAuthAuthorizeService::returnsToWebsite($uri), $uri);
        }
        foreach (['com.example.app:/cb', 'http://localhost/cb', 'http://app.example.com/cb', 'https://localhost/cb',
            'https://LOCALHOST./cb', 'https://x.localhost/cb', 'https://127.0.0.1:9/cb', 'https://[::1]/cb',
            'https://[0:0:0:0:0:0:0:1]/cb', 'https://0.0.0.0/cb', 'not a url',
            // Numbers and other spellings a browser reads as an address
            'https://2130706433/cb', 'https://0x7f000001/cb', 'https://0177.0.0.1/cb', 'https://127.1/cb',
            'https://%31%32%37.0.0.1/cb', 'https://[::ffff:7f00:1]/cb', 'https://[2001:db8::1]/cb',
            'https://93.184.216.34/cb', 'https://app.example.0x1/cb', 'https://intranet/cb'] as $uri) {
            $this->assertFalse(\OAuthAuthorizeService::returnsToWebsite($uri), $uri);
        }
    }
}
