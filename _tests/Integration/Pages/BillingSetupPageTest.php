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

    /** Everything the server can see is in order */
    private function setUpBilling(): void
    {
        foreach ([
            'payment.stripe.enabled' => '1', 'payment.stripe.mode' => 'test',
            'payment.stripe.secret_key' => 'sk_test_SECRETVALUE', 'payment.stripe.publishable_key' => 'pk_test_x',
            'payment.stripe.webhook_secret' => 'whsec_SECRETVALUE', 'payment.cron.secret_token' => self::TOKEN,
            'payment.invoice.company_name' => 'Seller Ltd', 'payment.invoice.contact_email' => 'help@example.com',
            'payment.invoice.company_address' => '{"line1":"1 High Street","postcode":"LS1 1AA"}',
            'payment.tax_enabled' => '0', 'app.url' => 'https://signula.test',
            'email.provider' => 'smtp', 'email.smtp.host' => '127.0.0.1', 'email.smtp.username' => 'x',
            'email.smtp.password' => 'x', 'email.smtp.from_email' => 'noreply@example.org',
        ] as $key => $value) {
            $this->setting($key, $value);
        }
        $now = gmdate('Y-m-d H:i:s');
        foreach (['last_run.billing', 'previous_run.billing', 'last_run.billing_clean', 'last_run.email_queue',
            'last_run.maintenance', 'last_run.compliance'] as $key) {
            $this->setting('cron.' . $key, $now);
        }
    }

    /** title => state, as the page shows them */
    private function page(): array
    {
        $answer = $this->http('GET', '/admin/payments/setup');
        $this->assertSame(200, $answer['status'], $answer['body']);
        foreach (['SECRETVALUE', self::TOKEN] as $secret) {
            $this->assertStringNotContainsString($secret, $answer['body']);
        }
        preg_match_all('#<span class="badge[^"]*">([^<]+)</span>\s*<strong>(.*?)</strong>\s*<div>(.*?)</div>#s',
            $answer['body'], $rows, PREG_SET_ORDER);
        $items = [];
        foreach ($rows as [, $state, $title, $detail]) {
            $items[html_entity_decode($title, ENT_QUOTES)] = [$state, html_entity_decode($detail, ENT_QUOTES)];
        }
        preg_match('#role="status">\s*<strong>([^<]+)#', $answer['body'], $headline);
        $items['headline'] = ['', trim($headline[1] ?? '')];

        return $items;
    }

    private function assertState(string $state, string $title, array $page): void
    {
        $this->assertArrayHasKey($title, $page, implode(' | ', array_keys($page)));
        $this->assertSame($state, $page[$title][0], $title . ': ' . $page[$title][1]);
    }

    private function message(bool $live, string $version = '2025-02-24.acacia'): void
    {
        $this->sql("INSERT INTO tblInboundWebhooks (provider, eventType, eventID, payload, verified, status, ipAddress)
            VALUES ('stripe', 'invoice.paid', ?, ?, 1, 'processed', '127.0.0.1')",
            ['evt_' . bin2hex(random_bytes(4)), json_encode(['livemode' => $live, 'api_version' => $version])]);
    }

    public function testOnlyAnActiveGlobalAdministratorSeesThePage(): void
    {
        $this->assertNotSame(200, $this->http('GET', '/admin/payments/setup')['status']);
        $this->login($this->user()['userID']);
        $this->assertSame(403, $this->http('GET', '/admin/payments/setup')['status']);
        $this->login($this->user(['isSuperAdmin' => 1])['userID']);
        $this->assertSame(200, $this->http('GET', '/admin/payments/setup')['status']);
    }

    public function testASiteInOrderHasNothingTheServerCanFault(): void
    {
        $this->setUpBilling();
        $this->sql('DELETE FROM tblInboundWebhooks');
        $this->message(false);
        $this->login($this->user(['isSuperAdmin' => 1])['userID']);
        $page = $this->page();
        $this->assertStringStartsWith('Nothing the site can detect is missing;', $page['headline'][1], print_r($page, true));
        foreach (['Database holds what billing needs', 'Ways to pay', 'Stripe keys match test mode',
            'Messages from Stripe arrive', 'The billing job is running', 'The seller is named', 'Paid plans on sale'] as $title) {
            $this->assertState('OK', $title, $page);
        }
        $this->assertState('Check yourself', 'No real money can be taken', $page);
        $this->assertState('Check yourself', 'VAT is off', $page);
        $this->assertStringContainsString('https://signula.test/webhooks/stripe',
            $page['The site address is "https://signula.test" (app.url)'][1]);
    }

    public function testWhatIsMissingIsSaid(): void
    {
        $this->setUpBilling();
        $this->sql('DELETE FROM tblInboundWebhooks');
        $this->login($this->user(['isSuperAdmin' => 1])['userID']);
        // A live message does not count in test mode
        $this->message(true);
        $this->assertState('Check yourself', 'No test message from Stripe yet', $this->page());

        // Live mode with test keys and the guard on; one run only; nobody named
        $this->setting('payment.stripe.mode', 'live');
        $this->setting('app.url', 'http://signula.test');
        $this->setting('payment.invoice.company_name', '');
        $this->sql("DELETE FROM tblSettings WHERE settingKey = 'cron.previous_run.billing'");
        $page = $this->page();
        $this->assertStringStartsWith('Not ready:', $page['headline'][1]);
        $this->assertState('Must be fixed', 'Stripe keys need attention', $page);
        $this->assertState('Must be fixed', 'Real payments are blocked', $page);
        $this->assertState('Must be fixed', 'The seller is not fully named', $page);
        $this->assertState('Must be fixed', 'The site address (app.url) does not start https://', $page);
        $this->assertState('Check yourself', 'The billing job has run once lately', $page);

        // The admin "process now" button's record is not the job's
        $this->sql("DELETE FROM tblSettings WHERE settingKey = 'cron.last_run.billing'");
        $this->setting('billing.last_cron_run', date('Y-m-d H:i:s'));
        $this->assertState('Must be fixed', 'The billing job has never run', $this->page());
        $this->setting('cron.last_run.billing', gmdate('Y-m-d H:i:s'));
        $this->setting('cron.last_run.billing_clean', '2020-01-01 00:00:00');
        $this->assertState('Must be fixed', 'A step of the billing job failed', $this->page());

        $this->setting('payment.stripe.enabled', '0');
        $this->assertState('Must be fixed', 'No way to pay is ready', $this->page());
    }

    public function testAnUpdateRecordedAsAppliedButMissingIsCaught(): void
    {
        $this->setUpBilling();
        $this->login($this->user(['isSuperAdmin' => 1])['userID']);
        $this->sql('RENAME TABLE tblPlanNotices TO tblPlanNotices_away');
        try {
            $page = $this->page();
        } finally {
            $this->sql('RENAME TABLE tblPlanNotices_away TO tblPlanNotices');
        }
        $this->assertState('Must be fixed', 'Database is missing parts of billing', $page);
        $this->assertStringContainsString('tblPlanNotices.noticeID', $page['Database is missing parts of billing'][1]);
    }

    public function testPayPalAndVatSwitchedOnAreChecked(): void
    {
        $this->setUpBilling();
        $this->setting('payment.paypal.enabled', '1');
        foreach (['client_id', 'client_secret', 'webhook_id'] as $key) {
            $this->setting('payment.paypal.' . $key, '');
        }
        $this->setting('payment.tax_enabled', '1');
        $this->setting('payment.invoice.vat_number', '');
        $this->setting('payment.price_listing', 'exclusive');
        $this->login($this->user(['isSuperAdmin' => 1])['userID']);
        $page = $this->page();
        $this->assertState('Must be fixed', 'Ways to pay', $page);
        $this->assertState('Must be fixed', 'PayPal is not filled in', $page);
        $this->assertState('Must be fixed', 'VAT is switched on but not complete', $page);
        $this->assertState('Check yourself', 'Prices are listed before VAT', $page);
        $this->assertState('Check yourself', 'PayPal or cryptocurrency is on with VAT', $page);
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
