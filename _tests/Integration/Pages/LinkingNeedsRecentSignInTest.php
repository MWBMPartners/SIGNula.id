<?php
/**
 * 🧪 Connecting a sign-in provider needs a sign-in from the last few minutes.
 *
 * @package SIGNula\Tests\Integration\Pages
 */

namespace SIGNula\Tests\Integration\Pages;

require_once __DIR__ . '/PageTestCase.php';

class LinkingNeedsRecentSignInTest extends PageTestCase
{
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::allowFakeProvider();
        file_put_contents(self::$web . '/private_html/auth/providers/FakeidpOAuth.php', <<<'PHP'
<?php
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'OAuth.php';
class FakeidpOAuth extends OAuth
{
    public function __construct() { $this->providerName = 'fakeidp'; }
    public function getDisplayName(): string { return 'Fake IdP'; }
    public function exchangeCodeForToken(string $code): array { return ['access_token' => $code, 'expires_in' => 3600]; }
    public function getUserInfo(string $accessToken): array {
        return ['provider_id' => $accessToken, 'email' => 'x@example.com', 'email_verified' => true,
            'name' => 'Fake Person', 'first_name' => 'Fake', 'last_name' => 'Person'];
    }
    protected function normalizeUserData(array $rawData): array { return $rawData; }
}
PHP);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->switchOnProvider('fakeidp');
    }

    private function memberSignedIn(int $minutesAgo): int
    {
        $userID = (int) $this->user()['userID'];
        $this->login($userID);
        $this->sql('UPDATE tblUserSessions SET createdAt = NOW() - INTERVAL ? MINUTE WHERE userID = ?',
            [$minutesAgo, $userID]);
        return $userID;
    }

    /** Comes back from the provider, as after "Connect"; true if it was connected */
    private function comeBack(int $userID, ?int $startedBy): bool
    {
        $this->http('GET', '/__oauth_state?p=fakeidp' . ($startedBy ? "&linkUser={$startedBy}" : ''));
        $this->http('GET', "/oauth/callback?state=st&code=f-{$userID}");

        return (bool) $this->value(
            "SELECT COUNT(*) FROM tblOAuthAccounts WHERE userID = ? AND provider = 'fakeidp'", [$userID]);
    }

    public function testASwitchedOffProviderCannotBeStartedAndHasNoButton(): void
    {
        $addresses = ['google' => 'accounts.google.com', 'microsoft' => 'login.microsoftonline.com',
            'facebook' => 'facebook.com', 'apple' => 'appleid.apple.com'];
        foreach ($addresses as $provider => $host) {
            $this->switchOnProvider($provider);
        }
        foreach (['team_id', 'key_id', 'private_key'] as $name) {
            $this->setting("oauth.apple.{$name}", 'x');
        }
        foreach ($addresses as $provider => $host) {
            $start = "/oauth/authorize?provider={$provider}&purpose=signin";
            $this->assertStringContainsString($host, (string) $this->http('GET', $start)['location'], "{$provider} on");
            $this->assertStringContainsString($start, html_entity_decode($this->http('GET', '/login')['body']));

            $this->setting("oauth.{$provider}.enabled", '0');
            $this->assertStringStartsWith('/login', (string) $this->http('GET', $start)['location'], "{$provider} off");
            $this->assertStringNotContainsString("provider={$provider}&", $this->http('GET', '/login')['body']);
            $listed = json_decode($this->http('GET', '/api/v1/oauth/providers')['body'], true);
            $listed = array_column($listed['data']['providers'] ?? [], 'enabled', 'provider');
            $this->assertFalse($listed[$provider] ?? null, "{$provider} listed as on");
        }
    }

    public function testNothingComesBackFromASwitchedOffProvider(): void
    {
        foreach (['enabled' => '0', 'client_secret' => ''] as $name => $value) {
            $this->switchOnProvider('fakeidp');
            $this->setting("oauth.fakeidp.{$name}", $value);

            // Connecting
            $userID = $this->memberSignedIn(1);
            $this->assertFalse($this->comeBack($userID, $userID), "connected with {$name} = '{$value}'");

            // Signing in with an account connected earlier
            $member = (int) $this->user()['userID'];
            $this->insertRecord('tblOAuthAccounts',
                ['userID' => $member, 'provider' => 'fakeidp', 'providerUserID' => "f-{$member}"]);
            $this->http('GET', '/__oauth_state?p=fakeidp', browser: $name);
            $this->http('GET', "/oauth/callback?state=st&code=f-{$member}", browser: $name);
            $this->assertFalse($this->signedIn($name), "signed in with {$name} = '{$value}'");
        }
    }

    public function testStartingFromAnOldSignInAsksToSignInAgain(): void
    {
        $this->setting('oauth.google.client_id', 'id');
        $this->setting('oauth.google.client_secret', 'secret');
        $this->setting('oauth.google.enabled', '1');
        $this->memberSignedIn(30);

        $reply = $this->http('GET', '/oauth/authorize?provider=google&purpose=signin');

        $this->assertStringStartsWith('/login?reauth=1&redirect=', (string) $reply['location']);
        $this->assertArrayNotHasKey('oauth_state', $this->session());
        $page = $this->http('GET', $reply['location']);
        $this->assertStringContainsString('sign in again', $page['body']);
    }

    public function testARecentSignInGoesToTheProvider(): void
    {
        $this->setting('oauth.google.client_id', 'id');
        $this->setting('oauth.google.client_secret', 'secret');
        $this->setting('oauth.google.enabled', '1');
        $userID = $this->memberSignedIn(1);

        $reply = $this->http('GET', '/oauth/authorize?provider=google&purpose=signin');

        $this->assertStringStartsWith('https://accounts.google.com/', (string) $reply['location']);
        $this->assertSame($userID, $this->session()['oauth_state']['linkUser']);
    }

    public function testTheAccountPageSaysWhatHappenedAndItsButtonsWork(): void
    {
        $this->setting('oauth.google.client_id', 'id');
        $this->setting('oauth.google.client_secret', 'secret');
        $this->setting('oauth.google.enabled', '1');
        $userID = $this->memberSignedIn(1);
        $this->http('GET', '/__oauth_state?p=fakeidp');
        $back = $this->http('GET', "/oauth/callback?state=st&code=f-{$userID}")['location'];

        $page = $this->http('GET', $back)['body'];
        $this->assertStringContainsString('Nothing was connected', $page);
        $this->assertStringNotContainsString('Nothing was connected', $this->http('GET', $back)['body'], 'once');

        preg_match('#href="(/oauth/authorize\?provider=google[^"]*)"#', $page, $button);
        $reply = $this->http('GET', html_entity_decode($button[1] ?? '/missing'));
        $this->assertStringStartsWith('https://accounts.google.com/', (string) $reply['location']);
    }

    public function testNoButtonForAProviderThatIsOffOrNotSetUp(): void
    {
        $set = function (string $provider, string $id, string $secret, string $enabled): void {
            $this->setting("oauth.{$provider}.client_id", $id);
            $this->setting("oauth.{$provider}.client_secret", $secret);
            $this->setting("oauth.{$provider}.enabled", $enabled);
        };
        $set('google', 'id', 'secret', '0');  // switched off
        $set('microsoft', '', '', '1');       // not set up
        $set('apple', 'id', 'secret', '1');   // still missing its signing key
        $set('facebook', 'id', 'secret', '1');
        $set('linkedin', 'id', 'secret', '1'); // not a sign-in provider here
        foreach (['team_id', 'key_id', 'private_key'] as $name) {
            $this->setting("oauth.apple.{$name}", '');
        }
        $this->memberSignedIn(1);

        foreach (['/account', '/settings/connected-accounts'] as $address) {
            preg_match_all('#href="/oauth/authorize\?provider=(\w+)#', $this->http('GET', $address)['body'], $buttons);
            $this->assertSame(['facebook'], $buttons[1], $address);
        }
    }

    public function testSigningInAgainAsksTheProviderForARealSignIn(): void
    {
        foreach (['google' => 'prompt=select_account+consent', 'microsoft' => 'prompt=login'] as $provider => $ask) {
            foreach (['client_id' => 'id', 'client_secret' => 'secret', 'enabled' => '1'] as $name => $value) {
                $this->setting("oauth.{$provider}.{$name}", $value);
            }
            $reply = $this->http('GET', "/oauth/authorize?provider={$provider}&purpose=signin&reauth=1&redirect="
                . urlencode('/oauth/authorize-idp?client_id=x'));

            $this->assertStringContainsString($ask, (string) $reply['location'], $provider);
        }
    }

    public function testTheCallbackConnectsOnlyWhatWasStartedThatWay(): void
    {
        $userID = $this->memberSignedIn(1);

        $this->assertFalse($this->comeBack($userID, null), 'started while signed out');
        $this->assertFalse($this->comeBack($userID, $userID + 1), 'started by another account');
        $this->assertTrue($this->comeBack($userID, $userID));
    }
}
