<?php
/**
 * The API's rate limit and API key checks use the application's one client
 * address rule, and only issued keys get an allowance of their own.
 *
 * @package SIGNula\Tests\Integration\API
 */

namespace SIGNula\Tests\Integration\API;

use SIGNula\Tests\DatabaseTestCase;

requireSource('_config/database.php');
requireSource('private_html/security/RateLimiter.php');
requireSource('private_html/api/APIKeyManager.php');
requireSource('private_html/api/RateLimitMiddleware.php');
requireSource('private_html/api/APIKeyMiddleware.php');

class ApiClientAddressTest extends DatabaseTestCase
{
    private array $server;

    protected function setUp(): void
    {
        parent::setUp();
        $this->server = $_SERVER;
        $_SERVER['REMOTE_ADDR']           = '203.0.113.10';
        $_SERVER['HTTP_CF_CONNECTING_IP'] = '198.51.100.7';
        $_SERVER['HTTP_X_REAL_IP']        = '198.51.100.8';
        $_SERVER['HTTP_X_FORWARDED_FOR']  = '198.51.100.9';
        $_SERVER['HTTP_CLIENT_IP']        = '198.51.100.10';
        unset($_SERVER['HTTP_X_API_KEY'], $_GET['api_key'], $_SESSION['userID']);
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->server;
        unset($_GET['api_key']);
        parent::tearDown();
    }

    private function call(object $object, string $method): mixed
    {
        return (new \ReflectionMethod($object, $method))->invoke($object);
    }

    public function testRequestHeadersDoNotChangeTheAddress(): void
    {
        $this->assertSame('203.0.113.10', $this->call(new \RateLimitMiddleware($this->db), 'getClientIP'));
        $this->assertSame('203.0.113.10', $this->call(new \APIKeyMiddleware($this->db), 'getClientIP'));
    }

    public function testUnknownKeysAreCountedByAddress(): void
    {
        $_SERVER['HTTP_X_API_KEY'] = 'sk_test_' . bin2hex(random_bytes(16));

        $this->assertSame(
            ['203.0.113.10', 'ip'],
            $this->call(new \RateLimitMiddleware($this->db), 'getIdentifier')
        );
    }

    public function testAnIssuedKeyKeepsItsOwnAllowance(): void
    {
        $key  = 'sk_test_' . bin2hex(random_bytes(16));
        $hash = hash('sha256', $key);
        $this->db->query('SET FOREIGN_KEY_CHECKS = 0');
        $stmt = $this->db->prepare(
            "INSERT INTO tblAPIKeys (partnerID, keyName, keyHash, keyPrefix, environment) VALUES (1, 't', ?, 'sk_test_', 'test')"
        );
        $stmt->bind_param('s', $hash);
        $stmt->execute();
        $this->db->query('SET FOREIGN_KEY_CHECKS = 1');
        $_SERVER['HTTP_X_API_KEY'] = $key;

        $this->assertSame([$hash, 'api_key'], $this->call(new \RateLimitMiddleware($this->db), 'getIdentifier'));
    }
}
