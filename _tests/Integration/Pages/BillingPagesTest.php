<?php
/**
 * ============================================================================
 * 🧪 The billing page and stopping payments (#220 step 6)
 * ============================================================================
 *
 * Against stand-in PayPal and Stripe (state kept in files). The pages, the
 * billing job, account deletion and the administrator's cancel are the real
 * ones. The stand-ins follow the published SDK types (request paths, statuses,
 * cancel_at_period_end); they are no proof of how the real services behave.
 *
 * @package SIGNula\Tests\Integration\Pages
 */

namespace SIGNula\Tests\Integration\Pages;

require_once __DIR__ . '/PageTestCase.php';

// For the one late payment recorded directly
requireSource('private_html/utils/ActivityLogger.php');
requireSource('private_html/payments/InvalidSubscriptionTransitionException.php');
requireSource('private_html/payments/SubscriptionStateMachine.php');
requireSource('private_html/payments/InvoiceManager.php');
requireSource('private_html/payments/PaymentManager.php');

class BillingPagesTest extends PageTestCase
{
    private static $providers = null;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        file_put_contents(self::$web . '/fake_providers.php', <<<'PHP'
<?php
$uri = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);
$method = $_SERVER["REQUEST_METHOD"];
$raw = file_get_contents("php://input");
$dir = __DIR__ . "/fake";
@mkdir($dir);
$mode = (string) @file_get_contents("$dir/mode");
$stripe = str_starts_with($uri, "/v1/checkout/sessions") || str_starts_with($uri, "/v1/subscriptions/");
if ($stripe) { parse_str($raw, $body); } else { $body = json_decode($raw, true) ?? []; }
header("Content-Type: application/json");
if (str_contains($uri, "oauth2/token")) { echo json_encode(["access_token" => "t", "expires_in" => 3600]); exit; }
file_put_contents("$dir/log", json_encode([$method, $uri, $body]) . "\n", FILE_APPEND);
if ($uri === "/v1/checkout/sessions") {
    echo json_encode(["id" => "cs_1", "url" => "https://example.com/stripe-pay"]);
} elseif (preg_match("#^/v1/billing/subscriptions/([^/]+)(/(cancel|suspend|activate))?$#", $uri, $m)) {
    $file = "$dir/" . $m[1];
    if ($mode === "down") { http_response_code(500); echo "{}"; exit; }
    if (!is_file($file)) { http_response_code(404); echo "{}"; exit; }
    $sub = json_decode(file_get_contents($file), true);
    if (empty($m[3])) { echo json_encode($sub); exit; }
    if ($mode === "refuse" || $sub["status"] === "CANCELLED") { http_response_code(422); echo "{}"; exit; }
    $sub["status"] = ["cancel" => "CANCELLED", "suspend" => "SUSPENDED", "activate" => "ACTIVE"][$m[3]];
    file_put_contents($file, json_encode($sub));
    http_response_code(204);
} elseif (preg_match("#^/v1/subscriptions/([^/]+)$#", $uri, $m)) {
    $file = "$dir/" . $m[1];
    if ($mode === "down") { http_response_code(500); echo json_encode(["error" => ["message" => "down"]]); exit; }
    if (!is_file($file)) { http_response_code(404); echo json_encode(["error" => ["message" => "none"]]); exit; }
    $sub = json_decode(file_get_contents($file), true);
    if ($method !== "GET") {
        if ($mode === "refuse" || $sub["status"] === "canceled") {
            http_response_code(400); echo json_encode(["error" => ["message" => "no"]]); exit;
        }
        if ($method === "DELETE") { $sub["status"] = "canceled"; }
        else { $sub["cancel_at_period_end"] = ($body["cancel_at_period_end"] ?? "") === "true"; }
        file_put_contents($file, json_encode($sub));
    }
    echo json_encode($sub);
} else {
    http_response_code(404);
    echo "{}";
}
PHP);
        // Account deletion has no page a test can reach without the job's timing
        file_put_contents(self::$web . '/public_html/delete_driver.php', <<<'PHP'
<?php
require_once dirname(__DIR__) . '/_config/config.php';
require_once SIGNULA_ROOT . '/private_html/auth/AccountManager.php';
var_export(AccountManager::permanentlyDeleteAccount((int) $_GET['uid']));
PHP);

        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr(stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);
        self::$providers = proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:{$port}", self::$web . '/fake_providers.php'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes
        );
        for ($i = 0; $i < 100 && !@fsockopen('127.0.0.1', $port); $i++) {
            usleep(50000);
        }
        // Point the served copy (never the source) at the stand-ins
        foreach ([['PayPalProvider', 'return self::SANDBOX_BASE_URL;', "return 'http://127.0.0.1:{$port}';"],
            ['PayPalProvider', 'return self::LIVE_BASE_URL;', "return 'http://127.0.0.1:{$port}';"],
            ['StripeProvider', "'https://api.stripe.com/v1/'", "'http://127.0.0.1:{$port}/v1/'"]] as [$class, $from, $to]) {
            $file = self::$web . "/private_html/payments/{$class}.php";
            $source = (string) file_get_contents($file);
            $changed = str_replace($from, $to, $source);
            self::assertNotSame($source, $changed);
            file_put_contents($file, $changed);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$providers) {
            proc_terminate(self::$providers);
            proc_close(self::$providers);
            self::$providers = null;
        }
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        $this->truncateTables = array_merge($this->truncateTables, ['tblPayments', 'tblSubscriptions', 'tblBillingAttempts',
            'tblInvoices', 'tblBillingSchedule', 'tblEmailQueue', 'tblRenewalChoices', 'tblInboundWebhooks']);
        parent::setUp();
        exec('rm -rf ' . escapeshellarg(self::$web . '/fake'));
        mkdir(self::$web . '/fake');
        foreach (['payment.paypal.client_id', 'payment.paypal.client_secret', 'payment.stripe.secret_key'] as $key) {
            $this->setting($key, \SecurityUtils::encrypt('test_value'));
            $this->sql('UPDATE tblSettings SET isSensitive = 1 WHERE settingKey = ?', [$key]);
        }
        foreach (['payment.paypal.mode' => 'sandbox', 'payment.paypal.enabled' => '1', 'payment.stripe.mode' => 'test',
            'payment.stripe.enabled' => '1', 'payment.cron.secret_token' => 'job-token'] as $key => $value) {
            $this->setting($key, $value);
            $this->sql('UPDATE tblSettings SET isSensitive = 0 WHERE settingKey = ?', [$key]);
        }
    }

    // ------------------------------------------------------------------ helpers

    private function tier(): int
    {
        $id = (int) $this->value("SELECT tierID FROM tblSubscriptionTiers WHERE tierSlug = 'bill-test'");
        return $id ?: $this->insertRecord('tblSubscriptionTiers', ['tierName' => 'Bill test', 'tierSlug' => 'bill-test',
            'monthlyPrice' => '10.00', 'yearlyPrice' => '100.00', 'currency' => 'GBP', 'features' => '[]', 'isActive' => 1]);
    }

    private static function day(string $when): string
    {
        return gmdate('Y-m-d', strtotime($when));
    }

    /** A signed-in customer with a plan, and the same subscription at the stand-in */
    private function customer(string $provider = 'paypal', array $plan = [], array $there = [], ?string $id = null): array
    {
        static $n = 0;
        $id ??= ($provider === 'stripe' ? 'sub_' : 'I-') . (++$n);
        $user = $this->user()['userID'];
        $subscriptionID = $this->insertRecord('tblSubscriptions', $plan + ['userID' => $user, 'tierID' => $this->tier(),
            'subscriptionStatus' => 'active', 'billingCycle' => 'monthly', 'amount' => '12.00', 'currency' => 'GBP',
            'paymentMethod' => $provider, 'paymentProviderSubscriptionID' => $id, 'startDate' => self::day('-10 days'),
            'currentPeriodStart' => self::day('-10 days'), 'currentPeriodEnd' => self::day('+20 days'),
            'nextBillingDate' => self::day('+20 days'), 'autoRenew' => 1]);
        $this->atProvider($id, $there + ($provider === 'stripe'
            ? ['id' => $id, 'status' => 'active', 'cancel_at_period_end' => false, 'items' => ['data' => [[
                'current_period_end' => strtotime('+20 days'), 'price' => ['unit_amount' => 1000, 'currency' => 'gbp']]]]]
            : ['id' => $id, 'status' => 'ACTIVE', 'billing_info' => []]));
        $this->login($user);
        return ['user' => $user, 'plan' => $subscriptionID, 'id' => $id];
    }

    private function atProvider(string $id, array $changes): void
    {
        $file = self::$web . "/fake/{$id}";
        $now = is_file($file) ? json_decode(file_get_contents($file), true) : [];
        file_put_contents($file, json_encode(array_merge($now, $changes)));
    }

    private function there(string $id): array
    {
        return json_decode(file_get_contents(self::$web . "/fake/{$id}"), true);
    }

    private function mode(string $mode): void
    {
        file_put_contents(self::$web . '/fake/mode', $mode);
    }

    /** The changes asked of the stand-ins: everything but reads */
    private function sent(): array
    {
        $log = @file(self::$web . '/fake/log') ?: [];
        return array_values(array_filter(array_map(static fn (string $l) => json_decode($l, true), $log),
            static fn (array $r): bool => $r[0] !== 'GET'));
    }

    private function row(int $subscriptionID): array
    {
        return $this->sql('SELECT * FROM tblSubscriptions WHERE subscriptionID = ?', [$subscriptionID])[0];
    }

    /** [autoRenew, status, asked, confirmed stopped] */
    private function state(int $subscriptionID): array
    {
        $r = $this->row($subscriptionID);
        return [(int) $r['autoRenew'], $r['subscriptionStatus'], $r['providerStopAsked'], $r['providerStoppedAt'] !== null];
    }

    private function billing(string $query = ''): string
    {
        $answer = $this->http('GET', '/settings/billing' . $query);
        $this->assertSame(200, $answer['status'], $answer['body']);
        return $answer['body'];
    }

    /** Press a button and return the page it lands on */
    private function press(string $action, int $subscriptionID, array $more = []): string
    {
        $answer = $this->post('/settings/billing', $more + ['action' => $action, 'subscriptionID' => $subscriptionID]);
        $this->assertSame([302, '/settings/billing'], [$answer['status'], $answer['location']], $answer['body']);
        return $this->billing();
    }

    private function agreed(string $page): string
    {
        $this->assertSame(1, preg_match('/name="agreed" value="([0-9a-f]{32})"/', $page, $m), 'no button to turn renewal on');
        return $m[1];
    }

    private static function hasButton(string $page, string $action): bool
    {
        return str_contains($page, 'name="action" value="' . $action . '"');
    }

    private function job(): array
    {
        $answer = $this->http('GET', '/cron/billing?token=job-token', browser: 'job');
        $this->assertSame(200, $answer['status'], $answer['body']);
        return json_decode($answer['body'], true);
    }

    private function deleteAccount(int $userID): void
    {
        $this->assertSame('true', $this->http('GET', "/delete_driver?uid={$userID}", browser: 'job')['body']);
    }

    // ------------------------------------------------------------------ the page

    public function testOnlyASignedInPersonGetsThePageAndTheEmailAddressLeadsThere(): void
    {
        $answer = $this->http('GET', '/settings/billing', browser: 'guest');
        $this->assertSame(302, $answer['status']);
        $this->assertStringStartsWith('/login', $answer['location']);

        $answer = $this->http('GET', '/account/billing', browser: 'guest');
        $this->assertSame([302, '/settings/billing'], [$answer['status'], $answer['location']]);
    }

    public function testARenewingPlanShowsItsPriceNextPaymentAndHistory(): void
    {
        $c = $this->customer('paypal', [], ['billing_info' => ['next_billing_time' => self::day('+21 days') . 'T00:00:00Z']]);
        $this->insertRecord('tblPayments', ['userID' => $c['user'], 'subscriptionID' => $c['plan'], 'amount' => '12.00',
            'netAmount' => '12.00', 'currency' => 'GBP', 'paymentMethod' => 'paypal', 'paymentProvider' => 'paypal',
            'status' => 'completed', 'ipAddress' => '127.0.0.1', 'invoiceNumber' => 'INV-77', 'description' => 'First payment']);
        $page = $this->billing();
        foreach (['Bill test', '£12.00 every month', 'Renews automatically.', gmdate('j F Y', strtotime('+21 days')),
            'INV-77', 'First payment'] as $words) {
            $this->assertStringContainsString($words, $page);
        }
        $this->assertTrue(self::hasButton($page, 'off'));
        $this->assertFalse(self::hasButton($page, 'on'));
        $this->assertStringContainsString('?confirm=cancel', $page);
        $this->assertSame([], $this->sent(), 'looking changes nothing at the provider');
    }

    public function testAOneOffPlanSaysItCannotBeSwitchedToRenew(): void
    {
        $c = $this->customer('paypal', ['autoRenew' => 0, 'paymentProviderSubscriptionID' => null]);
        $page = $this->billing();
        $this->assertStringContainsString('cannot be switched to renew without a new agreement', $page);
        foreach (['off', 'on', 'cancel'] as $action) {
            $this->assertFalse(self::hasButton($page, $action));
        }
        $page = $this->press('off', $c['plan']);
        $this->assertStringContainsString('nothing to stop', $page);
        $this->assertSame(0, (int) $this->value('SELECT COUNT(*) FROM tblRenewalChoices'));
    }

    // ------------------------------------------------------------------ off and on

    public function testOffSuspendsAtPayPalKeepsThePaidTimeAndIsRecorded(): void
    {
        $c = $this->customer();
        $page = $this->press('off', $c['plan']);

        $this->assertSame('SUSPENDED', $this->there($c['id'])['status']);
        $this->assertSame([0, 'active', null, false], $this->state($c['plan']));
        $this->assertSame(self::day('+20 days'), $this->row($c['plan'])['endDate']);
        $this->assertStringContainsString('Automatic renewal is off.', $page);
        $this->assertStringContainsString('Does not renew at present.', $page);
        $choice = $this->sql('SELECT * FROM tblRenewalChoices')[0];
        $this->assertSame([0, $c['plan'], null], [(int) $choice['autoRenew'], (int) $choice['subscriptionID'],
            $choice['providerSubscriptionID']]);
        $this->assertStringStartsWith('Turn automatic renewal off.', $choice['wording']);
        $this->assertTrue(self::hasButton($page, 'on'));
    }

    public function testAnUnconfirmedOffIsNeverShownAsOffAndTheJobTriesAgain(): void
    {
        $c = $this->customer();
        $this->mode('refuse');
        $page = $this->press('off', $c['plan']);

        $this->assertSame([1, 'active', 'off', false], $this->state($c['plan']));
        $this->assertStringContainsString('has not confirmed it, so a payment may still be taken', $page);
        $this->assertStringContainsString('Renews automatically.', $page);
        $this->assertStringNotContainsString('Automatic renewal is off', $page);

        // Not tried again at once
        $asked = count($this->sent());
        $this->job();
        $this->assertCount($asked, $this->sent());

        $this->mode('');
        $this->sql('UPDATE tblSubscriptions SET providerStopTriedAt = UTC_TIMESTAMP() - INTERVAL 2 HOUR');
        $this->assertSame(['stopped' => 1, 'failed' => 0], $this->job()['providerStops']);
        $this->assertSame([0, 'active', null, false], $this->state($c['plan']));
        $this->assertSame('SUSPENDED', $this->there($c['id'])['status']);
    }

    public function testTurningOnIsAgreedAfreshAfterARecentSignIn(): void
    {
        $c = $this->customer();
        $page = $this->press('off', $c['plan']);
        $token = $this->agreed($page);
        $before = count($this->sent());

        // Signed in too long ago
        $this->sql('UPDATE tblUserSessions SET createdAt = NOW() - INTERVAL 1 DAY');
        $answer = $this->post('/settings/billing', ['action' => 'on', 'subscriptionID' => $c['plan'], 'agreed' => $token]);
        $this->assertSame('/login?reauth=1&redirect=%2Fsettings%2Fbilling', $answer['location']);
        // The sign-in page really asks again, rather than sending them away
        $this->assertSame(200, $this->http('GET', $answer['location'])['status']);
        $this->assertCount($before, $this->sent());
        $this->sql('UPDATE tblUserSessions SET createdAt = NOW()');

        // Not the words shown
        $page = $this->press('on', $c['plan'], ['agreed' => str_repeat('0', 32)]);
        $this->assertStringContainsString('did not match', $page);
        $this->assertCount($before, $this->sent());

        $this->assertStringContainsString('Turn renewal on: pay £12.00 every month, next on ' . gmdate('j F Y', strtotime('+20 days')), $page);
        $page = $this->press('on', $c['plan'], ['agreed' => $token]);
        $this->assertSame('ACTIVE', $this->there($c['id'])['status']);
        $this->assertSame([1, 'active', null, false], $this->state($c['plan']));
        $this->assertNull($this->row($c['plan'])['endDate']);
        $this->assertStringContainsString('Automatic renewal is on again.', $page);
        $wording = $this->value('SELECT wording FROM tblRenewalChoices WHERE autoRenew = 1');
        $this->assertStringStartsWith('Turn renewal on: pay £12.00 every month, next on ', $wording);
    }

    public function testWhenPayPalWillNotTurnItOnNothingChanges(): void
    {
        $c = $this->customer();
        $token = $this->agreed($this->press('off', $c['plan']));

        $this->mode('refuse');
        $page = $this->press('on', $c['plan'], ['agreed' => $token]);
        $this->assertStringContainsString('would not turn renewal back on', $page);
        $this->assertStringContainsString('buy again when this plan ends', $page);
        $this->assertSame([0, 'active', null, false], $this->state($c['plan']));

        // Switched off here: no new money may be agreed
        $this->mode('');
        $this->setting('payment.paypal.enabled', '0');
        $page = $this->press('on', $c['plan'], ['agreed' => $token]);
        $this->assertStringContainsString('switched off at present', $page);
        $this->assertSame('SUSPENDED', $this->there($c['id'])['status']);

        // Live mode while the test-mode guard is on
        $this->setting('payment.paypal.enabled', '1');
        $this->setting('billing.test_mode_guard', '1');
        $this->setting('payment.paypal.mode', 'live');
        $asked = count($this->sent());
        $this->assertStringContainsString('switched off at present', $this->press('on', $c['plan'], ['agreed' => $token]));
        $this->assertCount($asked, $this->sent());
        $this->setting('payment.paypal.mode', 'sandbox');

        // Cancelled at PayPal meanwhile
        $this->atProvider($c['id'], ['status' => 'CANCELLED']);
        $page = $this->press('on', $c['plan'], ['agreed' => $token]);
        $this->assertSame([0, 'active', null, true], $this->state($c['plan']));
        $this->assertFalse(self::hasButton($page, 'on'));
        $this->assertStringContainsString('Cancelled.', $page);
    }

    public function testStoppingWorksWhilePayPalIsSwitchedOff(): void
    {
        $c = $this->customer();
        $this->setting('payment.paypal.enabled', '0');
        $this->press('off', $c['plan']);
        $this->assertSame('SUSPENDED', $this->there($c['id'])['status']);
    }

    // ------------------------------------------------------------------ cancel

    public function testCancelAsksFirstThenCancelsForGoodAndKeepsThePaidTime(): void
    {
        $c = $this->customer();
        $page = $this->billing('?confirm=cancel');
        $this->assertStringContainsString('cannot be started again', $page);
        $this->assertSame([], $this->sent());

        $page = $this->press('cancel', $c['plan']);
        $this->assertSame('CANCELLED', $this->there($c['id'])['status']);
        $this->assertSame([0, 'active', null, true], $this->state($c['plan']));
        $this->assertNotNull($this->row($c['plan'])['cancelledAt']);
        $this->assertStringContainsString('Your subscription is cancelled.', $page);
        $this->assertStringContainsString(gmdate('j F Y', strtotime('+20 days')), $page);
        foreach (['off', 'on'] as $action) {
            $this->assertFalse(self::hasButton($page, $action));
        }
        // Nothing left for the job
        $before = count($this->sent());
        $this->job();
        $this->assertCount($before, $this->sent());
    }

    public function testNobodyCanTouchAnotherPersonsPlanOrPostWithoutTheFormToken(): void
    {
        $theirs = $this->customer();
        $mine = $this->customer();
        foreach (['off', 'cancel', 'on'] as $action) {
            $this->press($action, $theirs['plan'], ['agreed' => str_repeat('0', 32)]);
        }
        $answer = $this->http('POST', '/settings/billing', ['action' => 'cancel', 'subscriptionID' => $mine['plan']]);
        $this->assertSame(302, $answer['status']);
        $this->assertStringContainsString('expired', $this->billing());

        $this->assertSame([], $this->sent());
        $this->assertSame([1, 'active', null, false], $this->state($theirs['plan']));
        $this->assertSame([1, 'active', null, false], $this->state($mine['plan']));
    }

    public function testAPlanFoundCancelledAtTheProviderIsShownAndRecordedSo(): void
    {
        $c = $this->customer('paypal', [], ['status' => 'CANCELLED']);
        $page = $this->billing();
        $this->assertStringContainsString('Cancelled.', $page);
        $this->assertStringNotContainsString('Renews automatically', $page);
        $this->assertSame([0, 'active', null, true], $this->state($c['plan']));
    }

    public function testWhenTheProviderCannotBeAskedThePageSaysSo(): void
    {
        $this->customer();
        $this->mode('down');
        $page = $this->billing();
        $this->assertStringContainsString('We could not ask PayPal just now', $page);
        $this->assertFalse(self::hasButton($page, 'on'));
        $this->assertTrue(self::hasButton($page, 'off'));
    }

    // ------------------------------------------------------------------ Stripe

    public function testStripeOffOnAndCancel(): void
    {
        $c = $this->customer('stripe');
        $page = $this->press('off', $c['plan']);
        $this->assertSame(['POST', "/v1/subscriptions/{$c['id']}", ['cancel_at_period_end' => 'true']], $this->sent()[0]);
        $this->assertSame([0, 'active', null, false], $this->state($c['plan']));
        // Stripe's own price is stated, not the one we hold (#223)
        $this->assertStringContainsString('Turn renewal on: pay £10.00 every month', $page);

        $this->press('on', $c['plan'], ['agreed' => $this->agreed($page)]);
        $this->assertFalse($this->there($c['id'])['cancel_at_period_end']);
        $this->assertSame([1, 'active', null, false], $this->state($c['plan']));

        $this->press('cancel', $c['plan']);
        $this->assertSame('canceled', $this->there($c['id'])['status']);
        $this->assertSame([0, 'active', null, true], $this->state($c['plan']));
    }

    public function testAnUnconfirmedStripeCancelStaysOn(): void
    {
        $c = $this->customer('stripe');
        $this->mode('refuse');
        $page = $this->press('cancel', $c['plan']);
        $this->assertSame([1, 'active', 'cancel', false], $this->state($c['plan']));
        $this->assertStringContainsString('has not confirmed it', $page);
    }

    public function testStripeCheckoutIsSentTheReturnAddressesAndEmail(): void
    {
        $user = $this->user();
        $this->login($user['userID']);
        $this->tier();
        $this->post('/checkout/process', ['tier' => 'bill-test', 'billing' => 'monthly', 'auto_renew' => '1',
            'pay' => $this->payValue('bill-test', 'stripe', true)]);
        $sent = array_values(array_filter($this->sent(), static fn (array $r): bool => $r[1] === '/v1/checkout/sessions'));
        $this->assertCount(1, $sent);
        $body = $sent[0][2];
        $this->assertStringStartsWith(self::$base . '/checkout/success?provider=stripe&session_id=', $body['success_url']);
        $this->assertSame(self::$base . '/checkout/cancel?provider=stripe', $body['cancel_url']);
        $this->assertSame($user['email'], $body['customer_email']);
    }

    // ------------------------------------------------------------------ plans ending, deletion, admin

    public function testAPlanThatEndsHereIsCancelledAtTheProvider(): void
    {
        $over = $this->customer('paypal', ['currentPeriodEnd' => self::day('-8 days')]);
        $off = $this->customer('stripe', ['currentPeriodEnd' => self::day('-1 day'), 'autoRenew' => 0]);
        $paid = $this->customer();
        $this->job();

        $this->assertSame('CANCELLED', $this->there($over['id'])['status']);
        // autoRenew stays, so a payment already on its way brings the plan back
        $this->assertSame([1, 'expired', null, true], $this->state($over['plan']));
        $this->assertSame('canceled', $this->there($off['id'])['status']);
        $this->assertSame('ACTIVE', $this->there($paid['id'])['status']);
        $this->assertSame([1, 'active', null, false], $this->state($paid['plan']));

        \PaymentManager::recordSubscriptionRenewal($over['plan'], 'paypal', 12.00, 'GBP', 'SALE-LATE', 'late-1', 'late payment');
        $this->assertSame([0, 'active', null, true], $this->state($over['plan']));
    }

    public function testDeletingAnAccountCancelsAtTheProviderAndRetriesIfItFails(): void
    {
        $now = $this->customer();
        $this->deleteAccount($now['user']);
        $this->assertSame('CANCELLED', $this->there($now['id'])['status']);
        $this->assertTrue($this->state($now['plan'])[3]);

        $later = $this->customer('stripe');
        $this->mode('down');
        $this->deleteAccount($later['user']);
        $this->assertFalse($this->state($later['plan'])[3]);
        $this->assertSame('active', $this->there($later['id'])['status']);

        $this->mode('');
        $this->sql('UPDATE tblSubscriptions SET providerStopTriedAt = UTC_TIMESTAMP() - INTERVAL 2 HOUR');
        $this->job();
        $this->assertSame('canceled', $this->there($later['id'])['status']);
        $this->assertTrue($this->state($later['plan'])[3]);
    }

    public function testADeletedAccountsUnfinishedPayPalSubscriptionIsCancelled(): void
    {
        $user = $this->user()['userID'];
        $this->atProvider('I-OPEN', ['id' => 'I-OPEN', 'status' => 'APPROVAL_PENDING']);
        $this->insertRecord('tblRenewalChoices', ['userID' => $user, 'tierID' => $this->tier(), 'billingCycle' => 'monthly',
            'autoRenew' => 1, 'price' => '12.00', 'currency' => 'GBP', 'wording' => 'w', 'provider' => 'paypal',
            'agreedAt' => gmdate('Y-m-d H:i:s'), 'providerSubscriptionID' => 'I-OPEN']);
        $this->deleteAccount($user);
        $this->job();
        $this->assertSame('CANCELLED', $this->there('I-OPEN')['status']);
        $this->assertNotNull($this->value('SELECT closedAt FROM tblRenewalChoices'));
    }

    public function testAnAdministratorsCancelReachesTheProviderAndSaysWhenItDidNot(): void
    {
        $admin = $this->user(['isSuperAdmin' => 1])['userID'];
        $c = $this->customer();
        $d = $this->customer();
        $this->login($admin, 'admin');
        $cancel = function (int $subscriptionID): string {
            $token = $this->http('GET', '/__csrf', browser: 'admin')['body'];
            return $this->http('POST', '/admin/api/payment-actions.php', (string) json_encode([
                'action' => 'update_subscription_status', 'subscriptionID' => $subscriptionID, 'status' => 'cancelled',
                'csrf_token' => $token]), ['Content-Type: application/json'], 'admin')['body'];
        };
        $this->assertStringNotContainsString('NOT confirmed', $cancel($c['plan']));
        $this->assertSame('CANCELLED', $this->there($c['id'])['status']);

        $this->mode('down');
        $this->assertStringContainsString('NOT confirmed', $cancel($d['plan']));
        $this->assertFalse($this->state($d['plan'])[3]);
    }
}
