<?php
/**
 * 🧪 The account e-mails have templates, and every placeholder is filled
 *
 * @package SIGNula\Tests\Integration\Auth
 */

namespace SIGNula\Tests\Integration\Auth;

use SIGNula\Tests\DatabaseTestCase;

requireSource('_config/database.php');
requireSource('private_html/security/SecurityUtils.php');
requireSource('private_html/utils/ErrorLogger.php');
requireSource('private_html/utils/ActivityLogger.php');
requireSource('private_html/email/EmailService.php');

class AccountEmailTemplatesTest extends DatabaseTestCase
{
    protected array $truncateTables = ['tblEmailQueue'];

    public function testAllThreeEmailsAreQueuedWithNothingLeftUnfilled(): void
    {
        $this->assertTrue(\EmailService::sendVerificationEmail('a@example.test', 'tok', '123456'));
        $this->assertTrue(\EmailService::sendPasswordResetEmail('a@example.test', 'A', 'tok', '123456'));
        $this->assertTrue(\EmailService::sendPasswordlessLoginEmail('a@example.test', 'A', 'tok', '123456'));

        $rows = $this->db->query('SELECT subject, bodyHTML, bodyText FROM tblEmailQueue')->fetch_all(MYSQLI_ASSOC);

        $this->assertCount(3, $rows);
        foreach ($rows as $row) {
            foreach ($row as $value) {
                $this->assertStringNotContainsString('{{', $value);
            }
            $this->assertStringContainsString('token=tok', $row['bodyText']);
        }
    }
}
