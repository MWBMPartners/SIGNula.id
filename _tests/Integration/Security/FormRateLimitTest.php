<?php
/**
 * ============================================================================
 * 🧪 Form submission rate limiting (login, register, forgot password, contact)
 * ============================================================================
 *
 * SecurityMiddleware::handleFormSubmission() once called the instance method
 * RateLimiter::checkLimit() as if it were static, which stopped every public
 * form with an HTTP 500. These tests run the real method against the test
 * database.
 *
 * @package    SIGNula\Tests\Integration\Security
 * @see        web/private_html/security/SecurityMiddleware.php
 */

namespace SIGNula\Tests\Integration\Security;

use SIGNula\Tests\DatabaseTestCase;

requireSource('_config/database.php');
requireSource('private_html/utils/ActivityLogger.php');
requireSource('private_html/utils/ErrorLogger.php');
requireSource('private_html/security/RateLimiter.php');
requireSource('private_html/security/SecurityMiddleware.php');

class FormRateLimitTest extends DatabaseTestCase
{
    /** Documentation address (RFC 5737), so no real client shares these rows. */
    private const IP = '203.0.113.77';

    protected function setUp(): void
    {
        parent::setUp();
        $_SERVER['REMOTE_ADDR'] = self::IP;
        // Only the rate limiter is under test here.
        setTestSetting('security.form_protection.enabled', false);
        setTestSetting('security.captcha.provider', 'none');
        $this->clearRows();
    }

    protected function tearDown(): void
    {
        $this->clearRows();
        parent::tearDown();
    }

    private function clearRows(): void
    {
        \Database::query('DELETE FROM tblRateLimits WHERE identifier = ?', [self::IP], 's');
    }

    public function testFirstSubmissionIsAllowedAndCounted(): void
    {
        $result = \SecurityMiddleware::handleFormSubmission('login');

        $this->assertTrue($result['allowed']);
        $row = \Database::fetchOne(
            'SELECT COUNT(*) AS c FROM tblRateLimits WHERE identifier = ? AND endpoint = ?',
            [self::IP, '/login'],
            'ss'
        );
        $this->assertGreaterThan(0, (int) $row['c'], 'The submission must be recorded by the rate limiter');
    }

    public function testRepeatedSubmissionsAreRefused(): void
    {
        // The seeded limit for /login is 5 per minute.
        $last = ['allowed' => true];
        for ($i = 0; $i < 12 && $last['allowed']; $i++) {
            $last = \SecurityMiddleware::handleFormSubmission('login');
            // Rows are keyed on a one-second window; age them so each call counts.
            \Database::query(
                'UPDATE tblRateLimits SET windowStart = windowStart - INTERVAL 2 SECOND
                 WHERE identifier = ? AND isBlocked = 0 ORDER BY windowStart',
                [self::IP],
                's'
            );
        }

        $this->assertFalse($last['allowed'], 'The limit must actually refuse a submission');
        $this->assertStringContainsString('Too many attempts', (string) $last['error']);
    }
}
