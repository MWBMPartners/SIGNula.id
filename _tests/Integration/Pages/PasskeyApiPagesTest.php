<?php
/**
 * 🧪 The passkey sign-in addresses over HTTP.
 *
 * @package SIGNula\Tests\Integration\Pages
 */

namespace SIGNula\Tests\Integration\Pages;

require_once __DIR__ . '/PageTestCase.php';

requireSource('private_html/auth/OAuthClientManager.php');

class PasskeyApiPagesTest extends PageTestCase
{
    private function json(string $path, mixed $body): array
    {
        $reply = $this->http('POST', $path, (string) json_encode($body), ['Content-Type: application/json']);
        return [$reply['status'], json_decode($reply['body'], true) ?? []];
    }

    private static function b64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /** An account with a passkey; returns [userID, e-mail, credential id, private key] */
    private function userWithPasskey(): array
    {
        $user = $this->user();
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $id = self::b64url(random_bytes(32));
        $this->insertRecord('tblWebAuthnCredentials', [
            'userID' => (int) $user['userID'], 'credentialPublicKeyID' => $id,
            'credentialPublicKey' => openssl_pkey_get_details($key)['key'],
        ]);
        return [(int) $user['userID'], $user['email'], $id, $key];
    }

    public function testTheAnswerDoesNotDependOnTheAddressAsked(): void
    {
        [, $email] = $this->userWithPasskey();

        $answers = [];
        foreach ([['email' => $email], ['email' => 'nobody@example.com'], (object) []] as $body) {
            [$status, $data] = $this->json('/api/webauthn/auth-options', $body);
            $this->assertSame(200, $status);
            unset($data['options']['challenge']);
            $answers[] = $data;
        }
        $this->assertSame([], $answers[0]['options']['allowCredentials']);
        $this->assertSame($answers[0], $answers[1]);
        $this->assertSame($answers[0], $answers[2]);
    }

    private function useLocalSite(): void
    {
        $this->setting('site.url', 'https://signula.id');
        $this->setting('auth.webauthn.rp_id', 'signula.id');
    }

    /** What a browser writes back: the challenge bytes as base64url */
    private static function asBrowser(string $challenge): string
    {
        return self::b64url((string) base64_decode(strtr($challenge, '-_', '+/')));
    }

    /** A sign-in answer for $challenge, as the browser would send it */
    private function assertion(string $challenge, string $id, mixed $key, ?string $handle, int $flags = 0x05): array
    {
        $client = (string) json_encode(['type' => 'webauthn.get', 'challenge' => self::asBrowser($challenge),
            'origin' => 'https://signula.id']);
        $authData = hash('sha256', 'signula.id', true) . chr($flags) . pack('N', 1);
        openssl_sign($authData . hash('sha256', $client, true), $signature, $key, OPENSSL_ALGO_SHA256);

        return ['id' => $id, 'rawId' => $id, 'type' => 'public-key',
            'response' => ['clientDataJSON' => base64_encode($client),
                'authenticatorData' => base64_encode($authData), 'signature' => base64_encode($signature),
                'userHandle' => $handle === null ? null : base64_encode($handle)]];
    }

    private function challenge(string $browser = 'one'): string
    {
        $reply = $this->http('POST', '/api/webauthn/auth-options', '{}',
            ['Content-Type: application/json'], browser: $browser);

        return json_decode($reply['body'], true)['options']['challenge'];
    }

    public function testAPasskeySignsInWithoutAnAddress(): void
    {
        $this->useLocalSite();
        [$userID, , $id, $key] = $this->userWithPasskey();
        $credential = $this->assertion($this->challenge(), $id, $key, (string) $userID);

        [$status, $answer] = $this->json('/api/webauthn/auth-verify', ['credential' => $credential]);
        $this->assertSame([200, true], [$status, $answer['success'] ?? null], (string) json_encode($answer));
        $this->assertSame($userID, (int) ($this->session()['user_id'] ?? 0));
    }

