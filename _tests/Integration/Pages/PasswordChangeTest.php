<?php
/**
 * 🧪 Changing the password, by any route, ends the account's other website
 * sessions and will not take a recently used password back.
 *
 * @package SIGNula\Tests\Integration\Pages
 */

namespace SIGNula\Tests\Integration\Pages;

require_once __DIR__ . '/PageTestCase.php';

class PasswordChangeTest extends PageTestCase
{
    private const EARLIER = 'Earlier-Passphrase-30!';
    private const NEXT = 'Another-Passphrase-52!';

    /** @return array<string, array{string, string, array<string,string>}> */
    public static function routes(): array
    {
        return [
            'security settings' => ['page', '/settings/security', ['action' => 'change_password',
                'currentPassword' => 'CUR', 'newPassword' => 'NEW', 'confirmPassword' => 'NEW']],
            'account page' => ['page', '/account', ['action' => 'change_password',
                'current_password' => 'CUR', 'new_password' => 'NEW', 'confirm_password' => 'NEW']],
            'API' => ['api', '/user/change-password', ['current_password' => 'CUR', 'new_password' => 'NEW']],
        ];
    }

    private function change(string $kind, string $path, array $fields, string $new): void
    {
        $fields = str_replace(['CUR', 'NEW'], [self::PASSWORD, $new], $fields);
        $kind === 'api' ? $this->api('POST', $path, $fields) : $this->post($path, $fields);
    }

    private function hashOf(int $userID): string
    {
        return $this->value("SELECT passwordHash FROM tblUsers WHERE userID = ?", [$userID]);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('routes')]
    public function testOtherSessionsEndAndThisOneStays(string $kind, string $path, array $fields): void
    {
        $user = $this->user();
        $this->login($user['userID'], 'one');
        $this->login($user['userID'], 'thief');

        $this->change($kind, $path, $fields, self::NEXT);

        $this->assertTrue(password_verify(self::NEXT, $this->hashOf($user['userID'])), 'not changed');
        $this->assertTrue($this->signedIn('one'), 'the session that made the change was ended');
        $this->assertFalse($this->signedIn('thief'), 'another session survived the change');
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('routes')]
    public function testARecentPasswordIsRefused(string $kind, string $path, array $fields): void
    {
        $user = $this->user();
        $this->insertRecord('tblPasswordHistory', [
            'userID' => $user['userID'], 'passwordHash' => \SecurityUtils::hashPassword(self::EARLIER),
        ]);
        $this->login($user['userID']);

        $this->change($kind, $path, $fields, self::EARLIER);

        $this->assertTrue(password_verify(self::PASSWORD, $this->hashOf($user['userID'])));
    }
}
