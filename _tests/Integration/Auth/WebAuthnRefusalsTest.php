<?php
/**
 * 🧪 Each thing a passkey answer is checked for. Every case is a good answer
 * with one thing changed, so it passes if that one check goes missing.
 *
 * @package SIGNula\Tests\Integration\Auth
 */

namespace SIGNula\Tests\Integration\Auth;

use SIGNula\Tests\DatabaseTestCase;

requireSource('_config/database.php');
requireSource('private_html/security/SecurityUtils.php');
requireSource('private_html/utils/ActivityLogger.php');
requireSource('private_html/utils/ErrorLogger.php');
requireSource('_lib/webauthn/WebAuthnCbor.php');
requireSource('private_html/auth/WebAuthnHandler.php');

class WebAuthnRefusalsTest extends DatabaseTestCase
{
    protected array $truncateTables = [
        'tblUsers', 'tblWebAuthnCredentials', 'tblWebAuthnChallenges', 'tblActivityLog',
    ];

    private \OpenSSLAsymmetricKey $key;

    protected function setUp(): void
    {
        parent::setUp();
        $this->key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    }

    private static function b64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function swapCase(string $text): string
    {
        return strtolower($text) ^ strtoupper($text) ^ $text;
    }

    private function account(): int
    {
        return $this->insertRecord('tblUsers', [
            'userUUID' => self::generateTestUuid(), 'email' => random_email('wa'), 'username' => 'wa_' . uniqid(),
            'passwordHash' => 'x', 'displayName' => 'Passkey', 'accountStatus' => 'active', 'emailVerified' => 1,
        ]);
    }

    /** A stored passkey whose counter stays at 0, as many devices do */
    private function passkey(int $userID): string
    {
        $id = 'Cred-' . bin2hex(random_bytes(8));
        $this->insertRecord('tblWebAuthnCredentials', [
            'userID' => $userID, 'credentialPublicKeyID' => $id, 'deviceName' => 'Original',
            'credentialPublicKey' => openssl_pkey_get_details($this->key)['key'], 'signCount' => 0, 'isActive' => 1,
        ]);

        return $id;
    }