    public function testAPasskeyCanBeRegisteredAndThenUsed(): void
    {
        $this->useLocalSite();
        $userID = (int) $this->user()['userID'];
        $this->login($userID);
        $options = json_decode($this->http('GET', '/api/webauthn/register-options')['body'], true)['options'];

        $this->assertSame(['required', true, 'required'], [$options['authenticatorSelection']['residentKey'],
            $options['authenticatorSelection']['requireResidentKey'],
            $options['authenticatorSelection']['userVerification']]);

        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $ec = openssl_pkey_get_details($key)['ec'];
        $raw = random_bytes(32);
        $text = static fn (string $b): string => strlen($b) < 24 ? chr(0x40 + strlen($b)) . $b : "\x58" . chr(strlen($b)) . $b;
        $cose = "\xa5\x01\x02\x03\x26\x20\x01\x21" . $text(str_pad($ec['x'], 32, "\0", STR_PAD_LEFT))
            . "\x22" . $text(str_pad($ec['y'], 32, "\0", STR_PAD_LEFT));
        $authData = hash('sha256', 'signula.id', true) . "\x45" . pack('N', 0) . str_repeat("\0", 16)
            . pack('n', 32) . $raw . $cose;
        $attestation = "\xa3\x63fmt\x64none\x67attStmt\xa0\x68authData\x59" . pack('n', strlen($authData)) . $authData;
        $client = (string) json_encode(['type' => 'webauthn.create',
            'challenge' => self::asBrowser($options['challenge']), 'origin' => 'https://signula.id']);

        $made = ['credential' => [
            'id' => self::b64url($raw), 'rawId' => base64_encode($raw), 'type' => 'public-key',
            'response' => ['clientDataJSON' => base64_encode($client),
                'attestationObject' => base64_encode($attestation)]]];
        // Another browser signed in to the same account did not ask for it
        $this->http('GET', "/__login?uid={$userID}", browser: 'two');
        $this->assertSame(400, $this->http('POST', '/api/webauthn/register-verify', (string) json_encode($made),
            ['Content-Type: application/json'], browser: 'two')['status']);

        [$status, $answer] = $this->json('/api/webauthn/register-verify', $made);
        $this->assertSame([200, true], [$status, $answer['success'] ?? null], (string) json_encode($answer));

        $credential = $this->assertion($this->challenge('two'), self::b64url($raw), $key, (string) $userID);
        $reply = $this->http('POST', '/api/webauthn/auth-verify', (string) json_encode(['credential' => $credential]),
            ['Content-Type: application/json'], browser: 'two');
        $this->assertSame(200, $reply['status'], $reply['body']);
        $this->assertSame($userID, (int) ($this->session('two')['user_id'] ?? 0));
    }

    public function testAPasskeyAnswersAnAppThatAsksForANewSignIn(): void
    {
        $this->useLocalSite();
        $this->setting('oidc.enabled', '1');
        [$userID, , $id, $key] = $this->userWithPasskey();
        $app = \OAuthClientManager::registerClient(null, 'Passkey test', 'public', ['https://app.example.com/cb'],
            ['openid'], ['isFirstParty' => true]);
        $url = '/oauth/authorize-idp?' . http_build_query(['response_type' => 'code',
            'client_id' => $app['clientIdentifier'], 'redirect_uri' => 'https://app.example.com/cb',
            'scope' => 'openid', 'state' => 's1', 'code_challenge' => str_repeat('a', 43),
            'code_challenge_method' => 'S256', 'prompt' => 'login']);
        $this->login($userID);
        $this->assertStringStartsWith('/login?reauth=1', (string) $this->http('GET', $url)['location']);
        sleep(1);

        [$status, $answer] = $this->json('/api/webauthn/auth-verify',
            ['credential' => $this->assertion($this->challenge(), $id, $key, (string) $userID), 'redirect' => $url]);
        $this->assertSame([200, $url], [$status, $answer['redirectUrl'] ?? null]);
        $this->assertStringContainsString('code=', (string) $this->http('GET', $url)['location']);
    }

