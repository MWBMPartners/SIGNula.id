<?php
/**
 * 🧪 Changing a password ends the account's app tokens
 *
 * @package SIGNula\Tests\Integration\Auth
 */

namespace SIGNula\Tests\Integration\Auth;

use SIGNula\Tests\DatabaseTestCase;

requireSource('_config/database.php');
requireSource('private_html/security/SecurityUtils.php');
requireSource('private_html/security/TokenService.php');
requireSource('private_html/security/TOTP.php');
requireSource('private_html/security/MFA.php');
requireSource('private_html/utils/ActivityLogger.php');
requireSource('private_html/utils/ErrorLogger.php');
requireSource('private_html/email/EmailService.php');
requireSource('private_html/auth/Organization.php');
requireSource('private_html/auth/Auth.php');

class PasswordChangeRevokesTokensTest extends DatabaseTestCase
{
    protected array $truncateTables = ['tblUsers', 'tblRefreshTokens'];

    public function testChangePasswordRevokesRefreshAndAccessTokens(): void
    {
        $userID = $this->insertRecord('tblUsers', [
            'userUUID' => self::generateTestUuid(),
            'email' => random_email('revoke'),
            'username' => 'revoke_' . uniqid(),
            'passwordHash' => \SecurityUtils::hashPassword('Old-Passphrase-41!'),
            'displayName' => 'Revoke',
            'accountStatus' => 'active',
        ]);
        $this->insertRecord('tblRefreshTokens', [
            'userID' => $userID,
            'tokenHash' => hash('sha256', 'x'),
            'familyID' => str_repeat('a', 32),
            'expiresAt' => date('Y-m-d H:i:s', time() + 3600),
        ]);

        $result = \Auth::changePassword($userID, 'Old-Passphrase-41!', 'New-Passphrase-92!');

        $this->assertTrue($result['success'], $result['message']);
        $this->assertSame(1, (int) $this->getRecord('tblRefreshTokens', ['userID' => $userID])['revoked']);
        $this->assertNotEmpty($this->getRecord('tblUsers', ['userID' => $userID])['tokensInvalidBefore']);
    }
}