    private function challenge(?int $userID, string $type): string
    {
        $challenge = 'Ch' . self::b64url(random_bytes(24));
        $this->sql("INSERT INTO tblWebAuthnChallenges (userID, challenge, challengeType, expiresAt)
            VALUES (?, ?, ?, NOW() + INTERVAL 5 MINUTE)", [$userID, $challenge, $type]);

        return $challenge;
    }

    private function sql(string $query, array $params): void
    {
        \Database::query($query, $params, str_repeat('s', count($params)));
    }

    private function client(string $type, string $challenge, array $change): string
    {
        return (string) json_encode(array_filter([
            'type' => $change['type'] ?? $type, 'challenge' => $change['challenge'] ?? $challenge,
            'origin' => $change['origin'] ?? 'http://localhost', 'crossOrigin' => $change['crossOrigin'] ?? null,
        ]));
    }

    private function signIn(int $userID, string $id, string $challenge, array $change = []): bool
    {
        $client = $this->client('webauthn.get', $challenge, $change);
        $authData = hash('sha256', $change['rpId'] ?? 'localhost', true) . chr($change['flags'] ?? 0x05) . pack('N', 0);
        $signed = $change['signed'] ?? $authData . hash('sha256', $client, true);
        openssl_sign($signed, $signature, $this->key, OPENSSL_ALGO_SHA256);

        return (new \WebAuthnHandler())->verifyAuthentication(['id' => $change['id'] ?? $id, 'rawId' => $id, 'response' => [
            'clientDataJSON' => base64_encode($client), 'authenticatorData' => base64_encode($authData),
            'signature' => base64_encode($signature), 'userHandle' => base64_encode((string) $userID),
        ]])['success'];
    }

    public function testSignInRefusesAnythingOutOfPlace(): void
    {
        $userID = $this->account();
        $id = $this->passkey($userID);
        $this->assertTrue($this->signIn($userID, $id, $this->challenge(null, 'authentication')), 'the good answer');

        $cases = [
            'signature over something else' => ['signed' => 'something else'],
            'another site id' => ['rpId' => 'other.example'],
            'nobody present' => ['flags' => 0x04],
            'person not checked' => ['flags' => 0x01],
            'registration type' => ['type' => 'webauthn.create'],
            'another origin' => ['origin' => 'http://other.example'],
            'from inside another page' => ['crossOrigin' => true],
            'id in other letter case' => ['id' => self::swapCase($id)],
        ];
        foreach ($cases as $what => $change) {
            $this->assertFalse($this->signIn($userID, $id, $this->challenge(null, 'authentication'), $change), $what);
        }

        $challenge = $this->challenge(null, 'authentication');
        $this->assertFalse($this->signIn($userID, $id, $challenge, ['challenge' => self::swapCase($challenge)]),
            'challenge in other letter case');
        $this->assertFalse($this->signIn($userID, $id, $this->challenge(null, 'registration')), 'other kind of challenge');

        $once = $this->challenge(null, 'authentication');
        $this->assertTrue($this->signIn($userID, $id, $once));
        sleep(1); // in the same second, rewriting the same values would change no row
        $this->assertFalse($this->signIn($userID, $id, $once), 'challenge used twice');
    }

    private function add(int $userID, string $challenge, array $change = []): bool
    {
        $ec = openssl_pkey_get_details($this->key)['ec'];
        $text = static fn (string $b): string => "\x58" . chr(strlen($b)) . $b;
        $cose = "\xa5\x01\x02\x03\x26\x20\x01\x21" . $text(str_pad($ec['x'], 32, "\0", STR_PAD_LEFT))
            . "\x22" . $text(str_pad($ec['y'], 32, "\0", STR_PAD_LEFT));
        $raw = random_bytes(32);
        $authData = hash('sha256', $change['rpId'] ?? 'localhost', true) . chr($change['flags'] ?? 0x45)
            . pack('N', 0) . str_repeat("\0", 16) . pack('n', 32) . $raw . $cose;
        $object = "\xa3\x63fmt\x64none\x67attStmt\xa0\x68authData\x59" . pack('n', strlen($authData)) . $authData;

        return (new \WebAuthnHandler())->verifyRegistration($userID, ['id' => $change['id'] ?? self::b64url($raw), 'rawId' => base64_encode($raw), 'response' => [
            'clientDataJSON' => base64_encode($this->client('webauthn.create', $challenge, $change)),
            'attestationObject' => base64_encode($object),
        ]])['success'];
    }

    public function testAddingRefusesAnythingOutOfPlace(): void
    {
        $userID = $this->account();
        $this->assertTrue($this->add($userID, $this->challenge($userID, 'registration')), 'the good answer');

        $cases = [
            'another site id' => ['rpId' => 'other.example'],
            'nobody present' => ['flags' => 0x44],
            'person not checked' => ['flags' => 0x41],
            'sign-in type' => ['type' => 'webauthn.get'],
            'another origin' => ['origin' => 'http://other.example'],
            'from inside another page' => ['crossOrigin' => true],
            'an id other than the one signed' => ['id' => 'b3RoZXI'],
        ];
        foreach ($cases as $what => $change) {
            $this->assertFalse($this->add($userID, $this->challenge($userID, 'registration'), $change), $what);
        }

        $this->assertFalse($this->add($userID, $this->challenge($this->account(), 'registration')),
            'a challenge given to another account');
        $once = $this->challenge($userID, 'registration');
        $this->assertTrue($this->add($userID, $once));
        sleep(1); // in the same second, rewriting the same values would change no row
        $this->assertFalse($this->add($userID, $once), 'challenge used twice');
    }

    public function testABrowsersChallengeAnswersOnce(): void
    {
        \WebAuthnHandler::rememberChallenge('authentication', 'abc');
        $answer = ['response' => ['clientDataJSON' => base64_encode('{"challenge":"abc"}')]];

        $this->assertTrue(\WebAuthnHandler::answersThisBrowser('authentication', $answer));
        $this->assertFalse(\WebAuthnHandler::answersThisBrowser('authentication', $answer));
    }

    public function testOnlyTheOwnerRenamesOrRemoves(): void
    {
        $userID = $this->account();
        $this->passkey($userID);
        $passkey = (int) \Database::fetchOne('SELECT credentialID FROM tblWebAuthnCredentials WHERE userID = ?',
            [$userID], 'i')['credentialID'];
        $handler = new \WebAuthnHandler();
        $other = $this->account();

        $this->assertFalse($handler->renameCredential($other, $passkey, 'Changed'));
        $this->assertFalse($handler->revokeCredential($other, $passkey));
        $row = \Database::fetchOne('SELECT deviceName, isActive FROM tblWebAuthnCredentials WHERE credentialID = ?',
            [$passkey], 'i');
        $this->assertSame(['Original', 1], [$row['deviceName'], (int) $row['isActive']]);
        $this->assertTrue($handler->renameCredential($userID, $passkey, 'Changed'));
    }
}
