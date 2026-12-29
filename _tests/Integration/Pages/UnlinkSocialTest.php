<?php
/**
 * 🧪 Unlinking a social account never removes the only way to sign in.
 *
 * @package SIGNula\Tests\Integration\Pages
 */

namespace SIGNula\Tests\Integration\Pages;

require_once __DIR__ . '/PageTestCase.php';

class UnlinkSocialTest extends PageTestCase
{
    /** @return array<string, array{string}> */
    public static function routes(): array
    {
        return ['account page' => ['account'], 'connected accounts' => ['connected'], 'API' => ['api']];
    }

    private function socialOnly(): int
    {
        // Switched on, so only "it is the one being removed" keeps it from counting
        $this->switchOnProvider('google');
        $userID = $this->user([], '')['userID'];
        $this->insertRecord('tblOAuthAccounts', [
            'userID' => $userID, 'provider' => 'google', 'providerUserID' => "g-{$userID}",
        ]);
        $this->login($userID);
        return $userID;
    }

    private function unlink(string $route, int $userID): void
    {
        match ($route) {
            'account' => $this->post('/account', ['action' => 'unlink_oauth', 'provider' => 'google']),
            'connected' => $this->post('/settings/connected-accounts',
                ['action' => 'unlink_account', 'provider' => 'google', 'providerUserID' => "g-{$userID}"]),
            'api' => $this->api('DELETE', '/oauth/unlink/google'),
        };
    }

    private function linked(int $userID): int
    {
        return (int) $this->value(
            "SELECT COUNT(*) FROM tblOAuthAccounts WHERE userID = ? AND provider = 'google'", [$userID]);
    }

    private function passkey(int $userID, int $active): void
    {
        $this->insertRecord('tblWebAuthnCredentials', [
            'userID' => $userID, 'credentialPublicKeyID' => 'cred-' . bin2hex(random_bytes(6)),
            'credentialPublicKey' => 'key', 'authenticatorType' => 'platform', 'isActive' => $active,
        ]);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('routes')]
    public function testTheOnlySignInMethodStays(string $route): void
    {
        $userID = $this->socialOnly();
        $this->passkey($userID, 0); // a removed passkey is not a way in

        $this->unlink($route, $userID);

        $this->assertSame(1, $this->linked($userID));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('routes')]
    public function testItCanBeUnlinkedWhenAPasskeyRemains(string $route): void
    {
        $userID = $this->socialOnly();
        $this->passkey($userID, 1);

        $this->unlink($route, $userID);

        $this->assertSame(0, $this->linked($userID));
    }
}
