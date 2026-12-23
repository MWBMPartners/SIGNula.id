<?php
/**
 * 🧪 Changing or switching off MFA needs a fresh password or a current code,
 * on every page and API route that does it. A signed-in session alone (a
 * borrowed laptop, a stolen cookie) is not enough.
 *
 * @package SIGNula\Tests\Integration\Pages
 */

namespace SIGNula\Tests\Integration\Pages;

require_once __DIR__ . '/PageTestCase.php';

class MfaChangeNeedsProofTest extends PageTestCase
{
    /** @return array<string, array{string, string, array<string,string>}> label => [kind, path, fields] */
    public static function routes(): array
    {
        return [
            'mfa/setup: start a new authenticator' => ['page', '/mfa/setup', ['action' => 'setup_totp']],
            'mfa/setup: new backup codes' => ['page', '/mfa/setup', ['action' => 'regenerate_backup_codes']],
            'security: authenticator off' => ['page', '/security', ['action' => 'disable_totp']],
            'security: all MFA off' => ['page', '/security', ['action' => 'disable_all_mfa']],
            'security: new backup codes' => ['page', '/security', ['action' => 'regenerate_backup_codes']],
            'settings/mfa: off' => ['page', '/settings/mfa', ['action' => 'disable_mfa']],
            'settings/mfa: new backup codes' => ['page', '/settings/mfa', ['action' => 'regenerate_codes']],
            'recovery keys: new' => ['page', '/settings/recovery-keys', ['action' => 'regenerate_keys']],
            'API: MFA off' => ['api', '/mfa/disable', []],
            'API: new backup codes' => ['api', '/mfa/backup-codes/regenerate', []],
        ];
    }

    private function enrolled(): array
    {
        $user = $this->user(['mfaEnabled' => 1]);
        $secret = $this->enrolTotp($user['userID']);
        $this->insertRecord('tblUserMFA', [
            'userID' => $user['userID'], 'mfaType' => 'backup_codes', 'mfaEnabled' => 1,
            'mfaSecret' => \SecurityUtils::hashPassword('OLDCODE1'), 'isVerified' => 1,
        ]);
        $this->login($user['userID']);
        return [$user, $secret];
    }

    private function mfaRows(int $userID): array
    {
        return $this->sql("SELECT mfaType, mfaEnabled, isVerified, mfaSecret FROM tblUserMFA
            WHERE userID = ? ORDER BY mfaID", [$userID]);
    }

    private function send(string $kind, string $path, array $fields): array
    {
        return $kind === 'api' ? $this->api('POST', $path, $fields) : $this->post($path, $fields);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('routes')]
    public function testASessionAloneChangesNothing(string $kind, string $path, array $fields): void
    {
        [$user] = $this->enrolled();
        $before = $this->mfaRows($user['userID']);

        $this->send($kind, $path, $fields);
        $this->send($kind, $path, $fields + ['password' => 'not-the-password', 'mfa_code' => '000000']);

        $this->assertSame($before, $this->mfaRows($user['userID']));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('routes')]
    public function testThePasswordAllowsTheChange(string $kind, string $path, array $fields): void
    {
        [$user] = $this->enrolled();
        $before = $this->mfaRows($user['userID']);

        $this->send($kind, $path, $fields + ['password' => self::PASSWORD]);

        $this->assertNotSame($before, $this->mfaRows($user['userID']));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('routes')]
    public function testACurrentCodeAllowsTheChange(string $kind, string $path, array $fields): void
    {
        [$user, $secret] = $this->enrolled();
        $before = $this->mfaRows($user['userID']);

        $this->send($kind, $path, $fields + ['mfa_code' => \TOTP::generateCode($secret)]);

        $this->assertNotSame($before, $this->mfaRows($user['userID']));
    }

    public function testThePagesShowSomewhereToProveIt(): void
    {
        $this->enrolled();
        foreach (['/settings', '/settings/security'] as $path) {
            $this->assertStringContainsString('</html>', $this->http('GET', $path)['body'], $path);
        }
        foreach (['/security' => 3, '/settings/mfa' => 2, '/settings/recovery-keys' => 1] as $path => $forms) {
            $page = $this->http('GET', $path);
            $this->assertSame(200, $page['status'], $path);
            $this->assertStringContainsString('</html>', $page['body'], $path);
            $this->assertGreaterThanOrEqual($forms, substr_count($page['body'], 'name="mfa_code"'), $path);
        }
    }
}