    public function testTurnedOffNoPasskeyIsAddedOrUsed(): void
    {
        $this->useLocalSite();
        [$userID, , $id, $key] = $this->userWithPasskey();
        $this->sql("UPDATE tblUsers SET passwordHash = '' WHERE userID = ?", [$userID]);
        $this->insertRecord('tblOAuthAccounts', [
            'userID' => $userID, 'provider' => 'google', 'providerUserID' => "g-{$userID}",
        ]);
        $credential = $this->assertion($this->challenge(), $id, $key, (string) $userID); // asked while on
        $this->setting('auth.webauthn.enabled', '0');

        $this->assertSame(403, $this->json('/api/webauthn/auth-verify', ['credential' => $credential])[0]);
        $this->assertArrayNotHasKey('user_id', $this->session());
        $this->assertSame(403, $this->http('POST', '/api/webauthn/auth-options', '{}',
            ['Content-Type: application/json'])['status']);
        $login = $this->http('GET', '/login')['body'];
        $this->assertStringContainsString('Passkey sign-in is turned off', $login);
        $this->assertStringNotContainsString('href="/auth/passkey-login', $login);
        $this->assertStringContainsString('Passkeys are turned off',
            $this->http('GET', '/auth/passkey-login')['body']);

        $this->login($userID);
        $this->assertSame(403, $this->http('GET', '/api/webauthn/register-options')['status']);
        $this->assertSame(403, $this->http('POST', '/api/webauthn/register-verify', '{}',
            ['Content-Type: application/json'])['status']);
        $this->assertStringContainsString('Passkeys are turned off',
            $this->http('GET', '/auth/passkey-register')['body']);

        // A stored passkey is no way in now, so the provider must stay connected
        $this->http('POST', '/settings/connected-accounts', http_build_query(['action' => 'unlink_account',
            'provider' => 'google', 'providerUserID' => "g-{$userID}",
            'csrf_token' => $this->http('GET', '/__csrf')['body']]),
            ['Content-Type: application/x-www-form-urlencoded']);
        $this->assertSame(1, (int) $this->value('SELECT COUNT(*) FROM tblOAuthAccounts WHERE userID = ?', [$userID]));

        $page = $this->http('GET', '/settings/passkeys')['body'];
        $this->assertStringContainsString('Passkeys are turned off', $page);
        $this->assertStringNotContainsString('href="/auth/passkey-register"', $page);
        $this->http('POST', '/settings/passkeys', http_build_query(['action' => 'revoke',
            'credentialID' => $this->value('SELECT credentialID FROM tblWebAuthnCredentials WHERE userID = ?', [$userID]),
            'csrf_token' => $this->http('GET', '/__csrf')['body']]),
            ['Content-Type: application/x-www-form-urlencoded']);
        $this->assertSame(0, (int) $this->value(
            'SELECT isActive FROM tblWebAuthnCredentials WHERE userID = ?', [$userID]), 'can still be removed');
    }

    public function testAddingAPasskeyNeedsARecentSignIn(): void
    {
        $this->useLocalSite();
        $userID = (int) $this->user()['userID'];
        $this->login($userID);
        $this->sql('UPDATE tblUserSessions SET createdAt = NOW() - INTERVAL 30 MINUTE WHERE userID = ?', [$userID]);

        $this->assertSame(403, $this->http('GET', '/api/webauthn/register-options')['status']);
        $this->assertSame(403, $this->http('POST', '/api/webauthn/register-verify', '{}',
            ['Content-Type: application/json'])['status']);
        $this->assertStringStartsWith('/login?reauth=1',
            (string) $this->http('GET', '/auth/passkey-register')['location']);
    }

    public function testAnAnswerIsRefused(): void
    {
        $this->useLocalSite();
        [$userID, , $id, $key] = $this->userWithPasskey();

        $refused = [
            'for another browser' => $this->assertion($this->challenge('two'), $id, $key, (string) $userID),
            'without saying whose' => $this->assertion($this->challenge(), $id, $key, null),
            'for another account' => $this->assertion($this->challenge(), $id, $key, (string) ($userID + 1)),
            'without checking the person' => $this->assertion($this->challenge(), $id, $key, (string) $userID, 0x01),
        ];
        foreach ($refused as $why => $credential) {
            [$status] = $this->json('/api/webauthn/auth-verify', ['credential' => $credential]);
            $this->assertSame(401, $status, $why);
        }

        $once = $this->assertion($this->challenge(), $id, $key, (string) $userID);
        $this->setting('auth.webauthn.challenge_validity', '0');
        $late = $this->assertion($this->challenge(), $id, $key, (string) $userID);
        sleep(1);
        $this->assertSame(401, $this->json('/api/webauthn/auth-verify', ['credential' => $late])[0], 'too late');
        $this->assertSame(200, $this->json('/api/webauthn/auth-verify', ['credential' => $once])[0]);
        $this->assertSame(401, $this->json('/api/webauthn/auth-verify', ['credential' => $once])[0], 'used twice');
    }

    public function testAWrongShapeIsRefusedNotAServerError(): void
    {
        foreach ([['credential' => 'text'], ['credential' => ['id' => ['a'], 'rawId' => 'x', 'response' => []]],
            ['credential' => ['id' => 'x', 'rawId' => 'x', 'response' => ['clientDataJSON' => ['a']]]], 'text', 5] as $body) {
            $this->assertSame(400, $this->json('/api/webauthn/auth-verify', $body)[0], (string) json_encode($body));
        }
        foreach ([['email' => ['a@example.com']], 'text'] as $body) {
            $this->assertSame(200, $this->json('/api/webauthn/auth-options', $body)[0]);
        }
        $this->login((int) $this->user()['userID']);
        foreach ([['credential' => 'text'], ['credential' => ['id' => 'x', 'rawId' => 'x', 'response' => []],
            'deviceName' => ['a']]] as $body) {
            $this->assertSame(400, $this->json('/api/webauthn/register-verify', $body)[0]);
        }
    }
}
