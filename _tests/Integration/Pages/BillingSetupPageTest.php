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
requireSource('private_html/payments/StripeProvider.php');
requireSource('private_html/payments/PayPalProvider.php');

class BillingSetupPageTest extends PageTestCase
{
    private const TOKEN = 'cron-token-for-tests';

    protected function setUp(): void
    {
        parent::setUp();
        $this->sql("DELETE FROM tblSettings WHERE settingKey LIKE 'cron.%'");
    }

    /** @var int[] plans other tests left on sale, set aside while these run */
    private array $leftOver = [];

    protected function tearDown(): void
    {
        foreach ($this->leftOver as $tierID) {
            $this->sql('UPDATE tblSubscriptionTiers SET isActive = 1 WHERE tierID = ?', [$tierID]);
        }
        parent::tearDown();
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
            'payment.tax_enabled' => '0', 'app.url' => 'https://signula.test', 'entitlements.log_only' => 'false',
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
        // Their plans have no limits recorded, which this page rightly blocks on
        $this->leftOver = array_column($this->sql("SELECT tierID FROM tblSubscriptionTiers WHERE isActive = 1
             AND tierSlug NOT IN ('free', 'basic', 'premium', 'pro')"), 'tierID');
        foreach ($this->leftOver as $tierID) {
            $this->sql('UPDATE tblSubscriptionTiers SET isActive = 0 WHERE tierID = ?', [$tierID]);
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
        return $this->rows($answer['body']);
    }

    private function rows(string $body): array
    {
        preg_match_all('#<span class="badge[^"]*">([^<]+)</span>\s*<strong>(.*?)</strong>\s*<div>(.*?)</div>#s',
            $body, $rows, PREG_SET_ORDER);
        $items = [];
        foreach ($rows as [, $state, $title, $detail]) {
            $items[html_entity_decode($title, ENT_QUOTES)] = [$state, html_entity_decode($detail, ENT_QUOTES)];
        }
        preg_match('#role="status">\s*<strong>([^<]+)#', $body, $headline);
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

    public function testPlanLimitsMustBeEnforcedAndRecorded(): void
    {
        $this->setUpBilling();
        $this->login($this->user(['isSuperAdmin' => 1])['userID']);
        $this->assertState('OK', 'Plan limits are enforced', $this->page());

        $this->setting('entitlements.log_only', 'true');
        $this->assertState('Must be fixed', 'Plan limits are only being watched', $this->page());

        $rows = "FROM tblRateLimitConfig WHERE identifierType = 'api_key' AND endpoint = 'global' AND tier = 'basic'";
        $before = $this->sql("SELECT * {$rows}")[0];
        $this->sql("DELETE {$rows}");
        try {
            $this->assertState('Must be fixed', 'A plan on sale has no limits recorded', $this->page());
        } finally {
            $this->insertRecord('tblRateLimitConfig', $before);
        }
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

    private static $standIn = null;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        // Stands in for both providers' webhook settings; answers what answer.json says
        file_put_contents(self::$web . '/fake_provider.php', <<<'PHP'
<?php
header("Content-Type: application/json");
$say = json_decode((string) @file_get_contents(__DIR__ . "/answer.json"), true);
if (str_ends_with($_SERVER["REQUEST_URI"], "/v1/oauth2/token")) {
    http_response_code($say["tokenCode"] ?? 200);
    if (($say["tokenCode"] ?? 200) !== 200) {
        echo json_encode(["error" => "nope"]);
        return;
    }
    echo json_encode(["access_token" => "t", "expires_in" => 3600]);
    return;
}
http_response_code($say["code"] ?? 500);
echo json_encode($say["body"] ?? []);
PHP);
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr(stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);
        self::$standIn = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$port}", self::$web . '/fake_provider.php'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        for ($i = 0; $i < 100 && !@fsockopen('127.0.0.1', $port); $i++) {
            usleep(50000);
        }
        foreach (['StripeProvider' => 'https://api.stripe.com', 'PayPalProvider' => 'https://api-m.sandbox.paypal.com'] as $class => $real) {
            $file = self::$web . "/private_html/payments/{$class}.php";
            $source = (string) file_get_contents($file);
            $changed = str_replace("'{$real}", "'http://127.0.0.1:{$port}", $source);
            self::assertNotSame($source, $changed, $class);
            file_put_contents($file, $changed);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$standIn) {
            proc_terminate(self::$standIn);
            proc_close(self::$standIn);
        }
        parent::tearDownAfterClass();
    }

    private function providerSays(int $code, array $body, int $tokenCode = 200): void
    {
        file_put_contents(self::$web . '/answer.json', json_encode(compact('code', 'body', 'tokenCode')));
    }

    private function askNow(): array
    {
        $answer = $this->post('/admin/payments/setup', ['action' => 'ask']);
        $this->assertSame(200, $answer['status']);

        return $this->rows($answer['body']);
    }

    /** A Stripe endpoint as it should be */
    private function endpoint(array $change = []): array
    {
        return ['data' => [$change + ['url' => 'https://signula.test/webhooks/stripe', 'status' => 'enabled',
            'livemode' => false, 'api_version' => \StripeProvider::API_VERSION,
            'enabled_events' => \StripeProvider::WEBHOOK_EVENTS]]];
    }

    public function testAskingStripe(): void
    {
        $this->setUpBilling();
        $this->login($this->user(['isSuperAdmin' => 1])['userID']);

        $this->providerSays(200, $this->endpoint());
        $this->assertArrayNotHasKey("Stripe's webhook endpoint is right", $this->page(), 'not asked on a plain load');
        $this->assertState('OK', "Stripe's webhook endpoint is right", $this->askNow());

        foreach ([
            'It is switched off' => ['status' => 'disabled'],
            'not a test mode endpoint' => ['livemode' => true],
            'Its API version is 2020-08-27' => ['api_version' => '2020-08-27'],
            'does not send: refund.failed' => ['enabled_events' => array_slice(\StripeProvider::WEBHOOK_EVENTS, 0, -1)],
        ] as $words => $change) {
            $this->providerSays(200, $this->endpoint($change));
            $page = $this->askNow();
            $this->assertState('Must be fixed', "Stripe's webhook endpoint needs attention", $page);
            $this->assertStringContainsString($words, $page["Stripe's webhook endpoint needs attention"][1]);
        }
        $this->providerSays(200, $this->endpoint(['url' => 'https://other.test/webhooks/stripe']));
        $this->assertState('Must be fixed', 'Stripe has no webhook endpoint for this site', $this->askNow());
        $this->providerSays(401, ['error' => ['message' => 'bad key']]);
        $this->assertState('Must be fixed', 'Stripe did not accept the secret key', $this->askNow());
        $this->providerSays(403, ['error' => ['message' => 'no']]);
        $this->assertState('Check yourself', 'This Stripe key may not read the webhook settings', $this->askNow());
        $this->providerSays(500, ['error' => ['message' => 'no']]);
        $this->assertState('Check yourself', 'Stripe could not be asked', $this->askNow());

        $answer = $this->http('POST', '/admin/payments/setup', ['csrf_token' => 'nope']);
        $this->assertStringContainsString('Nothing was done', $answer['body']);
    }

    public function testAskingPayPal(): void
    {
        $this->setUpBilling();
        $this->setting('payment.stripe.enabled', '0');
        foreach (['enabled' => '1', 'mode' => 'sandbox', 'client_id' => 'id', 'client_secret' => 'SECRETVALUE',
            'webhook_id' => 'WH-1'] as $key => $value) {
            $this->setting('payment.paypal.' . $key, $value);
        }
        $this->login($this->user(['isSuperAdmin' => 1])['userID']);
        $names = array_map(static fn (string $n): array => ['name' => $n], \PayPalProvider::WEBHOOK_EVENTS);

        $this->providerSays(200, ['url' => 'https://signula.test/webhooks/paypal', 'event_types' => $names]);
        $this->assertState('OK', "PayPal's webhook is right", $this->askNow());
        $this->providerSays(200, ['url' => 'https://signula.test/webhooks/paypal', 'event_types' => array_slice($names, 1)]);
        $this->assertState('Must be fixed', "PayPal's webhook needs attention", $this->askNow());
        $this->providerSays(404, ['name' => 'INVALID_RESOURCE_ID']);
        $this->assertState('Must be fixed', 'PayPal has no webhook with this id', $this->askNow());
        $this->providerSays(200, [], 401);
        $this->assertState('Must be fixed', 'PayPal did not accept the sign-in', $this->askNow());
        $this->providerSays(200, [], 503);
        $this->assertState('Check yourself', 'PayPal could not be asked', $this->askNow());
    }

    /** The one list of Stripe messages: the handler acts on each, and the guide asks for the same */
    public function testTheStripeEventListMatchesTheHandlerAndTheGuide(): void
    {
        $provider = (string) file_get_contents(PROJECT_ROOT . '/web/private_html/payments/StripeProvider.php');
        $handler = substr($provider, (int) strpos($provider, 'function handleWebhookEvent('));
        $handler = substr($handler, 0, (int) strpos($handler, 'default:'));
        preg_match_all("/case '([a-z_.]+)':/", $handler, $cases);
        // invoice.payment_succeeded says the same as invoice.paid; one of the two is enough
        $this->assertEqualsCanonicalizing(\StripeProvider::WEBHOOK_EVENTS,
            array_values(array_diff($cases[1], ['invoice.payment_succeeded'])));

        $guide = (string) file_get_contents(PROJECT_ROOT . '/_docs/setup/BILLING_SETUP.md');
        preg_match('/- Stripe events to send:(.*?)\n- /s', $guide, $list);
        preg_match_all('/`([a-z_.]+)`/', $list[1] ?? '', $listed);
        $this->assertEqualsCanonicalizing(\StripeProvider::WEBHOOK_EVENTS, $listed[1]);
    }

    private function guard(): string
    {
        return (string) $this->value("SELECT settingValue FROM tblSettings WHERE settingKey = 'billing.test_mode_guard'");
    }

    public function testRealPaymentsAreAllowedOnlyWhenNothingDetectedIsLeft(): void
    {
        $this->setUpBilling();
        $this->setting('billing.test_mode_guard', '1');
        $this->login($this->user(['isSuperAdmin' => 1])['userID']);
        $allow = fn (): string => $this->post('/admin/payments/setup', ['action' => 'allow'])['body'];

        $this->providerSays(200, $this->endpoint(['livemode' => true]));
        // Test mode: nothing live has been looked at
        $this->assertStringContainsString('Change to live keys', $allow());
        $this->assertSame('1', $this->guard());

        // Live, with one thing to fix
        $this->setting('payment.stripe.mode', 'live');
        $this->setting('payment.stripe.secret_key', 'sk_live_SECRETVALUE');
        $this->setting('payment.stripe.publishable_key', 'pk_live_x');
        $this->setting('payment.invoice.company_name', '');
        $this->assertStringContainsString('Real payments are still blocked. 1 thing(s)', $allow());
        $this->assertSame('1', $this->guard());
        $this->assertStringNotContainsString('value="allow"', $this->http('GET', '/admin/payments/setup')['body']);

        // Put right
        $this->setting('payment.invoice.company_name', 'Seller Ltd');
        $this->assertState('Must be fixed', 'Real payments are blocked', $this->page());
        $bad = $this->http('POST', '/admin/payments/setup', ['action' => 'allow', 'csrf_token' => 'nope']);
        $this->assertStringContainsString('Nothing was done', $bad['body']);
        $this->assertSame('1', $this->guard());
        $this->assertStringContainsString('value="allow"', $this->http('GET', '/admin/payments/setup')['body']);

        // What Stripe answers counts, although the page does not ask on loading
        foreach ([[200, ['data' => []]], [401, ['error' => ['message' => 'bad key']]]] as [$code, $body]) {
            $this->providerSays($code, $body);
            $refused = $allow();
            $this->assertStringContainsString('Real payments are still blocked', $refused);
            $this->assertStringNotContainsString('value="allow"', $refused);
            $this->assertStringStartsWith('Not ready:', $this->rows($refused)['headline'][1]);
            $this->assertSame('1', $this->guard());
        }
        $this->providerSays(200, $this->endpoint(['livemode' => true]));
        $allow();
        $this->assertSame('0', $this->guard());
        $this->assertState('OK', 'Real money can be taken', $this->page());

        // Back again, even with faults
        $this->setting('payment.invoice.company_name', '');
        $this->post('/admin/payments/setup', ['action' => 'block']);
        $this->assertSame('1', $this->guard());

        $this->login($this->user()['userID'], 'two');
        $this->assertSame(403, $this->post('/admin/payments/setup', ['action' => 'block'], 'two')['status']);
    }

    public function testTheSettingsEditorCannotChangeTheBlockOnRealPayments(): void
    {
        $this->setting('billing.test_mode_guard', '1');
        $this->login($this->user(['isSuperAdmin' => 1])['userID']);
        preg_match('/name="csrf_token" value="([^"]+)"/', $this->http('GET', '/admin/payments/setup')['body'], $token);
        $id = $this->value("SELECT settingID FROM tblSettings WHERE settingKey = 'billing.test_mode_guard'");
        foreach ([
            ['action' => 'update_setting', 'settingID' => $id, 'value' => '0'],
            ['action' => 'delete_setting', 'settingID' => $id],
            ['action' => 'create_setting', 'key' => 'Billing.Test_Mode_Guard', 'value' => '0', 'category' => 'billing'],
        ] as $body) {
            $answer = $this->http('POST', '/admin/api/settings-actions',
                json_encode($body + ['csrf_token' => $token[1]]));
            $this->assertStringContainsString('billing setup page', $answer['body'], $body['action']);
            $this->assertSame('1', $this->guard(), $body['action']);
        }
    }

    public function testCryptocurrencyIsRealMoney(): void
    {
        $this->setUpBilling();
        $this->setting('billing.test_mode_guard', '1');
        $this->setting('payment.stripe.enabled', '0');
        $this->setting('payment.crypto.enabled', '1');
        $this->setting('payment.crypto.api_key', 'SECRETVALUE');
        $this->login($this->user(['isSuperAdmin' => 1])['userID']);
        $page = $this->page();
        $this->assertState('Must be fixed', 'Real payments are blocked', $page);
        $this->assertArrayNotHasKey('No real money can be taken', $page);
    }

    public function testMoreFaultsAreSeen(): void
    {
        $this->setUpBilling();
        $admin = $this->user(['isSuperAdmin' => 1])['userID'];
        $this->login($admin);

        $this->setting('cron.last_run.billing', gmdate('Y-m-d H:i:s', time() - 4 * 3600));
        $this->assertState('Must be fixed', 'The billing job has not run for over 3 hours', $this->page());

        $tier = $this->sql("SELECT tierID, monthlyPrice FROM tblSubscriptionTiers
            WHERE isActive = 1 AND isCustom = 0 AND monthlyPrice > 0 LIMIT 1")[0];
        $this->sql('UPDATE tblSubscriptionTiers SET monthlyPrice = 0.10 WHERE tierID = ?', [$tier['tierID']]);
        try {
            $this->assertState('Must be fixed', 'A price is too small for a card payment', $this->page());
        } finally {
            $this->sql('UPDATE tblSubscriptionTiers SET monthlyPrice = ? WHERE tierID = ?',
                [$tier['monthlyPrice'], $tier['tierID']]);
        }

        $this->sql("INSERT INTO tblActivityLog (activityType, activityCategory, severity, description, ipAddress)
            VALUES ('payment_without_plan', 'payment', 'critical', 'test', '127.0.0.1')");
        $this->assertState('Check yourself', 'Things are waiting for a person', $this->page());

        $this->sql('RENAME TABLE tblInboundWebhooks TO tblInboundWebhooks_away');
        try {
            $page = $this->page();
        } finally {
            $this->sql('RENAME TABLE tblInboundWebhooks_away TO tblInboundWebhooks');
        }
        $this->assertState('Must be fixed', 'Messages from Stripe: could not be checked', $page);

        $this->sql("UPDATE tblUsers SET accountStatus = 'suspended' WHERE userID = ?", [$admin]);
        $this->assertNotSame(200, $this->http('GET', '/admin/payments/setup')['status']);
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
