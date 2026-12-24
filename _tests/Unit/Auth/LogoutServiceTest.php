<?php
/**
 * ============================================================================
 * 🧪 Where a back-channel logout may be sent (SSRF rules)
 * ============================================================================
 *
 * The end-to-end behaviour is covered by _tests/e2e/app_logout_e2e.py.
 *
 * @package SIGNula\Tests
 */

namespace SIGNula\Tests\Unit\Auth;

use PHPUnit\Framework\Attributes\DataProvider;
use SIGNula\Tests\TestCase;

class LogoutServiceTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once dirname(__DIR__, 3) . '/web/private_html/auth/LogoutService.php';
    }

    public static function addresses(): array
    {
        $blocked = ['127.0.0.1', '10.0.0.1', '172.16.0.1', '172.31.255.255', '192.168.0.1', '169.254.169.254',
            '100.64.0.1', '100.127.255.255', '0.0.0.0', '224.0.0.1', '255.255.255.255', '198.18.0.1',
            '::1', '::', 'fe80::1', 'fc00::1', 'fd12::1', 'ff02::1', '::ffff:127.0.0.1', '::ffff:8.8.8.8',
            '64:ff9b::7f00:1', '2002:7f00:1::', '2001::1', '2001:db8::1', 'not-an-address'];
        $public = ['8.8.8.8', '93.184.216.34', '172.32.0.1', '100.128.0.1', '169.253.0.1',
            '2606:4700:4700::1111', '2a00:1450:4009::200e'];
        $cases = [];
        foreach ($blocked as $ip) {
            $cases[$ip] = [$ip, false];
        }
        foreach ($public as $ip) {
            $cases[$ip] = [$ip, true];
        }

        return $cases;
    }

    #[DataProvider('addresses')]
    public function testOnlyPublicAddressesAreAllowed(string $ip, bool $public): void
    {
        $this->assertSame($public, \LogoutService::isPublicAddress($ip));
    }

    public function testAddressForm(): void
    {
        foreach (['https://app.example.com/logout', 'https://app.example.com:8443/logout?x=1', 'https://8.8.8.8/l'] as $ok) {
            $this->assertNull(\LogoutService::uriError($ok), $ok);
        }
        foreach (['http://app.example.com/', 'https://user@app.example.com/', 'https://app.example.com/#x',
            'https://localhost/', 'https://printer.local/', 'https://db.internal/', 'https://intranet/',
            'https://127.0.0.1/', 'https://[::1]/', 'https://2130706433/', 'https://127.1/', 'https://0x7f000001/',
            'https://app.example.com\\@10.0.0.1/', "https://app.example.com/\r\nx", 'ftp://app.example.com/', ''] as $bad) {
            $this->assertNotNull(\LogoutService::uriError($bad), $bad);
        }
    }
}
