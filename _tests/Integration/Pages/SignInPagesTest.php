<?php
/**
 * 🧪 The social, passkey and emailed-link sign-in pages apply the same account
 * status and second-factor rules as the password page. Each is driven for
 * real, so a page that stops using the shared sign-in path fails here.
 *
 * @package SIGNula\Tests\Integration\Pages
 */

namespace SIGNula\Tests\Integration\Pages;

require_once __DIR__ . '/PageTestCase.php';

class SignInPagesTest extends PageTestCase
{
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::allowFakeProvider();
        // A stand-in provider, added to the served copy only: the "code" it is
        // given is "providerUserID|email"
        file_put_contents(self::$web . '/private_html/auth/providers/FakeidpOAuth.php', <<<'PHP'
<?php
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'OAuth.php';
class FakeidpOAuth extends OAuth
{
    public function __construct() { $this->providerName = 'fakeidp'; }
    public function getDisplayName(): string { return 'Fake IdP'; }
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
        $this->switchOnProvider('fakeidp');
    }

    // Each of these signs $user in by one route, as a fresh browser

    private function social(array $user): void
    {
        $this->insertRecord('tblOAuthAccounts', [
            'userID' => $user['userID'], 'provider' => 'fakeidp', 'providerUserID' => "f-{$user['userID']}",
        ]);
        $this->http('GET', '/__oauth_state?p=fakeidp');
        $this->http('GET', '/oauth/callback?state=st&code=' . urlencode("f-{$user['userID']}|{$user['email']}"));
    }

    private function emailedLink(array $user): void
    {
        $token = bin2hex(random_bytes(32));
        $this->insertRecord('tblPasswordlessTokens', [
            'userID' => $user['userID'], 'email' => $user['email'], 'token' => hash('sha256', $token),
            'tokenHash' => hash('sha256', $token), 'expiresAt' => date('Y-m-d H:i:s', time() + 600),
        ]);
        $this->http('GET', "/auth/passwordless-login?token={$token}");
    }

    private function passkey(array $user): void
    {
        $this->setting('site.url', self::$base);
        $this->setting('auth.webauthn.rp_id', 'localhost');

        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $id = 'cred' . bin2hex(random_bytes(8));
        $this->insertRecord('tblWebAuthnCredentials', [
            'userID' => $user['userID'], 'credentialPublicKeyID' => $id,
            'credentialPublicKey' => openssl_pkey_get_details($key)['key'], 'authenticatorType' => 'platform',
        ]);
        $options = json_decode($this->http('POST', '/api/webauthn/auth-options', '{}',
            ['Content-Type: application/json'])['body'], true);
        $challenge = $options['options']['challenge'];

        $client = json_encode(['type' => 'webauthn.get', 'challenge' => $challenge, 'origin' => self::$base]);
        $data = hash('sha256', 'localhost', true) . chr(0x05) . pack('N', 0);
        openssl_sign($data . hash('sha256', $client, true), $signature, $key, OPENSSL_ALGO_SHA256);

        $this->http('POST', '/api/webauthn/auth-verify', json_encode(['credential' => [
            'id' => $id, 'rawId' => $id, 'type' => 'public-key', 'response' => [
                'clientDataJSON' => base64_encode($client),
                'authenticatorData' => base64_encode($data),
                'signature' => base64_encode($signature),
                'userHandle' => base64_encode((string) $user['userID']),
            ],
        ]]), ['Content-Type: application/json']);
    }

    /** @return array<string, array{string}> */
    public static function routes(): array
    {
        return ['social' => ['social'], 'passkey' => ['passkey'], 'emailed link' => ['emailedLink']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('routes')]
    public function testAnOrdinaryAccountIsSignedIn(string $route): void
    {
        $this->{$route}($this->user());

        $this->assertTrue($this->signedIn());
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('routes')]
    public function testAnAccountWithMfaMustStillGiveASecondFactor(string $route): void
    {
        $user = $this->user();
        $this->enrolTotp($user['userID']);

        $this->{$route}($user);

        $this->assertFalse($this->signedIn());
        $this->assertSame(200, $this->http('GET', '/mfa/verify')['status'], 'not waiting for the code');
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('routes')]
    public function testASuspendedAccountIsRefused(string $route): void
    {
        $this->{$route}($this->user(['accountStatus' => 'suspended']));

        $this->assertFalse($this->signedIn());
    }
}
