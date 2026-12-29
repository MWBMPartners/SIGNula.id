<?php
/**
 * 🧪 The passkey sign-in addresses over HTTP.
 *
 * @package SIGNula\Tests\Integration\Pages
 */

namespace SIGNula\Tests\Integration\Pages;

require_once __DIR__ . '/PageTestCase.php';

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

    public function testAPasskeySignsInWithoutAnAddress(): void
    {
        $this->setting('site.url', 'https://signula.id');
        $this->setting('auth.webauthn.rp_id', 'signula.id');
        [$userID, , $id, $key] = $this->userWithPasskey();
        [, $data] = $this->json('/api/webauthn/auth-options', (object) []);

        $client = (string) json_encode(['type' => 'webauthn.get', 'challenge' => $data['options']['challenge'],
            'origin' => 'https://signula.id']);
        $authData = hash('sha256', 'signula.id', true) . "\x01" . pack('N', 1);
        openssl_sign($authData . hash('sha256', $client, true), $signature, $key, OPENSSL_ALGO_SHA256);

        [$status, $answer] = $this->json('/api/webauthn/auth-verify', ['credential' => [
            'id' => $id, 'rawId' => $id, 'type' => 'public-key',
            'response' => ['clientDataJSON' => base64_encode($client),
                'authenticatorData' => base64_encode($authData), 'signature' => base64_encode($signature),
                'userHandle' => null],
        ]]);
        $this->assertSame([200, true], [$status, $answer['success'] ?? null], (string) json_encode($answer));
        $this->assertSame($userID, (int) ($this->session()['user_id'] ?? 0));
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
