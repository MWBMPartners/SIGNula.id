<?php
/**
 * ============================================================================
 * 🧪 The billing job's record of its runs, and /admin/payments/setup (#220)
 * ============================================================================
 *
 * @package SIGNula\Tests\Integration\Pages
 */

namespace SIGNula\Tests\Integration\Pages;

require_once __DIR__ . '/PageTestCase.php';

class BillingSetupPageTest extends PageTestCase
{
    private const TOKEN = 'cron-token-for-tests';

    protected function setUp(): void
    {
        parent::setUp();
        $this->sql("DELETE FROM tblSettings WHERE settingKey LIKE 'cron.%'");
    }

    private function runJob(): array
    {
        $this->setting('payment.cron.secret_token', self::TOKEN);
        $answer = $this->http('GET', '/cron/billing?token=' . self::TOKEN);
        $this->assertSame(200, $answer['status'], $answer['body']);

        return json_decode($answer['body'], true);
    }

    private function ran(string $key): ?string
    {
        return $this->value('SELECT settingValue FROM tblSettings WHERE settingKey = ?', ['cron.' . $key]);
    }

    public function testTheBillingJobRecordsThisRunAndTheOneBefore(): void
    {
        $this->runJob();
        $this->assertNotNull($this->ran('last_run.billing'));
        $this->assertNotNull($this->ran('last_run.billing_clean'));
        $this->assertNull($this->ran('previous_run.billing'));

        $this->sql("UPDATE tblSettings SET settingValue = '2020-01-01 00:00:00' WHERE settingKey = 'cron.last_run.billing'");
        $this->runJob();
        $this->assertSame('2020-01-01 00:00:00', $this->ran('previous_run.billing'));
        $this->assertGreaterThan('2020-01-01 00:00:00', $this->ran('last_run.billing'));
    }

    public function testARunWithAFailedStepIsNotRecordedAsClean(): void
    {
        $this->sql('RENAME TABLE tblWithdrawals TO tblWithdrawals_away');
        try {
            $this->assertNull($this->runJob()['withdrawals']);
        } finally {
            $this->sql('RENAME TABLE tblWithdrawals_away TO tblWithdrawals');
        }
        $this->assertNotNull($this->ran('last_run.billing'));
        $this->assertNull($this->ran('last_run.billing_clean'));
    }
}
