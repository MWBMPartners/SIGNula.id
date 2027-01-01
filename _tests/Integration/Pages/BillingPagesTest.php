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
requireSource('private_html/payments/StripeProvider.php');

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
$stripe = str_starts_with($uri, "/v1/checkout/sessions") || str_starts_with($uri, "/v1/subscriptions/")
    || $uri === "/v1/invoices";
if ($stripe) { parse_str($raw, $body); } else { $body = json_decode($raw, true) ?? []; }
header("Content-Type: application/json");
if (str_contains($uri, "oauth2/token")) { echo json_encode(["access_token" => "t", "expires_in" => 3600]); exit; }
file_put_contents("$dir/log", json_encode([$method, $uri, $body]) . "\n", FILE_APPEND);
if ($uri === "/v1/checkout/sessions") {
    echo json_encode(["id" => "cs_1", "url" => "https://example.com/stripe-pay"]);
} elseif (preg_match("#^/v1/billing/subscriptions/([^/]+)/transactions$#", $uri, $m)) {
    if ($mode === "down" || is_file("$dir/no_lists")) { http_response_code(500); echo "{}"; exit; }
    echo @file_get_contents("$dir/{$m[1]}.tx") ?: json_encode(["transactions" => []]);
} elseif ($uri === "/v1/invoices") {
    if ($mode === "down" || is_file("$dir/no_lists")) { http_response_code(500); echo json_encode(["error" => ["message" => "down"]]); exit; }
    echo json_encode(["data" => json_decode(@file_get_contents("$dir/{$_GET['subscription']}.invoices") ?: "[]", true)]);
} elseif (preg_match("#^/v1/checkout/sessions/(cs_[^/]+)$#", $uri, $m)) {
    if (!is_file("$dir/{$m[1]}")) { http_response_code(404); echo json_encode(["error" => ["message" => "none"]]); exit; }
    echo file_get_contents("$dir/{$m[1]}");
} elseif (preg_match("#^/v1/billing/subscriptions/([^/]+)(/(cancel|suspend|activate))?$#", $uri, $m)) {
    $file = "$dir/" . $m[1];
    if ($mode === "down") { http_response_code(500); echo "{}"; exit; }
    if (!is_file($file)) { http_response_code(404); echo "{}"; exit; }
    $sub = json_decode(file_get_contents($file), true);
    if (empty($m[3])) {
        // The read after turning on is slow: what it answers was true when asked
        if (is_file("$dir/slow_next_read")) { unlink("$dir/slow_next_read"); sleep(5); }
        echo json_encode($sub); exit;
    }
    if ($mode === "refuse" || $sub["status"] === "CANCELLED") { http_response_code(422); echo "{}"; exit; }
    $sub["status"] = ["cancel" => "CANCELLED", "suspend" => "SUSPENDED", "activate" => "ACTIVE"][$m[3]];
    file_put_contents($file, json_encode($sub));
    if ($mode === "slow" && $m[3] === "activate") { touch("$dir/slow_next_read"); }
    // Done, but the reply is lost and nothing can be read afterwards
    if ($mode === "lost") { file_put_contents("$dir/mode", "down"); http_response_code(504); echo "{}"; exit; }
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
        if ($mode === "lost") { http_response_code(504); echo "{}"; exit; }
    }
    // As Stripe does: the invoice itself only when it is asked for
    if (isset($sub["latest_invoice"]) && !in_array("latest_invoice", (array) ($_GET["expand"] ?? []), true)) {
        $sub["latest_invoice"] = "in_latest";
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
        // Turning on, asked for directly, with the right agreement for the plan
        file_put_contents(self::$web . '/public_html/resume_driver.php', <<<'PHP'
<?php
require_once dirname(__DIR__) . '/_config/config.php';
require_once SIGNULA_ROOT . '/private_html/payments/SubscriptionBilling.php';
$plan = SubscriptionBilling::plan((int) $_GET['uid'], (int) $_GET['sub']);
$terms = SubscriptionBilling::resumeTerms($plan, SubscriptionBilling::providerView($plan));
echo json_encode(SubscriptionBilling::resumeRenewal((int) $_GET['uid'], (int) $_GET['sub'], $terms['token']));
PHP);
        // What stops a one-off PayPal payment being taken, as the site sees it
        file_put_contents(self::$web . '/public_html/blocker_driver.php', <<<'PHP'
<?php
require_once dirname(__DIR__) . '/_config/config.php';
require_once SIGNULA_ROOT . '/private_html/payments/PaymentManager.php';
echo json_encode(PaymentManager::purchaseBlocker((int) $_GET['uid'], (int) $_GET['tier']));
PHP);

        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr(stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);
        self::$providers = proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:{$port}", self::$web . '/fake_providers.php'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            // More than one at a time, so a slow reply holds up nobody else
            getenv() + ['PHP_CLI_SERVER_WORKERS' => '4']
        );
        for ($i = 0; $i < 100 && !@fsockopen('127.0.0.1', $port); $i++) {
            usleep(50000);
        }
        // Do not wait long for the lock a test holds on purpose
        $file = self::$web . '/private_html/payments/SubscriptionBilling.php';
        $source = (string) file_get_contents($file);
        $changed = str_replace("'SELECT GET_LOCK(?, 20) AS got'", "'SELECT GET_LOCK(?, 8) AS got'", $source);
        self::assertNotSame($source, $changed);
        file_put_contents($file, $changed);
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
        $this->assertSame(['stopped' => 1, 'failed' => 0, 'waiting' => 0], $this->job()['providerStops']);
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

    // ------------------------------------------------------------------ overdue plans and late payments

    /** Stripe's message that it has been paid for a renewal */
    private function paid(array $c, string $invoice): array
    {
        return \StripeProvider::handleWebhookEvent(['id' => 'evt_' . $invoice, 'type' => 'invoice.paid', 'data' => ['object' => [
            'id' => $invoice, 'subscription' => $c['id'], 'billing_reason' => 'subscription_cycle',
            'amount_paid' => 1000, 'currency' => 'gbp', 'lines' => ['data' => [['type' => 'subscription',
                'period' => ['start' => strtotime('-1 day'), 'end' => strtotime('+29 days')]]]]]]]);
    }

    private function payments(): array
    {
        return array_column($this->sql('SELECT transactionID, status FROM tblPayments'), 'status', 'transactionID');
    }

    public function testStoppingAnOverduePlanSaysItEndsNowAndCancelsForGood(): void
    {
        foreach (['stripe' => 'canceled', 'paypal' => 'CANCELLED'] as $provider => $cancelled) {
            $c = $this->customer($provider, ['subscriptionStatus' => 'past_due', 'currentPeriodEnd' => self::day('-2 days')]);
            $ended = gmdate('j F Y', strtotime('-2 days'));
            $this->assertStringContainsString("Your paid time ended on {$ended}", $this->billing());
            $confirm = $this->billing('?confirm=cancel');
            $this->assertStringContainsString('the plan ends now', preg_replace('/\s+/', ' ', $confirm));
            $this->assertStringNotContainsString('stays on until', $confirm);

            $page = $this->press('off', $c['plan']);
            $this->assertSame($cancelled, $this->there($c['id'])['status'], $provider);
            $this->assertSame([0, 'expired', null, true], $this->state($c['plan']));
            $this->assertStringContainsString('so the plan has ended', $page);
            $this->assertStringNotContainsString('stays on until', $page);
            $this->assertStringNotContainsString('not yet had confirmation', $page);
        }
    }

    public function testStripeStillCollectingAPaymentIsCancelledNotOnlyFlagged(): void
    {
        $c = $this->customer('stripe', [], ['latest_invoice' => ['status' => 'open']]);
        $this->assertStringContainsString('still collecting a payment', $this->billing());
        $page = $this->press('off', $c['plan']);
        $this->assertSame('canceled', $this->there($c['id'])['status']);
        $this->assertSame([0, 'active', null, true], $this->state($c['plan']));
        $this->assertStringContainsString('it cannot be turned on again', $page);
    }

    public function testAPaymentTakenBeforeTheStopStillGivesItsPeriod(): void
    {
        foreach (['off', 'cancel', 'provider message'] as $i => $how) {
            $c = $this->customer('stripe', ['currentPeriodEnd' => self::day('-1 day')], ['latest_invoice' => ['status' => 'paid']]);
            if ($how === 'provider message') {
                \StripeProvider::handleWebhookEvent(['id' => 'evt_del', 'type' => 'customer.subscription.deleted',
                    'data' => ['object' => ['id' => $c['id'], 'status' => 'canceled']]]);
            } else {
                $this->press($how, $c['plan']);
            }
            $this->assertSame('expired', $this->row($c['plan'])['subscriptionStatus'], $how);
            $this->paid($c, "in_late{$i}");
            $row = $this->row($c['plan']);
            $this->assertSame(['active', 0, self::day('+29 days'), self::day('+29 days')],
                [$row['subscriptionStatus'], (int) $row['autoRenew'], $row['currentPeriodEnd'], $row['endDate']], $how);
            $this->assertSame('completed', $this->payments()["in_late{$i}"] ?? null, $how);
        }
    }

    public function testALatePaymentOnAPlanStillRunningMovesItsEndDateToo(): void
    {
        $c = $this->customer('stripe', ['currentPeriodEnd' => self::day('today')], ['latest_invoice' => ['status' => 'paid']]);
        $this->press('off', $c['plan']);
        $this->paid($c, 'in_today');
        $row = $this->row($c['plan']);
        $this->assertSame([0, self::day('+29 days')], [(int) $row['autoRenew'], $row['endDate']]);
    }

    public function testMoneyForAPlanThatCannotBeRenewedIsStillRecorded(): void
    {
        $over = $this->customer('stripe', ['subscriptionStatus' => 'expired', 'currentPeriodEnd' => self::day('-9 days'), 'autoRenew' => 0]);
        $this->paid($over, 'in_over');
        $this->assertSame('completed', $this->payments()['in_over'] ?? null);
        $this->assertSame('expired', $this->row($over['plan'])['subscriptionStatus']);

        // A deleted account is not switched back on
        $gone = $this->customer('stripe', ['currentPeriodEnd' => self::day('-1 day')]);
        $this->press('off', $gone['plan']);
        $this->sql("UPDATE tblUsers SET accountStatus = 'deleted' WHERE userID = ?", [$gone['user']]);
        $this->paid($gone, 'in_gone');
        $this->assertSame('completed', $this->payments()['in_gone'] ?? null);
        $this->assertSame('expired', $this->row($gone['plan'])['subscriptionStatus']);
    }

    // ------------------------------------------------------------------ lost replies and two changes at once

    public function testALostReplyWhenTurningOnIsReadAgain(): void
    {
        $c = $this->customer('stripe');
        $page = $this->press('off', $c['plan']);
        $this->mode('lost');
        $page = $this->press('on', $c['plan'], ['agreed' => $this->agreed($page)]);
        $this->assertStringContainsString('Automatic renewal is on again', $page);
        $this->assertSame([1, 'active', null, false], $this->state($c['plan']));
    }

    public function testWhenNobodyCanSayWhetherItTurnedOnItIsTurnedOffAgain(): void
    {
        $c = $this->customer('paypal');
        $page = $this->press('off', $c['plan']);
        $this->mode('lost');
        $page = $this->press('on', $c['plan'], ['agreed' => $this->agreed($page)]);
        $this->assertStringContainsString('we cannot tell whether renewal was turned on', $page);
        $this->assertStringNotContainsString('would not turn', $page);
        $this->assertSame('off', $this->state($c['plan'])[2]);
        $this->assertSame('ACTIVE', $this->there($c['id'])['status']);

        $this->mode('');
        $this->job();
        $this->assertSame('SUSPENDED', $this->there($c['id'])['status']);
        $this->assertSame([0, 'active', null, false], $this->state($c['plan']));
        $this->assertTrue(self::hasButton($this->billing(), 'on'));
    }

    public function testAStripeOffThatIsRefusedIsNotShownAsOff(): void
    {
        $c = $this->customer('stripe');
        $this->mode('refuse');
        $page = $this->press('off', $c['plan']);
        $this->assertStringContainsString('has not confirmed it', $page);
        $this->assertSame([1, 'active', 'off', false], $this->state($c['plan']));
    }

    public function testAskingToTurnOffDoesNotReplaceAnUnconfirmedCancel(): void
    {
        $c = $this->customer('paypal');
        $this->mode('refuse');
        $this->press('cancel', $c['plan']);
        $this->press('off', $c['plan']);
        $this->assertSame('cancel', $this->state($c['plan'])[2]);
    }

    public function testNothingIsChangedWhileAnotherChangeToThePlanIsBeingMade(): void
    {
        $c = $this->customer('paypal');
        $this->sql('SELECT GET_LOCK(?, 5)', ['signula_billing_' . $c['user']]);
        try {
            $page = $this->press('off', $c['plan']);
        } finally {
            $this->sql('SELECT RELEASE_LOCK(?)', ['signula_billing_' . $c['user']]);
        }
        $this->assertStringContainsString('nothing was stopped', $page);
        $this->assertSame([], $this->sent());
        $this->assertSame([1, 'active', null, false], $this->state($c['plan']));
    }

    public function testTurningOnClearsAnEarlierStopThatWasStillBeingTried(): void
    {
        $c = $this->customer('paypal', [], ['status' => 'SUSPENDED']);
        $this->sql("UPDATE tblSubscriptions SET providerStopAsked = 'off', providerStopAttempts = 1,
            providerStopTriedAt = UTC_TIMESTAMP() - INTERVAL 3 HOUR WHERE subscriptionID = ?", [$c['plan']]);
        $this->press('on', $c['plan'], ['agreed' => $this->agreed($this->billing())]);
        $this->job();
        $this->assertSame('ACTIVE', $this->there($c['id'])['status']);
        $this->assertSame([1, 'active', null, false], $this->state($c['plan']));
    }

    public function testRenewalIsNotTurnedOnForAnAccountThatIsNotActive(): void
    {
        $c = $this->customer('paypal', [], ['status' => 'SUSPENDED']);
        $this->sql("UPDATE tblUsers SET accountStatus = 'suspended' WHERE userID = ?", [$c['user']]);
        $answer = json_decode($this->http('GET', "/resume_driver?uid={$c['user']}&sub={$c['plan']}", browser: 'job')['body'], true);
        $this->assertFalse($answer['success']);
        $this->assertSame([], $this->sent());
    }

    public function testCancellingThroughThePaymentManagerAlsoReachesTheProvider(): void
    {
        $c = $this->customer('paypal');
        \PaymentManager::cancelSubscription($c['plan'], $c['user'], 'test');
        $this->job();
        $this->assertSame('CANCELLED', $this->there($c['id'])['status']);
    }

    public function testNoPastDateIsOfferedOrAgreedWhenPayPalHasSuspendedAnOverduePlan(): void
    {
        $c = $this->customer('paypal', ['subscriptionStatus' => 'grace', 'currentPeriodEnd' => self::day('-2 days')],
            ['status' => 'SUSPENDED']);
        $page = $this->billing();
        $this->assertStringContainsString('Turn renewal on: pay £12.00 every month<', $page);
        $this->assertStringNotContainsString('next on', $page);
        $this->press('on', $c['plan'], ['agreed' => $this->agreed($page)]);
        $wording = (string) $this->value('SELECT wording FROM tblRenewalChoices WHERE autoRenew = 1');
        $this->assertStringContainsString('may be taken as soon as renewal is on', $wording);
        $this->assertStringNotContainsString('next on', $wording);
    }

    public function testAFailingStopIsLoggedOnceADayAndCountedEveryTime(): void
    {
        $c = $this->customer('paypal');
        $this->mode('refuse');
        $this->press('off', $c['plan']);
        $logged = fn (): int => (int) $this->value("SELECT COUNT(*) FROM tblActivityLog
            WHERE activityType = 'subscription_stop_failed' AND userID = ?", [$c['user']]);
        $again = function (): array {
            $this->sql('UPDATE tblSubscriptions SET providerStopTriedAt = UTC_TIMESTAMP() - INTERVAL 25 HOUR');
            return $this->job()['providerStops'];
        };
        $this->assertSame(1, $again()['waiting']);
        $again();
        $this->assertSame(1, $logged());
        $this->sql('UPDATE tblActivityLog SET createdAt = createdAt - INTERVAL 2 DAY');
        $again();
        $this->assertSame(2, $logged());
        // Not due yet: nothing tried, but it is still counted
        $this->assertSame(['stopped' => 0, 'failed' => 0, 'waiting' => 1], $this->job()['providerStops']);
    }

    // ------------------------------------------------------------------ paused plans

    public function testAPausedPlanCanStillBeStoppedAndCannotBeBoughtOver(): void
    {
        $c = $this->customer('stripe', ['subscriptionStatus' => 'paused']);
        $page = $this->billing();
        $this->assertStringContainsString('This plan is paused', $page);
        $this->assertStringNotContainsString('This plan has ended', $page);
        $this->assertStringNotContainsString('We keep asking', $page);
        $this->assertFalse(self::hasButton($page, 'off'));
        $this->assertStringContainsString('?confirm=cancel', $page);
        $this->assertNotNull(\PaymentManager::runningPlanBlocker($c['user'], 'a card'));

        $page = $this->press('cancel', $c['plan']);
        $this->assertSame('canceled', $this->there($c['id'])['status']);
        $this->assertSame([0, 'paused', null, true], $this->state($c['plan']));
        $this->assertStringContainsString('will take nothing more', $page);
        $this->assertNull(\PaymentManager::runningPlanBlocker($c['user'], 'a card'));
    }

    public function testPausingSaysTheProviderIsNotToldAndThePlanBehindAnotherIsShown(): void
    {
        $admin = $this->user(['isSuperAdmin' => 1])['userID'];
        $c = $this->customer('stripe');
        $this->login($admin, 'admin');
        $token = $this->http('GET', '/__csrf', browser: 'admin')['body'];
        $answer = $this->http('POST', '/admin/api/payment-actions.php', (string) json_encode([
            'action' => 'update_subscription_status', 'subscriptionID' => $c['plan'], 'status' => 'paused',
            'csrf_token' => $token]), ['Content-Type: application/json'], 'admin')['body'];
        $this->assertStringContainsString('provider has NOT been told', $answer);

        // A running plan takes the page; the paused one must still be mentioned
        $this->insertRecord('tblSubscriptions', ['userID' => $c['user'], 'tierID' => $this->tier(), 'subscriptionStatus' => 'active',
            'billingCycle' => 'monthly', 'amount' => '12.00', 'currency' => 'GBP', 'paymentMethod' => 'manual',
            'startDate' => self::day('-1 day'), 'currentPeriodStart' => self::day('-1 day'),
            'currentPeriodEnd' => self::day('+29 days'), 'autoRenew' => 0]);
        $this->login($c['user']);
        $page = $this->billing();
        $this->assertStringContainsString('You also have a paused', $page);
        // There is no support page to send anyone to
        $this->assertStringNotContainsString('href="/support"', $page);
    }

    public function testTheUsagePageShowsAnOverduePlanAsAPlan(): void
    {
        $this->customer('stripe', ['subscriptionStatus' => 'past_due']);
        $answer = $this->http('GET', '/settings/usage');
        $this->assertSame(200, $answer['status']);
        $this->assertStringNotContainsString('have an active subscription', $answer['body']);
    }

    // ------------------------------------------------------------------ asking for the account to be deleted

    private function askForDeletion(): string
    {
        $answer = $this->post('/settings/privacy', ['action' => 'request_deletion', 'deletion_password' => self::PASSWORD,
            'confirm_deletion' => 'DELETE MY ACCOUNT']);
        $this->assertSame(200, $answer['status'], $answer['body']);
        return $answer['body'];
    }

    public function testAskingForDeletionStopsRenewalAtOnceAndKeepsThePaidTime(): void
    {
        $c = $this->customer('paypal');
        $this->assertStringContainsString('renewal is stopped', $this->http('GET', '/settings/privacy')['body']);
        $page = $this->askForDeletion();
        $this->assertStringContainsString('Automatic renewal has been stopped', $page);
        $this->assertSame('SUSPENDED', $this->there($c['id'])['status']);
        $this->assertSame([0, 'active', null, false], $this->state($c['plan']));
        $this->assertSame(0, (int) $this->value('SELECT autoRenew FROM tblRenewalChoices'));

        $page = $this->post('/settings/privacy', ['action' => 'cancel_deletion'])['body'];
        $this->assertStringContainsString('you can turn it on yourself', $page);
        $this->job();
        $this->assertSame('SUSPENDED', $this->there($c['id'])['status']);
        $this->assertTrue(self::hasButton($this->billing(), 'on'));
    }

    public function testAProviderFailureWhenDeletionIsAskedForIsSaidAndTriedAgain(): void
    {
        $c = $this->customer('stripe');
        $this->mode('down');
        $page = $this->askForDeletion();
        $this->assertStringContainsString('could not confirm with your payment provider', $page);
        $this->assertStringNotContainsString('Automatic renewal has been stopped', $page);
        $this->assertNotNull($this->value('SELECT deletionRequestedAt FROM tblUsers WHERE userID = ?', [$c['user']]));
        $this->assertSame('off', $this->state($c['plan'])[2]);

        $this->mode('');
        $this->sql('UPDATE tblSubscriptions SET providerStopTriedAt = UTC_TIMESTAMP() - INTERVAL 2 HOUR');
        $this->job();
        $this->assertTrue($this->there($c['id'])['cancel_at_period_end']);
        $this->assertSame([0, 'active', null, false], $this->state($c['plan']));
    }

    public function testAskingForDeletionWithAnOverduePlanCancelsIt(): void
    {
        $c = $this->customer('paypal', ['subscriptionStatus' => 'past_due', 'currentPeriodEnd' => self::day('-2 days')]);
        $this->askForDeletion();
        $this->assertSame('CANCELLED', $this->there($c['id'])['status']);
        $this->assertSame([0, 'expired', null, true], $this->state($c['plan']));
    }

    public function testAPlanFirstPaidAfterDeletionWasAskedForIsStoppedByTheJob(): void
    {
        $c = $this->customer('paypal', ['createdAt' => gmdate('Y-m-d H:i:s', time() + 60)]);
        $this->sql('UPDATE tblUsers SET deletionRequestedAt = NOW(), deletionScheduledFor = NOW() + INTERVAL 30 DAY WHERE userID = ?', [$c['user']]);
        $this->job();
        $this->assertSame('SUSPENDED', $this->there($c['id'])['status']);
    }

    public function testTheDeletionEmailSaysWhatHappensToRenewal(): void
    {
        foreach (['bodyHTML', 'bodyText'] as $column) {
            $body = (string) $this->value("SELECT {$column} FROM tblEmailTemplates WHERE templateKey = 'account_deletion_requested'");
            $this->assertSame(1, substr_count($body, 'renewal is not turned back on'), $column);
        }
    }

    // ------------------------------------------------------------------ deletion pending

    private function deletionPending(int $userID): void
    {
        $this->sql('UPDATE tblUsers SET deletionRequestedAt = NOW(), deletionScheduledFor = NOW() + INTERVAL 30 DAY
            WHERE userID = ?', [$userID]);
    }

    private function privacy(): string
    {
        $answer = $this->http('GET', '/settings/privacy');
        $this->assertSame(200, $answer['status']);
        return preg_replace('/\s+/', ' ', $answer['body']);
    }

    public function testDeletionAskedWhileRenewalIsBeingTurnedOnStillStopsIt(): void
    {
        $c = $this->customer('paypal');
        $agreed = $this->agreed($this->press('off', $c['plan']));
        $this->login($c['user'], 'phone');
        $on = ['csrf_token' => $this->http('GET', '/__csrf')['body'], 'action' => 'on', 'subscriptionID' => $c['plan'],
            'agreed' => $agreed];
        $delete = ['csrf_token' => $this->http('GET', '/__csrf', browser: 'phone')['body'], 'action' => 'request_deletion',
            'deletion_password' => self::PASSWORD, 'confirm_deletion' => 'DELETE MY ACCOUNT'];
        // A second web server on the same copy: one alone answers one at a time
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr(stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);
        $second = proc_open(
            [PHP_BINARY, '-d', 'sendmail_path=/bin/true', '-S', "127.0.0.1:{$port}", PROJECT_ROOT . '/_tests/Fixtures/page_router.php'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            self::$web . '/public_html',
            ['SIGNULA_TEST_WEB' => self::$web, 'ENVIRONMENT' => 'development', 'ENCRYPTION_KEY' => ENCRYPTION_KEY,
                'DB_PORT' => getenv('DB_PORT') ?: (ini_get('mysqli.default_port') ?: '3306')] + getenv()
        );
        for ($i = 0; $i < 100 && !@fsockopen('127.0.0.1', $port); $i++) {
            usleep(50000);
        }
        $send = function (string $base, string $path, array $fields, string $browser) {
            $handle = curl_init($base . $path);
            $jar = $this->cookies[$browser];
            curl_setopt_array($handle, [CURLOPT_POSTFIELDS => http_build_query($fields), CURLOPT_RETURNTRANSFER => true,
                CURLOPT_USERAGENT => 'page-test', CURLOPT_TIMEOUT => 40,
                CURLOPT_COOKIE => implode('; ', array_map(static fn ($k, $v) => "{$k}={$v}", array_keys($jar), $jar))]);
            return $handle;
        };
        $this->mode('slow');
        $turningOn = $send(self::$base, '/settings/billing', $on, 'one');
        $deleting = $send("http://127.0.0.1:{$port}", '/settings/privacy', $delete, 'phone');
        $multi = curl_multi_init();
        curl_multi_add_handle($multi, $turningOn);
        $start = microtime(true);
        $added = false;
        do {
            curl_multi_exec($multi, $running);
            curl_multi_select($multi, 0.1);
            if (!$added && microtime(true) - $start > 1.0) {
                curl_multi_add_handle($multi, $deleting);
                $added = true;
                $running = 1;
            }
        } while ($running > 0 || !$added);
        proc_terminate($second);
        proc_close($second);

        $this->assertStringContainsString('Automatic renewal has been stopped', (string) curl_multi_getcontent($deleting));
        $this->assertSame('SUSPENDED', $this->there($c['id'])['status']);
        $this->assertSame([0, 'active', null, false], $this->state($c['plan']));
    }

    public function testTheJobWritesNoStopWhileAnotherChangeIsBeingMade(): void
    {
        $c = $this->customer('paypal');
        $this->deletionPending($c['user']);
        $this->sql('SELECT GET_LOCK(?, 5)', ['signula_billing_' . $c['user']]);
        try {
            $this->job();
            $this->assertNull($this->state($c['plan'])[2]);
        } finally {
            $this->sql('SELECT RELEASE_LOCK(?)', ['signula_billing_' . $c['user']]);
        }
        $this->job();
        $this->assertSame('SUSPENDED', $this->there($c['id'])['status']);
    }

    public function testThePrivacyPageShowsThePendingDeletionAndHowToCancelIt(): void
    {
        $c = $this->customer('paypal');
        $this->assertStringContainsString('payment is overdue ends at once', $this->privacy());
        $this->mode('refuse');
        $this->askForDeletion();
        $page = $this->privacy();
        $this->assertStringContainsString('Account Deletion Pending', $page);
        $this->assertStringContainsString('value="cancel_deletion"', $page);
        $this->assertStringContainsString('not yet confirmed as stopped', $page);
        $this->assertStringNotContainsString('Automatic renewal is stopped', $page);

        $this->mode('');
        $this->sql('UPDATE tblSubscriptions SET providerStopTriedAt = UTC_TIMESTAMP() - INTERVAL 2 HOUR');
        $this->job();
        $this->assertStringContainsString('Automatic renewal is stopped', $this->privacy());

        $this->post('/settings/privacy', ['action' => 'cancel_deletion']);
        $page = $this->privacy();
        $this->assertStringNotContainsString('Account Deletion Pending', $page);
        $this->assertStringContainsString('value="request_deletion"', $page);
    }

    public function testNothingIsTurnedOnOrBoughtWhileDeletionIsPending(): void
    {
        $c = $this->customer('paypal');
        $this->askForDeletion();
        $page = $this->billing();
        $this->assertStringContainsString('renewal cannot be turned on', $page);
        $this->assertFalse(self::hasButton($page, 'on'));
        $sent = count($this->sent());
        $answer = json_decode($this->http('GET', "/resume_driver?uid={$c['user']}&sub={$c['plan']}", browser: 'job')['body'], true);
        $this->assertFalse($answer['success']);
        $this->assertStringContainsString('due to be deleted', $answer['message']);
        $this->assertSame('SUSPENDED', $this->there($c['id'])['status']);

        $buyer = $this->user()['userID'];
        $blocker = fn (): ?string => json_decode($this->http('GET', "/blocker_driver?uid={$buyer}&tier={$this->tier()}",
            browser: 'job')['body']);
        $this->assertNull($blocker());
        $this->deletionPending($buyer);
        $this->assertStringContainsString('due to be deleted', (string) $blocker());
        $this->login($buyer);
        $this->assertStringContainsString('you cannot buy a plan', $this->http('GET', '/checkout?tier=bill-test')['body']);
        $this->post('/checkout/process', ['tier' => 'bill-test', 'billing' => 'monthly', 'auto_renew' => '1',
            'pay' => $this->payValue('bill-test', 'stripe', true)]);
        $this->assertCount($sent, $this->sent());
    }

    public function testAnAccountClosedByTheAgeRuleStopsRenewingButOneWaitingForAParentDoesNot(): void
    {
        $closed = $this->customer('paypal');
        $waiting = $this->customer('paypal');
        foreach ([[$closed, 'refused'], [$waiting, 'waiting_parent']] as [$c, $status]) {
            $this->deletionPending($c['user']);
            $this->sql("UPDATE tblUsers SET ageStatus = ?, deletionReason = 'age_rule' WHERE userID = ?", [$status, $c['user']]);
        }
        $this->job();
        $this->assertSame('SUSPENDED', $this->there($closed['id'])['status']);
        $this->assertSame('ACTIVE', $this->there($waiting['id'])['status']);
        // Once is enough
        $sent = count($this->sent());
        $this->job();
        $this->assertCount($sent, $this->sent());
    }

    public function testDeletionStopsPendingAndPausedPlansToo(): void
    {
        $pending = $this->customer('paypal', ['subscriptionStatus' => 'pending']);
        $this->askForDeletion();
        $this->assertSame('CANCELLED', $this->there($pending['id'])['status']);
        $paused = $this->customer('stripe', ['subscriptionStatus' => 'paused']);
        $this->askForDeletion();
        $this->assertSame('canceled', $this->there($paused['id'])['status']);
    }

    public function testAskingForDeletionSettlesUnfinishedPayPalSubscriptions(): void
    {
        foreach (['I-NEW' => 'APPROVAL_PENDING', 'I-APPROVED' => 'APPROVED', 'I-KEPT' => 'APPROVED'] as $id => $status) {
            $user = $this->user()['userID'];
            $this->login($user);
            $this->atProvider($id, ['id' => $id, 'status' => $status]);
            $this->insertRecord('tblRenewalChoices', ['userID' => $user, 'tierID' => $this->tier(), 'billingCycle' => 'monthly',
                'autoRenew' => 1, 'price' => '12.00', 'currency' => 'GBP', 'wording' => 'w', 'provider' => 'paypal',
                'agreedAt' => gmdate('Y-m-d H:i:s'), 'providerSubscriptionID' => $id]);
            // PayPal refuses one of them: that is said, not passed over
            $this->mode($id === 'I-KEPT' ? 'refuse' : '');
            $page = $this->askForDeletion();
            if ($id === 'I-KEPT') {
                $this->assertStringContainsString('did not finish could not be cancelled', $page);
            } else {
                $this->assertSame('CANCELLED', $this->there($id)['status'], $id);
                $this->assertStringNotContainsString('could not be cancelled', $page);
            }
        }
    }

    public function testCancellingTheRequestNeverOffersToTurnOnACancelledSubscription(): void
    {
        $this->customer('stripe', [], ['latest_invoice' => ['status' => 'open']]);
        $this->askForDeletion();
        $page = $this->post('/settings/privacy', ['action' => 'cancel_deletion'])['body'];
        $this->assertStringContainsString('cancelled for good cannot be turned on again', $page);
        $this->assertStringNotContainsString('turn it on yourself', $page);
        foreach (['bodyHTML', 'bodyText'] as $column) {
            $body = (string) $this->value("SELECT {$column} FROM tblEmailTemplates WHERE templateKey = 'account_deletion_requested'");
            $this->assertStringContainsString('payment is overdue ends at once', $body);
            $this->assertStringContainsString('cannot be turned on again', $body);
        }
    }

    public function testAPlanAnAdministratorExpiredStaysEndedWhenALatePaymentArrives(): void
    {
        $admin = $this->user(['isSuperAdmin' => 1])['userID'];
        $c = $this->customer('stripe');
        $this->press('off', $c['plan']);
        $this->login($admin, 'admin');
        $set = fn (): string => $this->http('POST', '/admin/api/payment-actions.php', (string) json_encode([
            'action' => 'update_subscription_status', 'subscriptionID' => $c['plan'], 'status' => 'expired',
            'csrf_token' => $this->http('GET', '/__csrf', browser: 'admin')['body']]), ['Content-Type: application/json'], 'admin')['body'];

        $this->sql('SELECT GET_LOCK(?, 5)', ['signula_billing_' . $c['user']]);
        try {
            $this->assertStringContainsString('Another change', $set());
            $this->assertSame('active', $this->row($c['plan'])['subscriptionStatus']);
        } finally {
            $this->sql('SELECT RELEASE_LOCK(?)', ['signula_billing_' . $c['user']]);
        }
        $set();
        $this->paid($c, 'in_admin');
        $this->assertSame('expired', $this->row($c['plan'])['subscriptionStatus']);
        $this->assertSame('completed', $this->payments()['in_admin'] ?? null);
    }

    public function testCancellingThroughThePaymentManagerWaitsForOtherChanges(): void
    {
        $c = $this->customer('paypal');
        $other = new \mysqli(getenv('DB_HOST'), getenv('DB_USER'), getenv('DB_PASS'), getenv('DB_NAME'), (int) getenv('DB_PORT'));
        $other->query("SELECT GET_LOCK('signula_billing_{$c['user']}', 5)");
        try {
            $this->assertFalse(\PaymentManager::cancelSubscription($c['plan'], $c['user'], 'test')['success']);
        } finally {
            $other->close();
        }
        $this->assertSame([1, 'active', null, false], $this->state($c['plan']));
    }

    // ------------------------------------------------------------------ what Stripe is still collecting, and revival

    public function testAStripeSubscriptionThatIsBehindIsCancelled(): void
    {
        foreach (['past_due', 'unpaid', 'incomplete'] as $status) {
            $c = $this->customer('stripe', [], ['status' => $status]);
            $this->press('off', $c['plan']);
            $this->assertSame('canceled', $this->there($c['id'])['status'], $status);
        }
    }

    public function testAPaymentForTimeAlreadyHadDoesNotBringAStoppedPlanBack(): void
    {
        $c = $this->customer('stripe', ['currentPeriodEnd' => self::day('+29 days')]);
        $this->press('off', $c['plan']);
        $this->sql("UPDATE tblSubscriptions SET subscriptionStatus = 'expired', currentPeriodEnd = ? WHERE subscriptionID = ?",
            [self::day('+40 days'), $c['plan']]);
        $this->paid($c, 'in_old');
        $this->assertSame('expired', $this->row($c['plan'])['subscriptionStatus']);
        $this->assertSame('completed', $this->payments()['in_old'] ?? null);
    }

    public function testAStoppedPlanIsNotBroughtBackOverAnotherPaidPlan(): void
    {
        $c = $this->customer('stripe', ['currentPeriodEnd' => self::day('-1 day')]);
        $this->press('off', $c['plan']);
        $this->insertRecord('tblSubscriptions', ['userID' => $c['user'], 'tierID' => $this->tier(), 'subscriptionStatus' => 'active',
            'billingCycle' => 'monthly', 'amount' => '12.00', 'currency' => 'GBP', 'startDate' => self::day('today'),
            'currentPeriodStart' => self::day('today'), 'currentPeriodEnd' => self::day('+30 days'), 'autoRenew' => 0]);
        $this->paid($c, 'in_other');
        $this->assertSame('expired', $this->row($c['plan'])['subscriptionStatus']);
        $this->assertSame('completed', $this->payments()['in_other'] ?? null);
    }

    public function testAnEndedPlanNotYetConfirmedIsNeverCalledStopped(): void
    {
        $c = $this->customer('stripe', ['subscriptionStatus' => 'expired', 'autoRenew' => 0]);
        $this->mode('down');
        $this->assertStringContainsString('so a payment could still be taken', $this->askForDeletion());
        $page = $this->privacy();
        $this->assertStringContainsString('not yet confirmed as stopped', $page);
        $this->assertStringNotContainsString('Automatic renewal is stopped', $page);
        $this->assertStringNotContainsString('buy again</a>', $this->billing());
    }

    public function testCancellingTheRequestWhileUnconfirmedPromisesNothing(): void
    {
        $overdue = ['subscriptionStatus' => 'past_due', 'currentPeriodEnd' => self::day('-2 days')];
        foreach ([[], $overdue, ['subscriptionStatus' => 'paused']] as $plan) {
            $this->customer('paypal', $plan);
            $this->mode('down');
            $this->askForDeletion();
            $page = $this->post('/settings/privacy', ['action' => 'cancel_deletion'])['body'];
            $this->assertStringContainsString('a payment may still be taken', $page);
            $this->assertStringNotContainsString('turn it on yourself', $page);
            $this->mode('');
        }
    }

    public function testCancellingTheRequestAfterAConfirmedStopOffersToTurnItOn(): void
    {
        $this->customer('paypal');
        $this->askForDeletion();
        $page = $this->post('/settings/privacy', ['action' => 'cancel_deletion'])['body'];
        $this->assertStringContainsString('you can turn it on yourself', $page);
        $this->assertStringNotContainsString('a payment may still be taken', $page);
    }

    // ------------------------------------------------------------------ the daily check

    /** A plan past its grace days whose provider took the renewal and whose message never came */
    private function missed(string $provider): array
    {
        $c = $this->customer($provider, ['currentPeriodStart' => self::day('-40 days'),
            'currentPeriodEnd' => self::day('-10 days'), 'nextBillingDate' => self::day('-10 days')]);
        $paid = strtotime('-10 days');
        if ($provider === 'stripe') {
            file_put_contents(self::$web . "/fake/{$c['id']}.invoices", json_encode([['id' => "in_{$c['id']}",
                'subscription' => $c['id'], 'status' => 'paid', 'amount_paid' => 1200, 'currency' => 'gbp',
                'billing_reason' => 'subscription_cycle', 'lines' => ['data' => [['type' => 'subscription',
                    'period' => ['start' => $paid, 'end' => strtotime('+20 days')]]]]]]));
        } else {
            file_put_contents(self::$web . "/fake/{$c['id']}.tx", json_encode(['transactions' => [['id' => "S-{$c['id']}",
                'status' => 'COMPLETED', 'time' => gmdate('Y-m-d\TH:i:s\Z', $paid),
                'amount_with_breakdown' => ['gross_amount' => ['currency_code' => 'GBP', 'value' => '12.00']]]]]));
        }
        return $c;
    }

    private function dueAgain(): void
    {
        $this->sql('UPDATE tblSubscriptions SET providerCheckedAt = NULL');
        $this->sql('UPDATE tblRenewalChoices SET providerCheckedAt = NULL');
    }

    public function testARenewalNobodyToldUsAboutIsFoundAndRecordedOnce(): void
    {
        foreach (['stripe' => 'in_', 'paypal' => 'S-'] as $provider => $prefix) {
            $c = $this->missed($provider);
            $this->assertSame(1, $this->job()['dailyCheck']['payments'], $provider);
            $row = $this->row($c['plan']);
            $this->assertSame('active', $row['subscriptionStatus'], $provider);
            $this->assertGreaterThan(self::day('+15 days'), $row['currentPeriodEnd'], $provider);
            $this->dueAgain();
            $this->assertSame(0, $this->job()['dailyCheck']['payments'], $provider);
            $this->assertSame(1, (int) $this->value("SELECT COUNT(*) FROM tblPayments WHERE transactionID = '{$prefix}{$c['id']}' AND status = 'completed'"));
            $this->assertSame([], $this->sent(), 'finding money changes nothing at the provider');
        }
    }

    public function testAPlanCancelledAtTheProviderWithoutWordIsShownSoAndKeepsItsPaidTime(): void
    {
        foreach (['paypal' => 'CANCELLED', 'stripe' => 'canceled'] as $provider => $status) {
            $c = $this->customer($provider, [], ['status' => $status]);
            $this->job();
            $this->assertSame([0, 'active', null, true], $this->state($c['plan']), $provider);
            $this->assertSame(self::day('+20 days'), $this->row($c['plan'])['currentPeriodEnd'], $provider);
        }
        // Turned off on Stripe's own site: shown as off, with the paid time kept
        $c = $this->customer('stripe', [], ['cancel_at_period_end' => true]);
        $this->job();
        $this->assertSame([0, 'active', null, false], $this->state($c['plan']));
        $this->assertSame([], $this->sent());
    }

    public function testAFailedRenewalNobodyToldUsAboutShowsAsOverdue(): void
    {
        $stripe = $this->customer('stripe', [], ['status' => 'past_due']);
        $paypal = $this->customer('paypal', [], ['billing_info' => ['failed_payments_count' => 1]]);
        $this->job();
        $this->assertSame('past_due', $this->row($stripe['plan'])['subscriptionStatus']);
        $this->assertSame('past_due', $this->row($paypal['plan'])['subscriptionStatus']);
    }

    public function testAProviderThatWouldStillChargeAStoppedPlanIsToldAgain(): void
    {
        $c = $this->customer('stripe', ['autoRenew' => 0]);
        $this->job();
        $this->assertTrue($this->there($c['id'])['cancel_at_period_end']);
        $this->assertSame([0, 'active', null, false], $this->state($c['plan']), 'confirmed off');
    }

    public function testNothingChangesWhileTheProviderCannotBeAskedAndItIsAskedAgain(): void
    {
        $c = $this->customer('paypal', [], ['status' => 'CANCELLED']);
        $this->mode('down');
        $this->assertSame(1, $this->job()['dailyCheck']['unread']);
        $this->assertSame([1, 'active', null, false], $this->state($c['plan']));
        $this->mode('');
        $this->assertSame(0, $this->job()['dailyCheck']['unread'], 'not asked again within the hour');
        $this->assertSame([1, 'active', null, false], $this->state($c['plan']));
        $this->sql('UPDATE tblSubscriptions SET providerCheckedAt = providerCheckedAt - INTERVAL 2 HOUR');
        $this->job();
        $this->assertSame([0, 'active', null, true], $this->state($c['plan']));
    }

    private function unfinished(string $id, string $status, string $age, array $account = []): int
    {
        $user = $this->user($account)['userID'];
        $this->atProvider($id, ['id' => $id, 'status' => $status]);
        return $this->insertRecord('tblRenewalChoices', ['userID' => $user, 'tierID' => $this->tier(), 'billingCycle' => 'monthly',
            'autoRenew' => 1, 'price' => '12.00', 'currency' => 'GBP', 'wording' => 'w', 'provider' => 'paypal',
            'agreedAt' => gmdate('Y-m-d H:i:s', strtotime($age)), 'providerSubscriptionID' => $id]);
    }

    public function testAnAbandonedPayPalSignUpIsClosedButNotAFreshOrApprovedOne(): void
    {
        $old = $this->unfinished('I-LEFT', 'APPROVAL_PENDING', '-2 days');
        $new = $this->unfinished('I-NEW', 'APPROVAL_PENDING', '-1 hour');
        $approved = $this->unfinished('I-APPROVED', 'APPROVED', '-2 days');
        $this->job();
        $closed = fn (int $id): bool => $this->value('SELECT closedAt FROM tblRenewalChoices WHERE choiceID = ?', [$id]) !== null;
        $this->assertSame([true, false, false], [$closed($old), $closed($new), $closed($approved)]);
        $this->assertSame(['CANCELLED', 'APPROVAL_PENDING', 'APPROVED'],
            [$this->there('I-LEFT')['status'], $this->there('I-NEW')['status'], $this->there('I-APPROVED')['status']]);

        // Once the account is to be deleted, an approved one is cancelled too
        $this->sql('UPDATE tblUsers SET deletionRequestedAt = NOW() WHERE userID =
            (SELECT userID FROM tblRenewalChoices WHERE choiceID = ?)', [$approved]);
        $this->dueAgain();
        $this->job();
        $this->assertSame('CANCELLED', $this->there('I-APPROVED')['status']);
        $this->assertTrue($closed($approved));
    }

    public function testACardCheckoutNobodyToldUsAboutIsSettled(): void
    {
        $checkout = function (string $id, array $session): array {
            $user = $this->user()['userID'];
            $this->insertRecord('tblPayments', ['userID' => $user, 'amount' => '12.00', 'netAmount' => '12.00',
                'currency' => 'GBP', 'paymentMethod' => 'stripe', 'paymentProvider' => 'stripe', 'status' => 'pending',
                'transactionID' => $id, 'ipAddress' => '127.0.0.1', 'createdAt' => gmdate('Y-m-d H:i:s', strtotime('-2 days'))]);
            $this->atProvider($id, $session + ['id' => $id, 'mode' => 'subscription', 'subscription' => "sub_{$id}",
                'amount_total' => 1200, 'currency' => 'gbp', 'metadata' => ['signula_user_id' => (string) $user,
                    'signula_tier_id' => (string) $this->tier(), 'signula_billing_cycle' => 'monthly']]);
            return [$user, $id];
        };
        [$paid] = $checkout('cs_paid', ['status' => 'complete', 'payment_status' => 'paid',
            'payment_intent' => ['id' => 'pi_heard_nothing']]);
        $this->atProvider('sub_cs_paid', ['id' => 'sub_cs_paid', 'status' => 'active', 'cancel_at_period_end' => false]);
        $checkout('cs_gone', ['status' => 'expired', 'payment_status' => 'unpaid']);
        $checkout('cs_open', ['status' => 'open', 'payment_status' => 'unpaid']);

        $this->job();
        $this->assertSame('completed', $this->value("SELECT status FROM tblPayments WHERE transactionID = 'pi_heard_nothing'"));
        $this->assertSame(1, (int) $this->value("SELECT COUNT(*) FROM tblSubscriptions WHERE userID = {$paid} AND subscriptionStatus = 'active'
            AND paymentProviderSubscriptionID = 'sub_cs_paid'"));
        $this->assertSame('cancelled', $this->value("SELECT status FROM tblPayments WHERE transactionID = 'cs_gone'"));
        $this->assertSame('pending', $this->value("SELECT status FROM tblPayments WHERE transactionID = 'cs_open'"));
    }

    public function testALatePaymentDoesNotReviveACancelledPlanButOneLeftUnpaidComesBack(): void
    {
        foreach (['Cancelled by an administrator' => 'cancelled', 'grace_expired' => 'active'] as $reason => $after) {
            $c = $this->customer('stripe', ['subscriptionStatus' => 'cancelled', 'cancellationReason' => $reason,
                'currentPeriodEnd' => self::day('-12 days')]);
            $this->paid($c, "in_late_{$after}");
            $this->assertSame($after, $this->row($c['plan'])['subscriptionStatus'], $reason);
            $this->assertSame('completed', $this->payments()["in_late_{$after}"] ?? null, $reason);

            \PaymentManager::applyWebhookTransition($c['plan'], 'cancelled', 'stripe', 'webhook_cancelled', 'x', "a{$after}");
            $this->sql('UPDATE tblSubscriptions SET cancellationReason = ? WHERE subscriptionID = ?', [$reason, $c['plan']]);
            \PaymentManager::applyWebhookTransition($c['plan'], 'active', 'stripe', 'webhook_activated', 'x', "b{$after}");
            $this->assertSame('cancelled', $this->row($c['plan'])['subscriptionStatus'], $reason);
        }
    }

    public function testTheSitesOwnSchedulerNeverChargesAPlanTheProviderBills(): void
    {
        $billed = $this->customer('stripe', ['currentPeriodEnd' => self::day('today'), 'nextBillingDate' => self::day('today')]);
        $stopped = $this->customer('paypal', ['autoRenew' => 0, 'paymentProviderSubscriptionID' => null]);
        foreach ([[$billed, 'charge_subscription'], [$stopped, 'send_reminder']] as [$c, $type]) {
            $this->insertRecord('tblBillingSchedule', ['taskType' => $type, 'targetID' => $c['plan'],
                'targetType' => 'subscription', 'scheduledFor' => gmdate('Y-m-d H:i:s', strtotime('-1 day')),
                'status' => 'pending']);
        }
        $answer = $this->job();
        $this->assertSame([2, 0], [$answer['processed'], $answer['failed']]);
        // The plan's own reminder (BillingNoticePagesTest) is not the scheduler's
        $this->assertSame(0, (int) $this->value("SELECT COUNT(*) FROM tblEmailQueue q LEFT JOIN tblEmailTemplates t
            ON t.templateID = q.templateID WHERE t.templateKey IS NULL OR t.templateKey <> 'renewal_reminder'"));
        $this->assertSame(0, (int) $this->value('SELECT COUNT(*) FROM tblPayments'));
    }

    /** Only the payment lists fail; everything else at the provider answers */
    private function noLists(bool $down): void
    {
        $down ? touch(self::$web . '/fake/no_lists') : unlink(self::$web . '/fake/no_lists');
    }

    private function assertRecorded(array $c, string $provider, string $why): void
    {
        $id = ($provider === 'stripe' ? 'in_' : 'S-') . $c['id'];
        $this->assertSame('completed', $this->payments()[$id] ?? null, $why);
        $row = $this->row($c['plan']);
        $this->assertGreaterThan(self::day('+15 days'), $row['currentPeriodEnd'], $why);
        $this->assertSame(['active', 0], [$row['subscriptionStatus'], (int) $row['autoRenew']], $why);
    }

    public function testAPaymentIsStillFoundWhenThePlanIsCancelledBeforeWeHeardOfIt(): void
    {
        // On the renewal day, and just after the paid-to date
        foreach (['today', '-1 day'] as $paidTo) {
            foreach (['stripe', 'paypal'] as $provider) {
                $c = $this->missed($provider);
                $this->sql('UPDATE tblSubscriptions SET currentPeriodEnd = ? WHERE subscriptionID = ?',
                    [self::day($paidTo), $c['plan']]);
                $this->press('cancel', $c['plan'], ['confirmed' => '1']);
                $this->job();
                $this->assertRecorded($c, $provider, "{$provider}, paid to {$paidTo}");
            }
        }
    }

    public function testAStoppedPlanIsLookedAtUntilItsPaymentsHaveBeenReadADayAfter(): void
    {
        $c = $this->customer('stripe');
        $this->press('cancel', $c['plan'], ['confirmed' => '1']);
        $read = fn (): bool => $this->row($c['plan'])['providerFinalReadAt'] !== null;
        $this->job();
        $this->assertFalse($read(), 'too soon after the stop');
        $this->noLists(true);
        $this->sql('UPDATE tblSubscriptions SET providerStoppedAt = providerStoppedAt - INTERVAL 9 DAY');
        $this->dueAgain();
        $this->job();
        $this->assertFalse($read(), 'not read');
        $this->noLists(false);
        $this->dueAgain();
        $this->job();
        $this->assertTrue($read());
        $this->dueAgain();
        $this->assertSame(0, $this->job()['dailyCheck']['checked']);
    }

    public function testWhileThePaymentListCannotBeReadNothingIsChangedOrCancelled(): void
    {
        foreach (['stripe' => 'canceled', 'paypal' => 'CANCELLED'] as $provider => $cancelled) {
            // Cancelled there, with the list down: not shown as stopped yet
            $c = $this->customer($provider, [], ['status' => $cancelled]);
            $this->noLists(true);
            $this->job();
            $this->assertSame([1, 'active', null, false], $this->state($c['plan']), $provider);
            $this->noLists(false);

            // Ended after its 7 days with the list down: the subscription is left alone
            $c = $this->missed($provider);
            $this->noLists(true);
            $this->job();
            $this->assertSame('expired', $this->row($c['plan'])['subscriptionStatus'], $provider);
            $this->assertSame($provider === 'stripe' ? 'active' : 'ACTIVE', $this->there($c['id'])['status'], $provider);
            $this->noLists(false);
            $this->sql('UPDATE tblSubscriptions SET providerCheckedAt = providerCheckedAt - INTERVAL 2 HOUR');
            $this->job();
            $this->assertSame('active', $this->row($c['plan'])['subscriptionStatus'], $provider);
            $this->assertSame($provider === 'stripe' ? 'active' : 'ACTIVE', $this->there($c['id'])['status'], $provider);
        }
    }

    public function testAnEndedPlanUnreadableForThreeDaysIsCancelledAnyway(): void
    {
        $c = $this->missed('stripe');
        $this->noLists(true);
        $this->job();
        $this->sql('UPDATE tblSubscriptions SET providerUnreadSince = providerUnreadSince - INTERVAL 4 DAY');
        $this->job();
        $this->assertSame('canceled', $this->there($c['id'])['status']);
        // The money is still found afterwards, and the plan it paid for does not renew
        $this->noLists(false);
        $this->dueAgain();
        $this->job();
        $this->assertRecorded($c, 'stripe', 'found after the cancel');
    }

    public function testAPlanBroughtBackAfterItWasStoppedAtTheProviderDoesNotRenew(): void
    {
        $c = $this->customer('stripe', ['subscriptionStatus' => 'cancelled', 'cancellationReason' => 'grace_expired',
            'currentPeriodEnd' => self::day('-12 days'), 'providerStoppedAt' => gmdate('Y-m-d H:i:s')]);
        $this->paid($c, 'in_after_stop');
        $this->assertSame([0, 'active', null, true], $this->state($c['plan']));
    }

    public function testOnlyMoneyReallyTakenForARenewalIsRecorded(): void
    {
        $paypal = $this->missed('paypal');
        $file = self::$web . "/fake/{$paypal['id']}.tx";
        $sale = json_decode(file_get_contents($file), true)['transactions'][0];
        file_put_contents($file, json_encode(['transactions' => array_map(
            static fn (string $s): array => ['id' => "S-{$s}", 'status' => $s] + $sale, ['DECLINED', 'PENDING'])]));
        $stripe = $this->missed('stripe');
        $file = self::$web . "/fake/{$stripe['id']}.invoices";
        file_put_contents($file, str_replace('subscription_cycle', 'subscription_create', file_get_contents($file)));
        $this->assertSame(0, $this->job()['dailyCheck']['payments']);
        $this->assertSame([], $this->payments());
    }

    public function testAnAccountWaitingForAParentKeepsItsApprovedSignUp(): void
    {
        $id = $this->unfinished('I-CHILD', 'APPROVED', '-2 days');
        $this->sql("UPDATE tblUsers SET deletionRequestedAt = NOW(), deletionReason = 'age_rule', ageStatus = 'waiting_parent'
            WHERE userID = (SELECT userID FROM tblRenewalChoices WHERE choiceID = ?)", [$id]);
        $this->job();
        $this->assertSame('APPROVED', $this->there('I-CHILD')['status']);
    }
}
