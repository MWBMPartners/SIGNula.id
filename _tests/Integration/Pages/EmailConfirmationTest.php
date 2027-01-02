<?php
/**
 * 🧪 A confirmation link only confirms the address it was sent to, an address
 * changes only once the new one is confirmed (cancelling links already out), and confirming never lifts a suspension
 * or a lock.
 *
 * @package SIGNula\Tests\Integration\Pages
 */

namespace SIGNula\Tests\Integration\Pages;

require_once __DIR__ . '/PageTestCase.php';

class EmailConfirmationTest extends PageTestCase
{
    /** @return array<string, array{string}> */
    public static function confirmRoutes(): array
    {
        return ['website' => ['/verify-email?token='], 'API' => ['/api/v1/auth/verify-email?token=']];
    }

    private function token(int $userID, ?string $email, string $type = 'email_verification'): string
    {
        $token = bin2hex(random_bytes(32));
        $this->sql("INSERT INTO tblVerificationTokens (userID, token, tokenType, email, expiresAt)
            VALUES (?, ?, ?, ?, NOW() + INTERVAL 1 DAY)", [$userID, $token, $type, $email]);
        return $token;
    }

    private function account(int $userID): array
    {
        return $this->sql("SELECT emailVerified, accountStatus FROM tblUsers WHERE userID = ?", [$userID])[0];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('confirmRoutes')]
    public function testALinkConfirmsTheAddressItWasSentTo(string $route): void
    {
        $user = $this->user(['emailVerified' => 0, 'accountStatus' => 'pending']);

        $this->http('GET', $route . $this->token($user['userID'], $user['email']));

        $this->assertSame(['emailVerified' => 1, 'accountStatus' => 'active'], $this->account($user['userID']));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('confirmRoutes')]
    public function testALinkForAnotherAddressConfirmsNothing(string $route): void
    {
        $user = $this->user(['emailVerified' => 0]);

        $this->http('GET', $route . $this->token($user['userID'], 'earlier@example.test'));
        $this->http('GET', $route . $this->token($user['userID'], null));

        $this->assertSame(0, $this->account($user['userID'])['emailVerified']);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('confirmRoutes')]
    public function testConfirmingDoesNotReactivateASuspendedOrLockedAccount(string $route): void
    {
        foreach (['suspended', 'locked'] as $status) {
            $user = $this->user(['emailVerified' => 0, 'accountStatus' => $status]);

            $this->http('GET', $route . $this->token($user['userID'], $user['email']));

            $this->assertSame($status, $this->account($user['userID'])['accountStatus']);
        }
    }

    /** @return array<string, array{string, string, array<string,string>}> */
    public static function emailChanges(): array
    {
        return [
            'account page' => ['page', '/account',
                ['action' => 'change_email', 'current_password' => self::PASSWORD, 'new_email' => 'NEW']],
            'profile page' => ['page', '/settings/profile',
                ['action' => 'change_email', 'password' => self::PASSWORD, 'newEmail' => 'NEW']],
            'API' => ['api', '/user/change-email', ['password' => self::PASSWORD, 'new_email' => 'NEW']],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('emailChanges')]
    public function testTheAddressChangesOnlyWhenTheNewOneIsConfirmed(string $kind, string $path, array $fields): void
    {
        $user = $this->user(['emailVerified' => 1]);
        $this->login($user['userID']);
        $verify = $this->token($user['userID'], $user['email']);
        $reset = $this->token($user['userID'], $user['email'], 'password_reset');
        $new = 'new-' . bin2hex(random_bytes(4)) . '@example.test';
        $fields = str_replace('NEW', $new, $fields);

        $kind === 'api' ? $this->api('POST', $path, $fields) : $this->post($path, $fields);

        // Nothing has changed yet, and the old address was told
        $this->assertSame([$user['email'], 1], $this->address($user['userID']));
        $this->assertSame(1, $this->mailedTo($user['email'], 'asked to change'));
        $this->assertSame(1, $this->mailedTo($new, 'Confirm your new email'));
        $sent = $this->value("SELECT token FROM tblVerificationTokens
            WHERE userID = ? AND tokenType = 'email_change' AND isUsed = FALSE AND email = ?", [$user['userID'], $new]);

        $this->http('GET', "/verify-email?token={$sent}", browser: 'mail');

        $this->assertSame([$new, 1], $this->address($user['userID']));
        $this->assertSame(1, $this->mailedTo($user['email'], 'was changed'));
        foreach ([$verify, $reset] as $old) {
            $this->assertSame(1, (int) $this->value(
                "SELECT isUsed FROM tblVerificationTokens WHERE token = ?", [$old]));
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('confirmRoutes')]
    public function testAWaitingAddressIsDroppedWhenItCanNoLongerBeTaken(string $route): void
    {
        // Somebody else has the address by now
        $user = $this->user(['emailVerified' => 1]);
        $other = $this->user();
        $this->http('GET', $route . $this->token($user['userID'], $other['email'], 'email_change'));
        $this->assertSame([$user['email'], 1], $this->address($user['userID']));

        // The password was changed, or "sign out everywhere" pressed, since
        $token = $this->token($user['userID'], 'later-' . $user['email'], 'email_change');
        $this->login($user['userID']);
        $this->post('/settings/security', ['action' => 'change_password', 'currentPassword' => self::PASSWORD,
            'newPassword' => 'Another-Passphrase-52!', 'confirmPassword' => 'Another-Passphrase-52!']);
        $this->http('GET', $route . $token, browser: 'mail');
        $this->assertSame([$user['email'], 1], $this->address($user['userID']));
    }

    private function address(int $userID): array
    {
        return array_values($this->sql("SELECT email, emailVerified FROM tblUsers WHERE userID = ?", [$userID])[0]);
    }

    private function mailedTo(string $address, string $subject): int
    {
        return (int) $this->value("SELECT COUNT(*) FROM tblEmailQueue WHERE recipientEmail = ? AND subject LIKE ?",
            [$address, "%{$subject}%"]);
    }
}
