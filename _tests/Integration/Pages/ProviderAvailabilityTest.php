<?php
/**
 * 🧪 Which sign-in providers count as usable, and what may be removed.
 *
 * @package SIGNula\Tests\Integration\Pages
 */

namespace SIGNula\Tests\Integration\Pages;

require_once __DIR__ . '/PageTestCase.php';

class ProviderAvailabilityTest extends PageTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach (['google', 'microsoft', 'facebook', 'apple', 'oidc', 'lastpass'] as $provider) {
            foreach (['enabled', 'client_id', 'client_secret'] as $name) {
                $this->setting("oauth.{$provider}.{$name}", '');
            }
        }
    }

    private function buttons(string $page): array
    {
        preg_match_all('/authorize\?provider=([a-z]+)&/', html_entity_decode($this->http('GET', $page)['body']), $found);
        return $found[1];
    }

    /** A signed-in account with no password */
    private function memberWithoutPassword(string ...$linked): int
    {
        $userID = (int) $this->user([], '')['userID'];
        foreach ($linked as $provider) {
            $this->insertRecord('tblOAuthAccounts',
                ['userID' => $userID, 'provider' => $provider, 'providerUserID' => "{$provider}-{$userID}"]);
        }
        $this->login($userID);
        return $userID;
    }

    private function passkey(int $userID): int
    {
        return $this->insertRecord('tblWebAuthnCredentials', [
            'userID' => $userID, 'credentialPublicKeyID' => bin2hex(random_bytes(16)), 'credentialPublicKey' => 'x', 'authenticatorType' => 'platform',
        ]);
    }

    private function links(int $userID): int
    {
        return (int) $this->value('SELECT COUNT(*) FROM tblOAuthAccounts WHERE userID = ?', [$userID]);
    }

    public function testTheLastUsableProviderCannotBeUnlinked(): void
    {
        $this->switchOnProvider('google');
        $userID = $this->memberWithoutPassword('google', 'microsoft');
        $unlink = fn () => $this->post('/account', ['action' => 'unlink_oauth', 'provider' => 'google']);

        $unlink();
        $this->assertSame(2, $this->links($userID), 'the other provider is switched off');

        $this->switchOnProvider('microsoft');
        $unlink();
        $this->assertSame(1, $this->links($userID));
    }

    public function testTheLastUsablePasskeyCannotBeRemoved(): void
    {
        $userID = $this->memberWithoutPassword('microsoft'); // switched off
        $credentialID = $this->passkey($userID);
        $remove = fn () => $this->post('/settings/passkeys', ['action' => 'revoke', 'credentialID' => $credentialID]);
        $active = fn () => (int) $this->value(
            'SELECT isActive FROM tblWebAuthnCredentials WHERE credentialID = ?', [$credentialID]);

        $this->assertStringContainsString('before removing this PassKey', $remove()['body']);
        $this->assertSame(1, $active());

        $this->switchOnProvider('microsoft');
        $remove();
        $this->assertSame(0, $active());
    }

    public function testOpenIdConnectNeedsAnIssuerAndASwitch(): void
    {
        foreach (['oidc', 'lastpass'] as $provider) {
            $this->switchOnProvider($provider);
            $this->setting("oauth.{$provider}.issuer", '');
        }
        $this->assertSame([], $this->buttons('/login'));

        // Saved but never switched on: there is no installed switch row for oidc
        $this->sql("DELETE FROM tblSettings WHERE settingKey = 'oauth.oidc.enabled'");
        $this->setting('oauth.oidc.issuer', 'https://idp.example');
        $this->assertSame([], $this->buttons('/login'));

        $this->setting('oauth.oidc.enabled', '1');
        $this->assertSame(['oidc'], $this->buttons('/login'));
    }

    public function testTheSignUpPageShowsOnlyWhatIsOn(): void
    {
        $this->assertSame([], $this->buttons('/register'));
        $this->switchOnProvider('google');
        $this->assertSame(['google'], $this->buttons('/register'));
    }

    public function testAppleNeedsNoClientSecret(): void
    {
        $this->switchOnProvider('apple');
        $this->setting('oauth.apple.client_secret', '');
        foreach (['team_id', 'key_id', 'private_key'] as $name) {
            $this->setting("oauth.apple.{$name}", 'x');
        }

        $reply = $this->http('GET', '/oauth/authorize?provider=apple&purpose=signin');

        $this->assertStringStartsWith('https://appleid.apple.com/', (string) $reply['location']);
    }

    public function testFacebookValuesSavedUnderTheOlderNamesStillWork(): void
    {
        $this->setting('oauth.facebook.enabled', '1');
        $this->setting('oauth.facebook.app_id', 'older-id');
        $this->setting('oauth.facebook.app_secret', 'older-secret');

        $reply = $this->http('GET', '/oauth/authorize?provider=facebook&purpose=signin');

        $this->assertStringContainsString('client_id=older-id', (string) $reply['location']);
    }

    public function testTheSettingsPageSaysWhatIsUsableAndSavesTheNamesSignInReads(): void
    {
        $this->setting('oauth.google.client_id', 'id');
        $this->setting('oauth.google.client_secret', 'secret');
        $this->setting('oauth.google.enabled', '0');
        $this->login((int) $this->user(['isSuperAdmin' => 1])['userID']);

        $body = $this->http('GET', '/admin/settings/oauth.php')['body'];

        preg_match('/const providers = (\{.*\});/', $body, $found);
        $providers = json_decode($found[1] ?? '', true);
        $this->assertSame('off', $providers['google']['status'] ?? null);
        $this->assertStringContainsString('Switched off', $body);
        $this->assertSame(['client_id', 'client_secret'], array_slice($providers['facebook']['fields'], 0, 2));
    }
}
