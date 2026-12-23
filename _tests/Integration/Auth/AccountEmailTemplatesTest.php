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

    protected function setUp(): void
    {
        parent::setUp();

        // Other suites empty tblEmailTemplates, so put the rows back using
        // the migration itself (it never overwrites an existing template).
        $this->db->multi_query(file_get_contents(
            dirname(__DIR__, 3) . '/_database/migrations/057_account_email_templates.sql'));
        do {
            $result = $this->db->store_result();
            if ($result !== false) {
                $result->free();
            }
        } while ($this->db->more_results() && $this->db->next_result());
    }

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
