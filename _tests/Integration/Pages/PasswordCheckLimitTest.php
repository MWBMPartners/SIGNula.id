<?php
/**
 * 🧪 Every place that asks a signed-in person for their password again must
 * stop guessing after the configured number of wrong answers.
 *
 * @package SIGNula\Tests\Integration\Pages
 */

namespace SIGNula\Tests\Integration\Pages;

require_once __DIR__ . '/PageTestCase.php';

class PasswordCheckLimitTest extends PageTestCase
{
    /**
     * @return array<string, array{string, string, string, array<string,string>}>
     *         label => [kind, method, path, fields]; PW is replaced by the password
     */
    public static function passwordChecks(): array
    {
        return [
            'API: enable MFA' => ['api', 'POST', '/mfa/enable', ['password' => 'PW']],
            'API: disable MFA' => ['api', 'POST', '/mfa/disable', ['password' => 'PW']],
            'API: new backup codes' => ['api', 'POST', '/mfa/backup-codes/regenerate', ['password' => 'PW']],
            'API: change password' => ['api', 'POST', '/user/change-password',
                ['current_password' => 'PW', 'new_password' => 'Another-Passphrase-52!',
                 'confirm_password' => 'Another-Passphrase-52!']],
            'API: change email' => ['api', 'POST', '/user/change-email',
                ['password' => 'PW', 'new_email' => 'moved@example.test']],
            'page: recovery keys' => ['page', 'POST', '/settings/recovery-keys',
                ['action' => 'regenerate_keys', 'password' => 'PW']],
            'page: MFA off' => ['page', 'POST', '/settings/mfa',
                ['action' => 'disable_mfa', 'password' => 'PW']],
            'page: security' => ['page', 'POST', '/settings/security',
                ['action' => 'change_password', 'currentPassword' => 'PW',
                 'newPassword' => 'Another-Passphrase-52!', 'confirmPassword' => 'Another-Passphrase-52!']],
            'page: account email' => ['page', 'POST', '/account',
                ['action' => 'change_email', 'current_password' => 'PW', 'new_email' => 'moved@example.test']],
            'page: account password' => ['page', 'POST', '/account',
                ['action' => 'change_password', 'current_password' => 'PW',
                 'new_password' => 'Another-Passphrase-52!', 'confirm_password' => 'Another-Passphrase-52!']],
            'page: profile email' => ['page', 'POST', '/settings/profile',
                ['action' => 'change_email', 'password' => 'PW', 'newEmail' => 'moved@example.test']],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('passwordChecks')]
    public function testWrongPasswordsAreCountedAndThenRefused(string $kind, string $method, string $path, array $fields): void
    {
        $user = $this->user();
        if (str_contains($path, '/mfa/disable') || str_contains($path, 'backup-codes') || str_contains($path, 'recovery') || str_contains($path, '/settings/mfa')) {
            $this->enrolTotp($user['userID']);
        }
        $this->login($user['userID']);
        $send = fn (string $password) => $kind === 'api'
            ? $this->api($method, $path, str_replace('PW', $password, $fields))
            : $this->post($path, array_map(fn ($v) => $v === 'PW' ? $password : $v, $fields));
        $before = $this->sql("SELECT email, passwordHash FROM tblUsers WHERE userID = ?", [$user['userID']]);

        $send('wrong-password-1');
        $this->assertSame(1, (int) $this->value(
            "SELECT failedLoginAttempts FROM tblUsers WHERE userID = ?", [$user['userID']]),
            'a wrong password was not counted');
        for ($i = 2; $i <= 5; $i++) {
            $send("wrong-password-{$i}");
        }
        $this->assertNotNull($this->value("SELECT lockedUntil FROM tblUsers WHERE userID = ?", [$user['userID']]));

        // Once locked, even the right password is turned away
        $send(self::PASSWORD);
        $this->assertSame($before, $this->sql(
            "SELECT email, passwordHash FROM tblUsers WHERE userID = ?", [$user['userID']]));
    }
}
