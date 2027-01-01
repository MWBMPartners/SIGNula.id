<?php
/**
 * ============================================================================
 * 🧪 PayPal subscriptions, against a stand-in PayPal (#220, step 3)
 * ============================================================================
 *
 * The served copy gets a stand-in PayPal (state kept in files) and one extra
 * page that calls the PayPalProvider methods no page calls yet. The webhook and
 * return pages are the real ones.
 *
 * The stand-in follows PayPal's published SDK types for plans, subscriptions and
 * money. Catalogue products, webhook signature checking, event names and the
 * "approve" link are NOT in those types: a sandbox run must confirm them.
 *
 * @package SIGNula\Tests\Integration\Pages
 */

namespace SIGNula\Tests\Integration\Pages;

require_once __DIR__ . '/PageTestCase.php';

class PayPalSubscriptionPagesTest extends PageTestCase
{
    private static $paypal = null;
    private const SECRET = 'whsec_test_value';

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        file_put_contents(self::$web . '/fake_paypal.php', <<<'PHP'
<?php
$uri = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);
$method = $_SERVER["REQUEST_METHOD"];
$raw = file_get_contents("php://input");
$body = json_decode($raw, true) ?? [];
$requestID = $_SERVER["HTTP_PAYPAL_REQUEST_ID"] ?? "";
$dir = __DIR__ . "/fake";
@mkdir($dir);
$mode = (string) @file_get_contents("$dir/mode");
if (!str_contains($uri, "oauth2")) {
    file_put_contents("$dir/log", json_encode([$method, $uri, $requestID, $body]) . "\n", FILE_APPEND);
}
// The same request id gets the same answer, as PayPal does
$once = static function (callable $make) use ($dir, $requestID): array {
    $file = "$dir/req_" . md5($requestID);
    if ($requestID !== "" && is_file($file)) { return json_decode(file_get_contents($file), true); }
    $made = $make();
    if ($requestID !== "") { file_put_contents($file, json_encode($made)); }
    return $made;
};
$next = static function (string $kind) use ($dir): int {
    $n = (int) @file_get_contents("$dir/n_$kind") + 1;
    file_put_contents("$dir/n_$kind", (string) $n);
    return $n;
};
header("Content-Type: application/json");
if (str_contains($uri, "oauth2/token")) {
    echo json_encode(["access_token" => "t", "expires_in" => 3600]);
} elseif ($uri === "/v1/catalogs/products") {
    echo json_encode($once(static fn () => ["id" => "PROD-" . $next("product")]));
} elseif ($uri === "/v1/billing/plans") {
    echo json_encode($once(static fn () => ["id" => "P-" . $next("plan"), "status" => "ACTIVE"]));
} elseif ($uri === "/v1/billing/subscriptions") {
    $made = $once(static function () use ($next, $body, $dir): array {
        $id = "I-" . $next("sub");
        $made = ["id" => $id, "status" => "APPROVAL_PENDING", "plan_id" => $body["plan_id"], "custom_id" => $body["custom_id"],
            "links" => [["rel" => "approve", "href" => "https://example.com/approve/$id"]]];
        file_put_contents("$dir/$id", json_encode($made));
        return $made;
    });
    // Made, but the answer never arrives
    if ($mode === "lost") { http_response_code(500); exit; }
    echo json_encode($made);
} elseif (preg_match("#^/v1/billing/subscriptions/([^/]+)(/(cancel|suspend))?$#", $uri, $m)) {
    $file = "$dir/" . $m[1];
    if (!is_file($file) || $mode === "down") { http_response_code($mode === "down" ? 500 : 404); echo "{}"; exit; }
    $sub = json_decode(file_get_contents($file), true);
    if (empty($m[3])) { echo json_encode($sub); exit; }
    if ($mode === "refuse" || empty($body["reason"])) { http_response_code(422); echo "{}"; exit; }
    $sub["status"] = $m[3] === "cancel" ? "CANCELLED" : "SUSPENDED";
    file_put_contents($file, json_encode($sub));
    http_response_code(204);
} elseif ($uri === "/v2/checkout/orders") {
    $id = "ORDER-" . $next("order");
    file_put_contents("$dir/$id", json_encode(["amount" => $body["purchase_units"][0]["amount"]]));
    echo json_encode(["id" => $id, "status" => "CREATED", "links" => [["rel" => "approve", "href" => "https://example.com/pay/$id"]]]);
} elseif (preg_match("#^/v2/checkout/orders/(ORDER-[0-9]+)(/capture)?$#", $uri, $m)) {
    $order = json_decode(file_get_contents("$dir/" . $m[1]), true);
    $capture = ["id" => "CAP-" . $m[1], "status" => "COMPLETED", "amount" => $order["amount"]];
    echo json_encode(["id" => $m[1], "status" => empty($m[2]) ? "CREATED" : "COMPLETED"]
        + (empty($m[2]) ? [] : ["purchase_units" => [["payments" => ["captures" => [$capture]]]]]));
} elseif ($uri === "/v1/notifications/verify-webhook-signature") {
    file_put_contents("$dir/verify_sent", $raw);
    echo json_encode(["verification_status" => ($body["transmission_sig"] ?? "") === "good" ? "SUCCESS" : "FAILURE"]);
} else {
    http_response_code(404);
    echo "{}";
}
PHP);

        // The stand-in for the buyer pages still to be built (step 4)
        file_put_contents(self::$web . '/public_html/paypal_driver.php', <<<'PHP'
<?php
require_once dirname(__DIR__) . '/_config/config.php';
require_once SIGNULA_ROOT . '/private_html/payments/PayPalProvider.php';
$in = json_decode(file_get_contents('php://input'), true);
header('Content-Type: application/json');
echo json_encode(call_user_func_array(['PayPalProvider', $in['method']], $in['args']));
PHP);

        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr(stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);
        self::$paypal = proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:{$port}", self::$web . '/fake_paypal.php'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes
        );
        for ($i = 0; $i < 100 && !@fsockopen('127.0.0.1', $port); $i++) {
            usleep(50000);
        }

        // Point the served copy (never the source) at the stand-in
        $file = self::$web . '/private_html/payments/PayPalProvider.php';
        $source = (string) file_get_contents($file);
        $changed = str_replace('return self::SANDBOX_BASE_URL;', "return 'http://127.0.0.1:{$port}';", $source);
        self::assertNotSame($source, $changed);
        // Wait seconds, not half a minute, for a lock a test is holding
        $quick = str_replace("'SELECT GET_LOCK(?, 30) AS got'", "'SELECT GET_LOCK(?, 2) AS got'", $changed);
        self::assertNotSame($changed, $quick);
        file_put_contents($file, $quick);
        // A card payment that wrongly gets through goes to the stand-in, never to Stripe
        $file = self::$web . '/private_html/payments/StripeProvider.php';
        $source = (string) file_get_contents($file);
        $changed = str_replace("'https://api.stripe.com/v1/'", "'http://127.0.0.1:{$port}/v1/'", $source);
        self::assertNotSame($source, $changed);
        file_put_contents($file, $changed);
        $file = self::$web . '/private_html/payments/CoinbaseProvider.php';
        $source = (string) file_get_contents($file);
        $changed = str_replace('https://api.commerce.coinbase.com', "http://127.0.0.1:{$port}", $source);
        self::assertNotSame($source, $changed);
        file_put_contents($file, $changed);
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$paypal) {
            proc_terminate(self::$paypal);
            proc_close(self::$paypal);
            self::$paypal = null;
        }
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        $this->truncateTables = array_merge($this->truncateTables, ['tblInboundWebhooks', 'tblPayments', 'tblSubscriptions',
            'tblBillingAttempts', 'tblInvoices', 'tblBillingSchedule', 'tblEmailQueue', 'tblRenewalChoices', 'tblProviderPlans',
            'tblDiscountCodes']);
        parent::setUp();
        exec('rm -rf ' . escapeshellarg(self::$web . '/fake'));
        mkdir(self::$web . '/fake');
        $this->sql("DELETE FROM tblSettings WHERE settingKey LIKE 'payment.paypal.product.%'");
        foreach (['payment.paypal.webhook_id', 'payment.paypal.client_id', 'payment.paypal.client_secret'] as $key) {
            $this->setting($key, \SecurityUtils::encrypt(self::SECRET));
            $this->sql('UPDATE tblSettings SET isSensitive = 1 WHERE settingKey = ?', [$key]);
        }
        $this->setting('payment.paypal.mode', 'sandbox');
        $this->setting('payment.paypal.enabled', '1');
        $this->setting('payment.tax_enabled', '1');
        $this->setting('payment.tax_rate', '20.00');
        $this->setting('payment.invoice.vat_number', 'GB123456789');
        $this->setting('payment.price_listing', 'exclusive');
    }

    // ------------------------------------------------------------------ helpers

    private function call(string $method, mixed ...$args): array
    {
        $answer = $this->http('POST', '/paypal_driver', (string) json_encode(['method' => $method, 'args' => $args]));
        $decoded = json_decode($answer['body'], true);
        $this->assertIsArray($decoded, $answer['body']);
        return $decoded;
    }

    /** A paid tier costing 10.00 a month, 100.00 a year, before 20% VAT */
    private function tier(): int
    {
        $id = (int) $this->value("SELECT tierID FROM tblSubscriptionTiers WHERE tierSlug = 'sub-test'");
        if ($id) {
            $this->sql('UPDATE tblSubscriptionTiers SET monthlyPrice = 10.00 WHERE tierID = ?', [$id]);
            return $id;
        }
        return $this->insertRecord('tblSubscriptionTiers', ['tierName' => 'Sub test', 'tierSlug' => 'sub-test',
            'monthlyPrice' => '10.00', 'yearlyPrice' => '100.00', 'currency' => 'GBP', 'features' => '[]', 'isActive' => 1,
            'trialDays' => 30]);
    }

    private function start(int $userID, string $cycle = 'monthly', array $more = []): array
    {
        return $this->call('createSubscription', $this->tier(), $cycle, 'https://example.com/back', 'https://example.com/no',
            $more + ['userID' => $userID, 'autoRenew' => true, 'wording' => 'Renews every month until you cancel.']);
    }

    private function started(int $userID, string $cycle = 'monthly'): string
    {
        $answer = $this->start($userID, $cycle);
        $this->assertTrue($answer['success'], json_encode($answer));
        return $answer['subscriptionID'];
    }

    private static function day(int $time): string
    {
        return gmdate('Y-m-d', $time);
    }

    private static function when(int $time): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', $time);
    }

    private function atPayPal(string $id, array $changes): void
    {
        $file = self::$web . "/fake/{$id}";
        file_put_contents($file, json_encode(array_merge(json_decode(file_get_contents($file), true), $changes)));
    }

    /** The buyer approves and PayPal takes the first payment */
    private function paid(string $id, string $value = '12.00', ?int $next = null): void
    {
        $this->atPayPal($id, ['status' => 'ACTIVE', 'billing_info' => [
            'last_payment' => ['amount' => ['value' => $value, 'currency_code' => 'GBP'], 'time' => self::when(time())],
            'next_billing_time' => self::when($next ?? strtotime('+1 month')), 'failed_payments_count' => 0]]);
    }

    private function webhook(string $event, string $type, array $resource): array
    {
        return $this->http('POST', '/webhooks/paypal',
            (string) json_encode(['id' => $event, 'event_type' => $type, 'resource' => $resource]), $this->paypalHeaders());
    }

    private function paypalHeaders(string $sig = 'good'): array
    {
        return ['Content-Type: application/json', 'PAYPAL-AUTH-ALGO: SHA256withRSA', 'PAYPAL-CERT-URL: https://example.com/c',
            'PAYPAL-TRANSMISSION-ID: t1', "PAYPAL-TRANSMISSION-SIG: {$sig}", 'PAYPAL-TRANSMISSION-TIME: 2030-01-01T00:00:00Z'];
    }

    private function sale(string $sale, string $sub, ?int $time = null, string $event = '', string $value = '12.00'): void
    {
        $answer = $this->webhook($event ?: "WH-{$sale}", 'PAYMENT.SALE.COMPLETED', ['id' => $sale, 'billing_agreement_id' => $sub,
            'create_time' => self::when($time ?? time()), 'amount' => ['total' => $value, 'currency' => 'GBP']]);
        $this->assertSame(200, $answer['status'], $answer['body']);
    }

    private function plans(int $userID): array
    {
        return $this->sql('SELECT * FROM tblSubscriptions WHERE userID = ?', [$userID]);
    }

    private function payments(int $userID): array
    {
        return $this->sql('SELECT * FROM tblPayments WHERE userID = ?', [$userID]);
    }

    /** Requests the stand-in received for a path */
    private function sent(string $path): array
    {
        $lines = is_file(self::$web . '/fake/log') ? file(self::$web . '/fake/log', FILE_IGNORE_NEW_LINES) : [];
        return array_values(array_filter(array_map(static fn (string $l): array => json_decode($l, true), $lines),
            static fn (array $r): bool => $r[0] === 'POST' && $r[1] === $path));
    }

    // ------------------------------------------------------------------ starting

    public function testStartingRecordsWhatWasAgreedAndSwitchesNothingOn(): void
    {
        $user = $this->user()['userID'];
        $answer = $this->start($user);
        $this->assertTrue($answer['success'], json_encode($answer));
        $this->assertSame('https://example.com/approve/' . $answer['subscriptionID'], $answer['approvalURL']);

        $choice = $this->sql('SELECT * FROM tblRenewalChoices')[0];
        $this->assertSame([$user, 1, '12.00', '2.00', '20.00', 'GBP', 'Renews every month until you cancel.', $answer['subscriptionID'], null],
            [(int) $choice['userID'], (int) $choice['autoRenew'], $choice['price'], $choice['taxAmount'], $choice['taxRate'],
                $choice['currency'], $choice['wording'], $choice['providerSubscriptionID'], $choice['subscriptionID']]);
        $this->assertLessThan(120, abs(time() - strtotime($choice['agreedAt'] . ' UTC')));
        $this->assertSame([], $this->plans($user));
        $this->assertSame([], $this->payments($user));

        $plan = $this->sent('/v1/billing/plans')[0][3];
        $this->assertSame(['value' => '12.00', 'currency_code' => 'GBP'], $plan['billing_cycles'][0]['pricing_scheme']['fixed_price']);
        // PayPal is sent the whole price and no tax rate of its own (#234)
        $this->assertArrayNotHasKey('taxes', $plan);
    }

    public function testARenewingPlanWithVatIncludedIsAskedForAtTheListedPrice(): void
    {
        $this->setting('payment.price_listing', 'inclusive');
        $this->tier();
        $this->sql("UPDATE tblSubscriptionTiers SET monthlyPrice = 9.99 WHERE tierSlug = 'sub-test'");
        $answer = $this->call('createSubscription', (int) $this->value("SELECT tierID FROM tblSubscriptionTiers WHERE tierSlug = 'sub-test'"),
            'monthly', 'https://example.com/back', 'https://example.com/no',
            ['userID' => $this->user()['userID'], 'autoRenew' => true, 'wording' => 'w', 'price' => '9.99']);
        $this->assertTrue($answer['success'], json_encode($answer));
        $choice = $this->sql('SELECT price, taxAmount FROM tblRenewalChoices')[0];
        $this->assertSame(['9.99', '1.67'], [$choice['price'], $choice['taxAmount']]);
        $this->assertSame('9.99', $this->sent('/v1/billing/plans')[0][3]['billing_cycles'][0]['pricing_scheme']['fixed_price']['value']);
    }

    public function testOneProductAndOnePlanForEachPrice(): void
    {
        $this->started($this->user()['userID']);
        $this->started($this->user()['userID']);
        $this->assertCount(1, $this->sent('/v1/billing/plans'));
        $this->started($this->user()['userID'], 'yearly');
        $this->assertCount(2, $this->sent('/v1/billing/plans'));

        // A new price is a new plan; the one product is used again
        $this->setting('payment.tax_rate', '10.00');
        $this->started($this->user()['userID']);
        $this->assertCount(3, $this->sent('/v1/billing/plans'));
        $this->assertCount(1, $this->sent('/v1/catalogs/products'));
        $this->assertSame(3, (int) $this->value('SELECT COUNT(*) FROM tblProviderPlans'));
    }

    public function testNothingIsStartedWithoutAgreementOrAtAnotherPrice(): void
    {
        $user = $this->user()['userID'];
        foreach ([['autoRenew' => false], ['wording' => ' '], ['price' => '11.00']] as $wrong) {
            $this->assertFalse($this->start($user, 'monthly', $wrong)['success'], json_encode($wrong));
        }
        $this->assertSame([], $this->sent('/v1/billing/subscriptions'));
        $this->assertSame(0, (int) $this->value('SELECT COUNT(*) FROM tblRenewalChoices'));
        $this->assertTrue($this->start($user, 'monthly', ['price' => '12.00'])['success']);
    }

    public function testSomebodyWithARunningPlanCannotStartAnother(): void
    {
        $user = $this->user()['userID'];
        $this->insertRecord('tblSubscriptions', ['userID' => $user, 'tierID' => 2, 'subscriptionStatus' => 'active',
            'startDate' => self::day(time()), 'currentPeriodStart' => self::day(time()), 'currentPeriodEnd' => self::day(strtotime('+1 month'))]);
        $this->assertFalse($this->start($user)['success']);
        $this->assertSame([], $this->sent('/v1/billing/subscriptions'));
    }

    public function testAskingAgainGivesTheSameSubscription(): void
    {
        $user = $this->user()['userID'];
        $first = $this->started($user);
        $this->assertSame($first, $this->started($user));
        $this->assertCount(1, $this->sent('/v1/billing/subscriptions'));
    }

    public function testALostAnswerDoesNotMakeASecondSubscription(): void
    {
        $user = $this->user()['userID'];
        file_put_contents(self::$web . '/fake/mode', 'lost');
        $this->assertFalse($this->start($user)['success']);
        file_put_contents(self::$web . '/fake/mode', '');
        $this->assertSame('I-1', $this->started($user));
        $this->assertFileDoesNotExist(self::$web . '/fake/I-2');
        $this->assertSame(1, (int) $this->value('SELECT COUNT(*) FROM tblRenewalChoices'));
    }

    public function testChoosingAgainCancelsTheEarlierOneAndItNeverSwitchesOn(): void
    {
        $user = $this->user()['userID'];
        $monthly = $this->started($user);
        $yearly = $this->started($user, 'yearly');
        $this->assertNotSame($monthly, $yearly);
        $this->assertCount(1, $this->sent("/v1/billing/subscriptions/{$monthly}/cancel"));

        // PayPal takes money for it all the same
        $this->paid($monthly);
        $this->sale('SALE-OLD', $monthly);
        $this->assertSame([], $this->plans($user));
        $payments = $this->payments($user);
        $this->assertCount(1, $payments);
        $this->assertSame([null, 'completed'], [$payments[0]['subscriptionID'], $payments[0]['status']]);
    }

    // ------------------------------------------------------------------ switching on

    public function testComingBackSwitchesThePlanOnOnlyWhenPaidAndOnlyForItsBuyer(): void
    {
        $user = $this->user()['userID'];
        $id = $this->started($user);
        $this->login($user);
        $this->assertStringContainsString('has not taken the first payment', $this->http('GET', "/checkout/success?provider=paypal&subscription_id={$id}")['body']);
        $this->assertSame([], $this->plans($user));

        $this->paid($id, next: strtotime('+1 month +1 day'));
        $other = $this->user()['userID'];
        $this->login($other, 'two');
        $this->http('GET', "/checkout/success?provider=paypal&subscription_id={$id}", browser: 'two');
        $this->assertSame([], $this->plans($user));
        $this->assertSame([], $this->plans($other));

        $this->assertStringContainsString('subscription is on', $this->http('GET', "/checkout/success?provider=paypal&subscription_id={$id}")['body']);
        $this->http('GET', "/checkout/success?provider=paypal&subscription_id={$id}");
        $plans = $this->plans($user);
        $this->assertCount(1, $plans);
        $this->assertSame(['active', '12.00', 1, $id, self::day(strtotime('+1 month +1 day')), null],
            [$plans[0]['subscriptionStatus'], $plans[0]['amount'], (int) $plans[0]['autoRenew'],
                $plans[0]['paymentProviderSubscriptionID'], $plans[0]['currentPeriodEnd'], $plans[0]['trialEndsAt']]);
    }

    public function testThePaymentIsRecordedOnceAndTheFirstOneAddsNoSecondPeriod(): void
    {
        $user = $this->user()['userID'];
        $id = $this->started($user);
        $end = strtotime('+1 month');
        $this->paid($id, next: $end);
        $this->assertSame('active', $this->call('finishSubscription', $user, $id)['outcome']);

        $this->sale('SALE-1', $id);
        $this->sale('SALE-1', $id);                      // the same message again
        $this->sale('SALE-1', $id, event: 'WH-OTHER');   // the same sale, announced again

        $payments = $this->payments($user);
        $this->assertCount(1, $payments);
        $this->assertSame(['12.00', '2.00', '10.00', 'completed'],
            [$payments[0]['amount'], $payments[0]['taxAmount'], $payments[0]['netAmount'], $payments[0]['status']]);
        $this->assertSame(self::day($end), $this->plans($user)[0]['currentPeriodEnd']);
    }

    public function testThePaymentMessageMayArriveFirst(): void
    {
        $user = $this->user()['userID'];
        $id = $this->started($user);
        $end = strtotime('+1 month');
        $this->paid($id, next: $end);

        $this->sale('SALE-1', $id);
        $this->assertSame('active', $this->call('finishSubscription', $user, $id)['outcome']);
        $this->assertSame(200, $this->webhook('WH-A', 'BILLING.SUBSCRIPTION.ACTIVATED', ['id' => $id])['status']);

        $this->assertCount(1, $this->plans($user));
        $this->assertCount(1, $this->payments($user));
        $this->assertSame(['active', self::day($end)],
            [$this->plans($user)[0]['subscriptionStatus'], $this->plans($user)[0]['currentPeriodEnd']]);
    }

    public function testAnActivationMessageSwitchesOnOnlyWhenMoneyWasTaken(): void
    {
        $user = $this->user()['userID'];
        $id = $this->started($user);
        $this->atPayPal($id, ['status' => 'ACTIVE']);
        $this->assertSame(200, $this->webhook('WH-A', 'BILLING.SUBSCRIPTION.ACTIVATED', ['id' => $id])['status']);
        $this->assertSame([], $this->plans($user));

        $this->paid($id);
        $this->assertSame(200, $this->webhook('WH-B', 'BILLING.SUBSCRIPTION.ACTIVATED', ['id' => $id])['status']);
        $this->assertSame('active', $this->plans($user)[0]['subscriptionStatus']);
    }

    public function testWhilePayPalCannotBeReadTheMessageIsAskedForAgain(): void
    {
        $user = $this->user()['userID'];
        $id = $this->started($user);
        $this->paid($id);
        file_put_contents(self::$web . '/fake/mode', 'down');
        $resource = ['id' => 'SALE-1', 'billing_agreement_id' => $id, 'create_time' => self::when(time()),
            'amount' => ['total' => '12.00', 'currency' => 'GBP']];
        $this->assertSame(500, $this->webhook('WH-1', 'PAYMENT.SALE.COMPLETED', $resource)['status']);
        file_put_contents(self::$web . '/fake/mode', '');
        $this->assertSame(200, $this->webhook('WH-1', 'PAYMENT.SALE.COMPLETED', $resource)['status']);
        $this->assertCount(1, $this->plans($user));
        $this->assertCount(1, $this->payments($user));
    }

    public function testWhatDoesNotMatchTheAgreementIsNotSwitchedOn(): void
    {
        foreach (['custom_id' => ['custom_id' => 'choice:999999'], 'plan' => ['plan_id' => 'P-OTHER'], 'amount' => []] as $what => $change) {
            $user = $this->user()['userID'];
            $id = $this->started($user);
            $this->paid($id, $what === 'amount' ? '1.00' : '12.00');
            if ($change) {
                $this->atPayPal($id, $change);
            }
            $this->assertSame('refused', $this->call('finishSubscription', $user, $id)['outcome'], $what);
            $this->assertSame([], $this->plans($user), $what);
        }
    }

    public function testASecondPlanIsCancelledAndItsMoneyRecordedForRefund(): void
    {
        $user = $this->user()['userID'];
        $id = $this->started($user);
        // The buyer gets a plan another way before approving this one
        $this->insertRecord('tblSubscriptions', ['userID' => $user, 'tierID' => 2, 'subscriptionStatus' => 'active',
            'startDate' => self::day(time()), 'currentPeriodStart' => self::day(time()), 'currentPeriodEnd' => self::day(strtotime('+1 month'))]);
        $this->paid($id);

        $this->assertSame('duplicate', $this->call('finishSubscription', $user, $id)['outcome']);
        $this->sale('SALE-D', $id);
        $this->sale('SALE-D', $id, event: 'WH-AGAIN');

        $this->assertCount(1, $this->plans($user));
        $this->assertNotEmpty($this->sent("/v1/billing/subscriptions/{$id}/cancel"));
        $payments = $this->payments($user);
        $this->assertCount(1, $payments);
        $this->assertSame([null, 'completed', 'SALE-D'],
            [$payments[0]['subscriptionID'], $payments[0]['status'], $payments[0]['transactionID']]);
    }

    public function testAPaidEarlierSubscriptionStopsANewOne(): void
    {
        $user = $this->user()['userID'];
        $id = $this->started($user);
        $this->paid($id);
        $this->assertFalse($this->start($user, 'yearly')['success']);
        $this->assertCount(1, $this->sent('/v1/billing/subscriptions'));
        $this->assertSame('active', $this->plans($user)[0]['subscriptionStatus']);
    }

    /** The return, the activation message and the payment message must take turns */
    public function testNothingIsSwitchedOnWhileAnotherRequestHoldsTheBuyer(): void
    {
        $user = $this->user()['userID'];
        $id = $this->started($user);
        $this->paid($id);
        $this->value("SELECT GET_LOCK('signula_buy_{$user}', 0)");
        try {
            $this->assertSame('retry', $this->call('activateSubscription', $id)['outcome']);
            $this->assertSame([], $this->plans($user));
        } finally {
            $this->value("SELECT RELEASE_LOCK('signula_buy_{$user}')");
        }
    }

    // ------------------------------------------------------------------ renewals

    /** A plan switched on a month ago, with its first payment on record */
    private function monthOld(int $user): array
    {
        $id = $this->started($user);
        $this->paid($id);
        $this->call('finishSubscription', $user, $id);
        $this->sale('SALE-1', $id, strtotime('-1 month'));
        $this->sql('UPDATE tblSubscriptions SET startDate = ?, currentPeriodStart = ?, currentPeriodEnd = ? WHERE userID = ?',
            [self::day(strtotime('-1 month')), self::day(strtotime('-1 month')), self::day(time()), $user]);
        return [$id, $this->plans($user)[0]];
    }

    public function testARenewalTakesPayPalsNextDate(): void
    {
        $user = $this->user()['userID'];
        [$id] = $this->monthOld($user);
        $this->paid($id, next: strtotime('+1 month -1 day'));

        $this->sale('SALE-2', $id);
        $this->assertSame(self::day(strtotime('+1 month -1 day')), $this->plans($user)[0]['currentPeriodEnd']);
        // Last month's payment told again changes nothing
        $this->sale('SALE-1', $id, strtotime('-1 month'), 'WH-LATE');
        $this->assertSame(self::day(strtotime('+1 month -1 day')), $this->plans($user)[0]['currentPeriodEnd']);
        $this->assertCount(2, $this->payments($user));
    }

    public function testARenewalBeforePayPalMovesItsDateOnGivesOneCycleFromThePayment(): void
    {
        $user = $this->user()['userID'];
        [$id] = $this->monthOld($user);
        $this->paid($id, next: time());
        $this->sale('SALE-2', $id);
        $this->assertSame(self::day(strtotime('+1 month')), $this->plans($user)[0]['currentPeriodEnd']);
    }

    public function testALatePaymentNeverGivesPayPalsFollowingCycleToo(): void
    {
        $user = $this->user()['userID'];
        [$id] = $this->monthOld($user);
        // PayPal's date is already two cycles past the payment being told
        $this->paid($id, next: strtotime('+2 months'));
        $this->sale('SALE-2', $id);
        $this->assertSame(self::day(strtotime('+1 month')), $this->plans($user)[0]['currentPeriodEnd']);
    }

    public function testAFailedPaymentStartsTheSevenDaysAndAPaidOneEndsThem(): void
    {
        $user = $this->user()['userID'];
        [$id] = $this->monthOld($user);
        $this->atPayPal($id, ['billing_info' => ['failed_payments_count' => 1]]);
        $this->assertSame(200, $this->webhook('WH-F', 'BILLING.SUBSCRIPTION.PAYMENT.FAILED', ['id' => $id])['status']);
        $this->assertSame('past_due', $this->plans($user)[0]['subscriptionStatus']);

        $this->paid($id);
        $this->sale('SALE-2', $id);
        $this->assertSame('active', $this->plans($user)[0]['subscriptionStatus']);

        // The failure told again, after it was paid
        $this->assertSame(200, $this->webhook('WH-F2', 'BILLING.SUBSCRIPTION.PAYMENT.FAILED', ['id' => $id])['status']);
        $this->assertSame('active', $this->plans($user)[0]['subscriptionStatus']);
    }

    public function testMoneyOnACancelledPlanIsRecordedAndThePlanStaysCancelled(): void
    {
        $user = $this->user()['userID'];
        [$id] = $this->monthOld($user);
        $this->sql("UPDATE tblSubscriptions SET subscriptionStatus = 'cancelled' WHERE userID = ?", [$user]);
        $this->atPayPal($id, ['status' => 'CANCELLED']);
        $this->sale('SALE-2', $id);
        $this->sale('SALE-2', $id, event: 'WH-AGAIN');
        $this->assertSame(['cancelled', self::day(time())],
            [$this->plans($user)[0]['subscriptionStatus'], $this->plans($user)[0]['currentPeriodEnd']]);
        $this->assertCount(2, $this->payments($user));
    }

    // ------------------------------------------------------------------ cancel, suspend, signature

    public function testCancelAndSuspend(): void
    {
        $user = $this->user()['userID'];
        $id = $this->started($user);
        $this->assertTrue($this->call('suspendSubscription', $id, 'Renewal switched off')['success']);
        $this->assertSame(['reason' => 'Renewal switched off'], $this->sent("/v1/billing/subscriptions/{$id}/suspend")[0][3]);
        $this->assertTrue($this->call('cancelSubscription', $id, 'Asked to')['success']);

        // PayPal refusing is success when it is already stopped, not otherwise
        file_put_contents(self::$web . '/fake/mode', 'refuse');
        $this->assertTrue($this->call('cancelSubscription', $id, 'Again')['success']);
        $this->atPayPal($id, ['status' => 'ACTIVE']);
        $this->assertFalse($this->call('cancelSubscription', $id, 'Again')['success']);
    }

    // ------------------------------------------------------------------ the checkout choice (step 4)

    /** Sign in and look at the checkout page */
    private function checkout(int $userID, string $query = ''): string
    {
        $this->login($userID);
        $this->tier();
        return $this->http('GET', '/checkout?tier=sub-test&cycle=monthly' . $query)['body'];
    }

    private function xpath(string $body): \DOMXPath
    {
        $document = new \DOMDocument();
        @$document->loadHTML('<?xml encoding="utf-8">' . $body);
        return new \DOMXPath($document);
    }

    /** The PayPal pay button shown when the box is ticked ('on') or not ('off') */
    private function button(string $body, string $when): ?\DOMElement
    {
        $found = $this->xpath($body)->query("//div[@id='paypal-pane']/div[contains(@class, 'when-{$when}')]//button[@name='pay']");
        return $found->length ? $found->item(0) : null;
    }

    private function ticked(string $body): bool
    {
        return $this->xpath($body)->query("//input[@id='autoRenew']")->item(0)->hasAttribute('checked');
    }

    /** Press a button of a page, with the box ticked or not */
    private function press(string $pay, bool $box, array $more = []): array
    {
        return $this->post('/checkout/process', $more + ['tier' => 'sub-test', 'cycle' => 'monthly', 'pay' => $pay]
            + ($box ? ['auto_renew' => '1'] : []));
    }

    private function refused(array $answer, string $why): void
    {
        $this->assertStringStartsWith('/checkout?', $answer['location'], 'a payment was started');
        // The reason shown at the top, not words elsewhere on the page
        $alert = $this->xpath($this->http('GET', $answer['location'])['body'])->query("//div[contains(@class, 'alert-danger')]");
        $this->assertSame(1, $alert->length);
        $this->assertStringContainsString($why, $alert->item(0)->textContent);
    }

    private function sentToPay(): int
    {
        return count($this->sent('/v2/checkout/orders')) + count($this->sent('/v1/billing/subscriptions'));
    }

    public function testTheBoxStartsAsTheSettingSaysAndStaysAsTheBuyerLeftIt(): void
    {
        $user = $this->user()['userID'];
        $body = $this->checkout($user);
        $this->assertTrue($this->ticked($body));
        $this->assertStringContainsString('.renew-box:not(:checked) ~ .tab-content .when-on', $body);
        $this->assertStringContainsString('<noscript>', $body);
        $this->assertFalse($this->ticked($this->checkout($user, '&renew=0')));

        $this->setting('payment.auto_renew_default', '0');
        $this->sql("UPDATE tblSettings SET settingType = 'boolean' WHERE settingKey = 'payment.auto_renew_default'");
        try {
            $this->assertFalse($this->ticked($this->checkout($user)));
            $this->assertTrue($this->ticked($this->checkout($user, '&renew=1')));
        } finally {
            $this->setting('payment.auto_renew_default', '1');
        }
    }

    public function testTickedMakesASubscriptionAndRecordsTheWordsShown(): void
    {
        $user = $this->user()['userID'];
        $body = $this->checkout($user);
        $button = $this->button($body, 'on');
        $this->assertSame('Subscribe and pay £12.00 now, then £12.00 every month', trim($button->textContent));

        $answer = $this->press($button->getAttribute('value'), true);
        $this->assertSame('https://example.com/approve/I-1', $answer['location']);
        $this->assertSame([], $this->sent('/v2/checkout/orders'));

        $choice = $this->sql('SELECT * FROM tblRenewalChoices')[0];
        $this->assertSame([1, '12.00', '2.00', 'paypal', 'I-1'], [(int) $choice['autoRenew'], $choice['price'],
            $choice['taxAmount'], $choice['provider'], $choice['providerSubscriptionID']]);
        $this->assertLessThan(120, abs(time() - strtotime($choice['agreedAt'] . ' UTC')));
        // Every word recorded was on the page
        $shown = preg_replace('/\s+/', ' ', $this->xpath($body)->query("//div[@id='paypal-pane']/div[contains(@class, 'when-on')]")->item(0)->textContent);
        foreach (explode("\n", $choice['wording']) as $line) {
            $this->assertStringContainsString($line, $shown);
        }
        $this->assertStringContainsString('including £2.00 VAT (20%)', $choice['wording']);
        $this->assertStringContainsString('on the Billing page', $choice['wording']);
        foreach (['14 days', 'We e-mail you 7 days before each renewal', 'Withdraw from contract here', 'Sold by '] as $words) {
            $this->assertStringContainsString($words, $choice['wording']);
        }
    }

    public function testUntickedIsOnePaymentAndItsRecordPointsAtThePlan(): void
    {
        $user = $this->user()['userID'];
        $body = $this->checkout($user);
        $button = $this->button($body, 'off');
        $this->assertSame('Pay £12.00 once', trim($button->textContent));

        $this->assertSame('https://example.com/pay/ORDER-1', $this->press($button->getAttribute('value'), false)['location']);
        $this->assertSame([], $this->sent('/v1/billing/subscriptions'));
        $choice = $this->sql('SELECT * FROM tblRenewalChoices')[0];
        $this->assertSame([0, '12.00', null, null], [(int) $choice['autoRenew'], $choice['price'],
            $choice['providerSubscriptionID'], $choice['subscriptionID']]);
        $this->assertStringStartsWith("Pay £12.00 once\n", $choice['wording']);

        $this->assertStringContainsString('does not renew automatically', $this->http('GET', '/checkout/success?provider=paypal')['body']);
        $this->assertSame([0, (int) $this->plans($user)[0]['subscriptionID']],
            [(int) $this->plans($user)[0]['autoRenew'], (int) $this->value('SELECT subscriptionID FROM tblRenewalChoices')]);
    }

    public function testAButtonThatDoesNotMatchTheBoxOrThePriceStartsNothing(): void
    {
        $user = $this->user()['userID'];
        $body = $this->checkout($user);
        [$on, $off] = [$this->button($body, 'on')->getAttribute('value'), $this->button($body, 'off')->getAttribute('value')];

        $this->refused($this->press($on, false), 'did not match');
        $this->refused($this->press($off, true), 'did not match');
        $this->refused($this->press('paypal:', true), 'did not match');
        $this->sql("UPDATE tblSubscriptionTiers SET monthlyPrice = 11.00 WHERE tierSlug = 'sub-test'");
        $this->refused($this->press($on, true), 'did not match');
        $this->refused($this->press($off, false), 'did not match');

        $this->assertSame(0, $this->sentToPay());
        $this->assertSame(0, (int) $this->value('SELECT COUNT(*) FROM tblRenewalChoices'));
    }

    public function testADiscountCodeIsForOnePaymentOnly(): void
    {
        $this->insertRecord('tblDiscountCodes', ['code' => 'HALF', 'discountType' => 'percentage', 'discountValue' => '50',
            'isActive' => 1, 'validFrom' => '2020-01-01 00:00:00']);
        $user = $this->user()['userID'];
        $body = $this->checkout($user, '&discount=HALF');
        $this->assertNull($this->button($body, 'on'));
        $this->assertStringContainsString('cannot be used with automatic renewal', $body);
        $button = $this->button($body, 'off');
        $this->assertSame('Pay £6.00 once', trim($button->textContent));

        $this->refused($this->press($button->getAttribute('value'), true, ['discount_code' => 'HALF']), 'cannot be used with automatic renewal');
        $this->assertSame(0, $this->sentToPay());
        $this->assertNotSame('', $this->press($button->getAttribute('value'), false, ['discount_code' => 'HALF'])['location']);
        $this->assertSame('6.00', $this->sent('/v2/checkout/orders')[0][3]['purchase_units'][0]['amount']['value']);
        $this->assertSame('6.00', $this->value('SELECT price FROM tblRenewalChoices'));
    }

    public function testCryptocurrencyIsNotTakenWithTheBoxTicked(): void
    {
        $this->setting('payment.crypto.enabled', '1');
        try {
            $this->checkout($this->user()['userID']);
            $this->refused($this->press('coinbase', true), 'cannot renew automatically');
        } finally {
            $this->setting('payment.crypto.enabled', '0');
        }
    }

    /** A buyer with an unfinished subscription who now wants one payment */
    private function leftUnfinished(): array
    {
        $user = $this->user()['userID'];
        $id = $this->started($user);
        $off = $this->button($this->checkout($user), 'off')->getAttribute('value');
        return [$user, $id, $off];
    }

    public function testAnUnfinishedSubscriptionIsSeenToBeforeACardOrCryptocurrency(): void
    {
        $this->leftUnfinished();
        file_put_contents(self::$web . '/fake/mode', 'refuse');
        foreach (['stripe.enabled' => '1', 'stripe.secret_key' => 'sk_test_only', 'crypto.enabled' => '1',
            'crypto.api_key' => 'only-a-test'] as $key => $value) {
            $this->setting("payment.{$key}", $value);
        }
        try {
            $card = $this->payValue('sub-test', 'stripe', true);
            $this->refused($this->press($card, true), 'did not finish');
            $this->refused($this->press('coinbase', false), 'did not finish');
            $this->assertSame(0, (int) $this->value("SELECT COUNT(*) FROM tblRenewalChoices WHERE provider = 'stripe'"));
        } finally {
            $this->setting('payment.stripe.enabled', '0');
            $this->setting('payment.crypto.enabled', '0');
        }
    }

    public function testWithPayPalOffOnlyARecentUnfinishedSubscriptionStillBlocks(): void
    {
        $user = $this->user()['userID'];
        $this->started($user);
        $this->setting('payment.paypal.enabled', '0');
        file_put_contents(self::$web . '/fake/mode', 'down');
        // The answer is a sentence or nothing, so call() (arrays only) will not do
        $settle = fn (): ?string => json_decode($this->http('POST', '/paypal_driver',
            (string) json_encode(['method' => 'settleEarlierSubscriptions', 'args' => [$user]]))['body'], true);
        $this->assertStringContainsString('could not be asked', (string) $settle());
        $this->sql('UPDATE tblRenewalChoices SET agreedAt = agreedAt - INTERVAL 4 HOUR');
        $this->assertNull($settle());
        // Still on, it goes on blocking: PayPal could be asked later
        $this->setting('payment.paypal.enabled', '1');
        $this->assertNotNull($settle());
    }

    public function testEnterOnTheBoxBuysNothing(): void
    {
        $user = $this->user()['userID'];
        $body = $this->checkout($user);
        $buttons = $this->xpath($body)->query("//form[@id='checkoutForm']//button[@type='submit']");
        $first = $buttons->item(0);
        // The button Enter presses: the first one, and it must not be disabled
        $this->assertSame(['pay', '', false], [$first->getAttribute('name'), $first->getAttribute('value'), $first->hasAttribute('disabled')]);
        $this->refused($this->press('', true), 'Press one of the pay buttons');
        $this->assertSame(0, $this->sentToPay());
        $this->assertSame(0, (int) $this->value('SELECT COUNT(*) FROM tblRenewalChoices'));
    }

    public function testACodeThatPayPalCannotTakeCanBeRemoved(): void
    {
        $body = $this->checkout($this->user()['userID'], '&discount=NOSUCH&renew=0');
        $links = $this->xpath($body)->query("//div[@id='paypal-pane']/div[contains(@class, 'when-off')]//a[text()='Remove the code']");
        $this->assertSame(1, $links->length);
        $this->assertStringNotContainsString('discount=', $links->item(0)->getAttribute('href'));
        // And beside the code box, whichever way of paying is in view
        $beside = $this->xpath($body)->query("//div[@id='discountMessage']/following-sibling::div/a[text()='Remove the code']");
        $this->assertSame(1, $beside->length);
        $this->assertStringContainsString('renew=0', $beside->item(0)->getAttribute('href'));
    }

    public function testAnUnfinishedSubscriptionIsCancelledBeforeAOnePayment(): void
    {
        [, $id, $off] = $this->leftUnfinished();
        $this->assertStringContainsString('/pay/', $this->press($off, false)['location']);
        $this->assertCount(1, $this->sent("/v1/billing/subscriptions/{$id}/cancel"));
        $this->assertNotNull($this->value('SELECT closedAt FROM tblRenewalChoices WHERE providerSubscriptionID = ?', [$id]));
    }

    public function testOneThatCannotBeCancelledStopsAPaymentUntilItIsAbandoned(): void
    {
        [, $id, $off] = $this->leftUnfinished();
        file_put_contents(self::$web . '/fake/mode', 'refuse');
        $this->refused($this->press($off, false), 'did not finish');
        $this->assertSame([], $this->sent('/v2/checkout/orders'));

        $this->sql('UPDATE tblRenewalChoices SET agreedAt = agreedAt - INTERVAL 4 HOUR');
        $this->assertStringContainsString('/pay/', $this->press($off, false)['location']);
        $this->assertNotNull($this->value('SELECT closedAt FROM tblRenewalChoices WHERE providerSubscriptionID = ?', [$id]));
    }

    public function testAnApprovedOrPaidSubscriptionStopsAOnePayment(): void
    {
        [$user, $id, $off] = $this->leftUnfinished();
        $this->atPayPal($id, ['status' => 'APPROVED']);
        $this->refused($this->press($off, false), 'still processing');
        $this->paid($id);
        $this->refused($this->press($off, false), 'has gone through');
        $this->assertSame([], $this->sent('/v2/checkout/orders'));
        $this->assertSame('active', $this->plans($user)[0]['subscriptionStatus']);
    }

    public function testAOnePaymentIsNotCapturedWhileASubscriptionStartedSinceMayStillBeApproved(): void
    {
        $user = $this->user()['userID'];
        $off = $this->button($this->checkout($user), 'off')->getAttribute('value');
        $this->press($off, false);
        // Another tab: a subscription, which PayPal then will not cancel
        $this->started($user);
        file_put_contents(self::$web . '/fake/mode', 'refuse');
        $body = $this->http('GET', '/checkout/success?provider=paypal')['body'];
        $this->assertStringContainsString('No payment has been taken for this order', $body);
        $this->assertSame([], $this->sent('/v2/checkout/orders/ORDER-1/capture'));
        $this->assertSame([], $this->plans($user));
    }

    public function testAnAbandonedApprovalPageIsNotUsedAgain(): void
    {
        $user = $this->user()['userID'];
        $first = $this->started($user);
        $this->sql('UPDATE tblRenewalChoices SET agreedAt = agreedAt - INTERVAL 4 HOUR');
        $this->assertNotSame($first, $this->started($user));
    }

    public function testANewPriceDoesNotReuseTheUnfinishedSubscription(): void
    {
        $user = $this->user()['userID'];
        $first = $this->started($user);
        $this->setting('payment.tax_rate', '10.00');
        $this->assertNotSame($first, $this->started($user));
    }

    public function testMoneyInAnotherCurrencyIsNotSwitchedOn(): void
    {
        $user = $this->user()['userID'];
        $id = $this->started($user);
        $this->atPayPal($id, ['status' => 'ACTIVE', 'billing_info' => [
            'last_payment' => ['amount' => ['value' => '12.00', 'currency_code' => 'USD'], 'time' => self::when(time())]]]);
        $this->assertSame('refused', $this->call('finishSubscription', $user, $id)['outcome']);
        $this->assertSame([], $this->plans($user));
    }

    public function testTheReturnPageSaysWhetherItWillRenew(): void
    {
        $user = $this->user()['userID'];
        $id = $this->started($user);
        $this->login($user);
        $page = fn (): string => $this->http('GET', "/checkout/success?provider=paypal&subscription_id={$id}")['body'];
        $this->assertStringContainsString('has not been approved', $page());

        $this->paid($id);
        $this->assertStringContainsString('It renews automatically', $page());
        $this->atPayPal($id, ['status' => 'CANCELLED']);
        $this->assertStringContainsString('will not renew', $page());
        $this->assertStringNotContainsString('It renews automatically', $page());
    }

    public function testAlreadyCancelledWhenFirstSwitchedOnDoesNotRenew(): void
    {
        $user = $this->user()['userID'];
        $id = $this->started($user);
        $this->paid($id);
        $this->atPayPal($id, ['status' => 'CANCELLED']);
        $this->login($user);
        // The id is not in the address: the one just started is looked at
        $this->assertSame('active', $this->call('finishSubscription', $user, $id)['outcome']);
        $this->assertSame(0, (int) $this->plans($user)[0]['autoRenew']);
    }

    public function testTheCancelPageSaysWhatHappenedAndChangesNothing(): void
    {
        $user = $this->user()['userID'];
        $id = $this->started($user);
        $this->login($user);
        $page = fn (): string => $this->http('GET', "/checkout/cancel?provider=paypal&subscription_id={$id}")['body'];
        $this->assertStringContainsString('no payment was taken', $page());

        $this->atPayPal($id, ['status' => 'APPROVED']);
        $this->assertStringContainsString('may still take the first payment', $page());
        $this->paid($id);
        $this->assertStringContainsString('PayPal has taken a payment', $page());
        file_put_contents(self::$web . '/fake/mode', 'down');
        $this->assertStringContainsString('could not ask PayPal', $page());
        $this->assertStringNotContainsString('no payment was taken', $page());

        $this->assertSame([], $this->plans($user));
        $this->assertSame([], $this->sent("/v1/billing/subscriptions/{$id}/cancel"));
    }

    public function testALateMessageForACancelledPlanWaitsUntilPayPalCanBeRead(): void
    {
        $user = $this->user()['userID'];
        [$id] = $this->monthOld($user);
        $this->sql("UPDATE tblSubscriptions SET subscriptionStatus = 'cancelled' WHERE userID = ?", [$user]);
        $this->atPayPal($id, ['status' => 'CANCELLED']);
        file_put_contents(self::$web . '/fake/mode', 'down');
        $resource = ['id' => 'SALE-2', 'billing_agreement_id' => $id, 'create_time' => self::when(time()),
            'amount' => ['total' => '12.00', 'currency' => 'GBP']];
        $this->assertSame(500, $this->webhook('WH-L', 'PAYMENT.SALE.COMPLETED', $resource)['status']);
        $this->assertSame(['cancelled', 1], [$this->plans($user)[0]['subscriptionStatus'], count($this->payments($user))]);
    }

    public function testTheSignatureIsCheckedAgainstTheBodyExactlyAsItArrived(): void
    {
        // Encoding this again would change the spacing, the slashes and 1.50
        $body = "{ \"id\":\"WH-RAW\",\n  \"event_type\":\"SOMETHING.ELSE\", \"resource\":{\"url\":\"a\\/b\",\"v\":1.50,\"n\":\"\\u00e9\"} }";
        $this->assertSame(401, $this->http('POST', '/webhooks/paypal', $body, $this->paypalHeaders('bad'))['status']);
        $this->assertSame(200, $this->http('POST', '/webhooks/paypal', $body, $this->paypalHeaders())['status']);
        $sent = file_get_contents(self::$web . '/fake/verify_sent');
        $this->assertStringContainsString('"webhook_event":' . $body . '}', $sent);
        $this->assertSame('good', json_decode($sent, true)['transmission_sig']);
    }
}
