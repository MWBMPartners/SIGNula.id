<?php
/**
 * ============================================================================
 * 🧪 Ordinary HTTP libraries can reach the sign-in endpoints
 * ============================================================================
 *
 * The bot filter refuses python-requests, Apache-HttpClient and the like. Other
 * people's servers call discovery, keys, token, userinfo and revoke with exactly
 * those, so these addresses let them through. Scanners stay refused, and so do
 * libraries everywhere else.
 *
 * @package SIGNula\Tests\Integration\Pages
 */

namespace SIGNula\Tests\Integration\Pages;

require_once __DIR__ . '/PageTestCase.php';

class MachineClientsTest extends PageTestCase
{
    private const LIBRARIES = [
        'python-requests/2.32.3',
        'Apache-HttpClient/5.3 (Java/21)',
        'Symfony HttpClient/Curl',
        'Wget/1.21',
    ];

    private const MACHINE = [
        '/.well-known/openid-configuration/',
        '/.well-known/jwks.json/',
        '/oauth/token',
        '/oauth/userinfo',
        '/oauth/revoke',
    ];

    private function statusFor(string $address, string $agent): int
    {
        return $this->http('GET', $address, null, ['User-Agent: ' . $agent])['status'];
    }

    public function testLibrariesAreLetIn(): void
    {
        foreach (self::MACHINE as $address) {
            foreach (self::LIBRARIES as $agent) {
                $this->assertNotSame(403, $this->statusFor($address, $agent), "{$agent} at {$address}");
            }
        }
    }

    public function testEverythingElseIsStillRefused(): void
    {
        foreach (self::MACHINE as $address) {
            $this->assertSame(403, $this->statusFor($address, 'sqlmap/1.8'), $address);
            $this->assertSame(403, $this->statusFor($address, 'python-requests/2 sqlmap'), $address);
        }
        $this->assertSame(403, $this->statusFor('/login', 'python-requests/2.32.3'));
        $this->assertSame(403, $this->statusFor('/login?x=/oauth/token', 'python-requests/2.32.3'));
    }
}
