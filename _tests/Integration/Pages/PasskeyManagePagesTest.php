<?php
/**
 * 🧪 Renaming and removing passkeys: your own only, and only from our own page.
 *
 * @package SIGNula\Tests\Integration\Pages
 */

namespace SIGNula\Tests\Integration\Pages;

require_once __DIR__ . '/PageTestCase.php';

class PasskeyManagePagesTest extends PageTestCase
{
    private function passkey(int $userID): int
    {
        return $this->insertRecord('tblWebAuthnCredentials', [
            'userID' => $userID, 'credentialPublicKeyID' => 'cred-' . bin2hex(random_bytes(8)),
            'credentialPublicKey' => 'key', 'deviceName' => 'Original', 'isActive' => 1,
        ]);
    }

    private function row(int $id): array
    {
        return [$this->value('SELECT deviceName FROM tblWebAuthnCredentials WHERE credentialID = ?', [$id]),
            (int) $this->value('SELECT isActive FROM tblWebAuthnCredentials WHERE credentialID = ?', [$id])];
    }

    private function change(int $id, array $extra = []): void
    {
        $this->http('POST', '/settings/passkeys', http_build_query(
            ['action' => 'rename', 'credentialID' => $id, 'newName' => 'Changed'] + $extra),
            ['Content-Type: application/x-www-form-urlencoded']);
        $this->http('POST', '/settings/passkeys', http_build_query(
            ['action' => 'revoke', 'credentialID' => $id] + $extra),
            ['Content-Type: application/x-www-form-urlencoded']);
    }

    public function testOnlyTheOwnerFromTheirOwnPage(): void
    {
        $theirs = $this->passkey((int) $this->user()['userID']);
        $me = (int) $this->user()['userID'];
        $mine = $this->passkey($me);
        $this->login($me);
        $token = ['csrf_token' => $this->http('GET', '/__csrf')['body']];

        $this->change($theirs, $token);
        $this->assertSame(['Original', 1], $this->row($theirs), 'another account');

        $this->change($mine);
        $this->assertSame(['Original', 1], $this->row($mine), 'no form token');

        $this->change($mine, $token);
        $this->assertSame(['Changed', 0], $this->row($mine));
    }
}
