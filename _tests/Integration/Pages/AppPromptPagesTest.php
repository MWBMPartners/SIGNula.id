<?php
/**
 * 🧪 prompt=none, prompt=login and max_age at the authorisation address.
 *
 * @package SIGNula\Tests\Integration\Pages
 */

namespace SIGNula\Tests\Integration\Pages;

require_once __DIR__ . '/PageTestCase.php';

requireSource('private_html/auth/OAuthClientManager.php');
requireSource('private_html/auth/OAuthAuthorizeService.php');

class AppPromptPagesTest extends PageTestCase
{
    private const BACK = 'https://app.example.com/cb';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setting('oidc.enabled', '1');
    }

    /** The authorisation address for a new app */
    private function app(bool $ours, array $extra = [], string $uri = self::BACK): string
    {
        $made = \OAuthClientManager::registerClient(null, 'Prompt test', 'public', [$uri], ['openid'],
            ['isFirstParty' => $ours]);
        $this->assertIsArray($made);

        return '/oauth/authorize-idp?' . http_build_query([
            'response_type' => 'code', 'client_id' => $made['clientIdentifier'], 'redirect_uri' => $uri,
            'scope' => 'openid', 'state' => 's1', 'code_challenge' => str_repeat('a', 43),
            'code_challenge_method' => 'S256',
        ] + $extra);
    }

    private function answer(string $url): string
    {
        $location = $this->http('GET', $url)['location'];
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        return isset($query['code']) ? 'code' : (string) ($query['error'] ?? strtok($location, '?'));
    }

    private function signedInUser(): int
    {
        $userID = (int) $this->user()['userID'];
        $this->login($userID);
        return $userID;
    }

    private function signedInSecondsAgo(int $userID, int $seconds): void
    {
        $this->sql("UPDATE tblUserSessions SET createdAt = DATE_SUB(NOW(), INTERVAL ? SECOND) WHERE userID = ?",
            [$seconds, $userID]);
    }

    public function testASilentRequestNeverGetsAPage(): void
    {
        $none = ['prompt' => 'none'];
        $this->assertSame('login_required', $this->answer($this->app(true, $none)));
        $this->assertSame('login_required', $this->answer($this->app(false, $none)));

        $this->signedInUser();
        $this->assertSame('code', $this->answer($this->app(true, $none)));
        $this->assertSame('consent_required', $this->answer($this->app(false, $none)));
        // A phone app is never signed in without a press
        $this->assertSame('interaction_required', $this->answer($this->app(true, $none, 'com.example.app:/cb')));

        $this->assertSame('invalid_request', $this->answer($this->app(true, ['prompt' => 'none login'])));
        $this->assertSame('invalid_request', $this->answer($this->app(true, ['max_age' => '-1'])));
    }

    public function testPromptLoginAsksASignedInPersonToSignInAgain(): void
    {
        $userID = $this->signedInUser();
        $url = $this->app(true, ['prompt' => 'login']);

        $ask = $this->http('GET', $url)['location'];
        $this->assertStringStartsWith('/login?reauth=1&redirect=', $ask);
        // The sign-in page is shown although they are signed in
        $form = $this->http('GET', $ask);
        $this->assertSame([200, ''], [$form['status'], $form['location']]);
        $this->assertStringContainsString('reauth=1" id="loginForm"', $form['body']);
        // Going back without signing in asks again
        $this->assertSame('/login', $this->answer($url));

        $this->login($userID);
        $this->assertSame('code', $this->answer($url), 'no loop after signing in');
        $this->assertSame('/login', $this->answer($url), 'the next request asks again');
        $this->assertSame(1, (int) $this->value("SELECT COUNT(*) FROM tblUserSessions WHERE userID = ?", [$userID]),
            'the same person keeps one session');
    }

    public function testMaxAge(): void
    {
        $userID = $this->signedInUser();
        $this->signedInSecondsAgo($userID, 1000);

        $this->assertSame('code', $this->answer($this->app(true, ['max_age' => '3600'])));
        $this->assertSame('login_required', $this->answer($this->app(true, ['max_age' => '600', 'prompt' => 'none'])));

        $url = $this->app(true, ['max_age' => '600']);
        $this->assertSame('/login', $this->answer($url));
        $this->login($userID);
        $this->assertSame('code', $this->answer($url));

        $zero = $this->app(true, ['max_age' => '0']);
        $this->assertSame('/login', $this->answer($zero));
        $this->login($userID);
        $this->assertSame('code', $this->answer($zero));
    }

    public function testSignedOutThenSignedInIsNotAskedTwice(): void
    {
        $url = $this->app(true, ['prompt' => 'login']);
        $this->assertStringStartsWith('/login?redirect=', $this->http('GET', $url)['location']);
        $this->signedInUser();
        $this->assertSame('code', $this->answer($url));
    }

    public function testAPressOnTheConsentPageIsHeldToItToo(): void
    {
        $this->signedInUser();
        $url = $this->app(false);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $fields);

        $done = $this->post('/oauth/authorize-idp', $fields + ['prompt' => 'login', 'decision' => 'approve']);
        $this->assertStringStartsWith('/login?reauth=1&redirect=', $done['location']);
    }

    public function testSomebodyElseSigningInEndsTheFirstSession(): void
    {
        $first = $this->signedInUser();
        $url = $this->app(true, ['prompt' => 'login']);
        $this->assertSame('/login', $this->answer($url));

        $second = $this->signedInUser();
        $this->assertSame('code', $this->answer($url));
        $this->assertSame(0, (int) $this->value(
            "SELECT COUNT(*) FROM tblUserSessions WHERE userID = ? AND isActive = TRUE", [$first]));
        $this->assertSame($second, (int) $this->value(
            "SELECT userID FROM tblOAuthAuthCodes ORDER BY codeID DESC LIMIT 1"));
    }
}
