<?php
/**
 * 🧪 Creating accounts through the API is off unless a setting turns it on:
 * apps send people to SIGNula's own pages.
 *
 * @package SIGNula\Tests\Integration\Pages
 */

namespace SIGNula\Tests\Integration\Pages;

require_once __DIR__ . '/PageTestCase.php';

class ApiRegistrationTest extends PageTestCase
{
    private function register(string $email): array
    {
        return $this->http('POST', '/api/v1/auth/register', json_encode([
            'email' => $email, 'password' => 'Another-Passphrase-52!', 'displayName' => 'New Person',
        ]), ['Content-Type: application/json']);
    }

    private function accounts(string $email): int
    {
        return (int) $this->value("SELECT COUNT(*) FROM tblUsers WHERE email = ?", [$email]);
    }

    public function testItIsOffByDefault(): void
    {
        $response = $this->register('new-off@example.test');

        $this->assertSame(403, $response['status'], $response['body']);
        $this->assertSame(0, $this->accounts('new-off@example.test'));
    }

    public function testTheSettingTurnsItOn(): void
    {
        $this->setting('api.registration.enabled', '1');

        $response = $this->register('new-on@example.test');

        $this->assertSame(201, $response['status'], $response['body']);
        $this->assertSame(1, $this->accounts('new-on@example.test'));
    }
}
