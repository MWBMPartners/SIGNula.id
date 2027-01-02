<?php
/**
 * 🧪 Telling apps that an account has been deleted.
 *
 * The app's address is a name that does not resolve, so every delivery fails
 * and what happens next can be read from the queue.
 *
 * @package SIGNula\Tests\Integration\Auth
 */

namespace SIGNula\Tests\Integration\Auth;

use SIGNula\Tests\DatabaseTestCase;

requireSource('_config/database.php');
requireSource('private_html/security/SecurityUtils.php');
requireSource('private_html/security/JwtException.php');
requireSource('private_html/security/JwtLibLoader.php');
requireSource('private_html/security/KeyManager.php');
requireSource('private_html/security/Jwt.php');
requireSource('private_html/auth/OAuthClientManager.php');
requireSource('private_html/auth/LogoutService.php');

class LogoutDeliveryTest extends DatabaseTestCase
{
    private string $keyDir = '';

    protected function setUp(): void
    {
        parent::setUp();
        \JwtLibLoader::load();
        setTestSetting('oidc.issuer', 'https://signula.id');
        setTestSetting('jwt.key_bits', 2048);
        \KeyManager::resetOverrides();
        \KeyManager::setStorageOverride([]);
        $this->keyDir = sys_get_temp_dir() . '/signula_logout_test_' . bin2hex(random_bytes(6));
        \KeyManager::setKeyDirOverride($this->keyDir);
        \KeyManager::generateKey(true);
    }

    protected function tearDown(): void
    {
        \KeyManager::resetOverrides();
        array_map('unlink', glob($this->keyDir . '/*') ?: []);
        @rmdir($this->keyDir);
        parent::tearDown();
    }

    private function events(bool $purged): array
    {
        $token = \LogoutService::logoutToken('app-1', 'person-1', null, $purged);
        $claims = json_decode(base64_decode(strtr(explode('.', $token)[1], '-_', '+/')), true);

        return array_keys($claims['events']);
    }

    public function testOnlyADeletionCarriesTheAccountPurgedEvent(): void
    {
        $this->assertSame([\LogoutService::EVENT], $this->events(false));
        $this->assertSame([\LogoutService::EVENT, \LogoutService::PURGED_EVENT], $this->events(true));
    }

    /** One failed delivery that has already been tried $before times */
    private function tried(string $reason, int $before): array
    {
        $client = \OAuthClientManager::registerClient(null, 'Logout test app', 'confidential',
            ['https://app.example.com/cb'], ['openid']);
        \Database::query("UPDATE tblOAuthClients SET backchannelLogoutURI = 'https://nowhere.invalid/logout' WHERE clientID = ?",
            [$client['clientID']], 'i');
        \Database::query("DELETE FROM tblOAuthLogoutDeliveries", [], '');
        $id = \Database::insert(
            "INSERT INTO tblOAuthLogoutDeliveries (clientID, userID, sub, reason, attempts, nextAttemptAt)
             VALUES (?, 1, 'person-1', ?, ?, NOW() - INTERVAL 1 SECOND)",
            [$client['clientID'], $reason, $before],
            'isi'
        );
        \LogoutService::deliverDue();

        return \Database::fetchOne("SELECT attempts, failedAt, TIMESTAMPDIFF(HOUR, NOW(), nextAttemptAt) AS wait
             FROM tblOAuthLogoutDeliveries WHERE deliveryID = ?", [$id], 'i');
    }

    public function testADeletionNoticeIsRetriedForDays(): void
    {
        // The sixth try is the last for an ordinary sign-out
        $this->assertNotNull($this->tried('password_reset', 5)['failedAt']);

        $deleted = $this->tried('account_deleted', 5);
        $this->assertSame(6, (int) $deleted['attempts']);
        $this->assertNull($deleted['failedAt']);
        $this->assertGreaterThanOrEqual(23, (int) $deleted['wait']);

        $this->assertNull($this->tried('account_deleted', 8)['failedAt']);
        $this->assertNotNull($this->tried('account_deleted', 9)['failedAt']);
    }
}
