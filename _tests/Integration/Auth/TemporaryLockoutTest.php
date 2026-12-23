<?php
/**
 * 🧪 Wrong passwords lock password sign-in for 15 minutes, then longer
 *
 * @package SIGNula\Tests\Integration\Auth
 */

namespace SIGNula\Tests\Integration\Auth;

use SIGNula\Tests\DatabaseTestCase;

requireSource('_config/database.php');
requireSource('private_html/security/SecurityUtils.php');
requireSource('private_html/security/TOTP.php');
requireSource('private_html/security/MFA.php');
requireSource('private_html/utils/ActivityLogger.php');
requireSource('private_html/utils/ErrorLogger.php');
requireSource('private_html/email/EmailService.php');
requireSource('private_html/auth/Organization.php');
requireSource('private_html/auth/Auth.php');

class TemporaryLockoutTest extends DatabaseTestCase
{
    protected array $truncateTables = ['tblUsers', 'tblRateLimits', 'tblUserSessions', 'tblUserMFA'];

    private const PASSWORD = 'Right-Passphrase-41!';

    public function testLockIsTemporaryGrowsAndClearsOnSuccess(): void
    {
        $_SESSION = [];
        $id = $this->insertRecord('tblUsers', [
            'userUUID' => self::generateTestUuid(),
            'email' => 'lock@example.test',
            'username' => 'lock_' . uniqid(),
            'passwordHash' => \SecurityUtils::hashPassword(self::PASSWORD),
            'displayName' => 'Lock',
            'accountStatus' => 'active',
        ]);
        $try = function (string $password): array {
            // the separate per-address limit is not what is being tested
            $this->db->query('TRUNCATE TABLE tblRateLimits');
            return \Auth::login('lock@example.test', $password);
        };
        $row = fn (): array => $this->db->query(
            "SELECT accountStatus, lockoutCount, TIMESTAMPDIFF(MINUTE, NOW(), lockedUntil) AS minutes
             FROM tblUsers WHERE userID = {$id}")->fetch_assoc();
        $expire = fn () => $this->db->query(
            "UPDATE tblUsers SET lockedUntil = NOW() - INTERVAL 1 SECOND WHERE userID = {$id}");

        for ($i = 0; $i < 5; $i++) {
            $try('wrong');
        }
        $this->assertSame('active', $row()['accountStatus']);
        $this->assertContains((int) $row()['minutes'], [14, 15]);
        $this->assertFalse($try(self::PASSWORD)['success'], 'refused while locked');

        $expire();
        for ($i = 0; $i < 5; $i++) {
            $try('wrong');
        }
        $this->assertContains((int) $row()['minutes'], [29, 30]);

        $expire();
        $result = $try(self::PASSWORD);
        $this->assertTrue($result['success'], $result['message']);
        $this->assertSame(0, (int) $row()['lockoutCount']);
    }
}
