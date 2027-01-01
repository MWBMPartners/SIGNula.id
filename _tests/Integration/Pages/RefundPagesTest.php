<?php
/**
 * ============================================================================
 * 🧪 Refunds and credit notes (#220 step 8, #237)
 * ============================================================================
 * The real admin page, webhook and billing job, against a stand-in Stripe and
 * PayPal that keep what they were asked for.
 *
 * @package SIGNula\Tests\Integration\Pages
 */

namespace SIGNula\Tests\Integration\Pages;

require_once __DIR__ . DIRECTORY_SEPARATOR . 'PageTestCase.php';

class RefundPagesTest extends PageTestCase
{
    private const SECRET = 'whsec_refunds';

    private static $provider = null;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        // One stand-in for both providers. "mode" files make it misbehave
        file_put_contents(self::$web . '/fake_provider.php', <<<'PHP'
<?php
$uri = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);
$method = $_SERVER["REQUEST_METHOD"];
$raw = file_get_contents("php://input");
$json = json_decode($raw, true);
if ($json === null) { parse_str($raw, $json); }
$dir = __DIR__ . "/provider";
@mkdir($dir);
header("Content-Type: application/json");
$key = $_SERVER["HTTP_IDEMPOTENCY_KEY"] ?? $_SERVER["HTTP_PAYPAL_REQUEST_ID"] ?? "";
file_put_contents("$dir/log", json_encode([$method, $uri, $json, $key]) . "\n", FILE_APPEND);
$mode = (string) @file_get_contents("$dir/mode");
$made = json_decode((string) @file_get_contents("$dir/refunds"), true) ?: [];
$keep = function (array $refund) use (&$made, $dir, $key) {
    $made[$key] = $refund;
    file_put_contents("$dir/refunds", json_encode($made));
};
$fail = function (int $code) { http_response_code($code); echo json_encode(["error" => ["message" => "no"], "message" => "no"]); exit; };
if ($mode === "nosignin" && $uri === "/v1/oauth2/token") { $fail(401); }
if ($mode === "forbid" && str_contains($uri, "/v2/payments/captures/")) { $fail(403); }
if ($mode === "dark" && $uri === "/v1/refunds" && $method === "GET") { $fail(500); }
if (str_starts_with($uri, "/v1/charges/")) {
    echo json_encode(["id" => basename($uri), "amount" => 1000, "amount_refunded" => 0]);
} elseif ($uri === "/v1/refunds" && $method === "POST") {
    if ($mode === "refuse") { $fail(402); }
    if ($mode === "dropped") { $fail(500); }
    if (!isset($made[$key])) {
        $keep(["id" => "re_" . count($made), "object" => "refund", "amount" => (int) $json["amount"], "currency" => "gbp",
            "payment_intent" => $json["payment_intent"], "metadata" => $json["metadata"] ?? [],
            "status" => $mode === "pending" ? "pending" : "succeeded"]);
    }
    if ($mode === "lost") { $fail(500); }
    echo json_encode($made[$key]);
} elseif ($uri === "/v1/refunds") {
    echo json_encode(["data" => array_values(array_filter($made,
        fn ($r) => ($r["payment_intent"] ?? "") === ($_GET["payment_intent"] ?? ""))), "has_more" => false]);
} elseif (preg_match("#^/v1/invoices/(in_.+)$#", $uri, $m)) {
    echo json_encode(["id" => $m[1], "payment_intent" => "pi_of_" . $m[1]]);
} elseif (preg_match("#^/v1/subscriptions/([^/]+)$#", $uri, $m)) {
    if ($mode === "nostop") { $fail(500); }
    echo json_encode(["id" => $m[1], "status" => $method === "DELETE" ? "canceled" : "active"]);
} elseif ($uri === "/v1/oauth2/token") {
    echo json_encode(["access_token" => "t", "expires_in" => 3600]);
} elseif (preg_match("#^/v2/payments/captures/([^/]+)/refund$#", $uri, $m)) {
    if (str_starts_with($m[1], "SALE")) { $fail(404); }
    if (!isset($made[$key])) {
        $keep(["id" => "PPR" . count($made), "status" => "COMPLETED", "amount" => $json["amount"]]);
    }
    if ($mode === "lost") { $fail(500); }
    echo json_encode($made[$key]);
} elseif (preg_match("#^/v1/payments/sale/([^/]+)/refund$#", $uri, $m)) {
    $keep(["id" => "SR" . count($made), "state" => "completed", "amount" => $json["amount"]]);
    echo json_encode($made[$key]);
} elseif (str_contains($uri, "verify-webhook-signature")) {
    echo json_encode(["verification_status" => "SUCCESS"]);
} else {
    $fail(404);
}
PHP);
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr(stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);
        self::$provider = proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:{$port}", self::$web . '/fake_provider.php'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes
        );
        for ($i = 0; $i < 100 && !@fsockopen('127.0.0.1', $port); $i++) {
            usleep(50000);
        }

        // Point the served copy (never the source) at the stand-in
        foreach (['StripeProvider' => ["'https://api.stripe.com/v1/'", "'http://127.0.0.1:{$port}/v1/'"],
                  'PayPalProvider' => ['return self::SANDBOX_BASE_URL;', "return 'http://127.0.0.1:{$port}';"]] as $name => [$from, $to]) {
            $file = self::$web . "/private_html/payments/{$name}.php";
            $source = (string) file_get_contents($file);
            $changed = str_replace($from, $to, $source);
            self::assertNotSame($source, $changed);
            file_put_contents($file, $changed);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$provider) {
            proc_terminate(self::$provider);
            proc_close(self::$provider);
            self::$provider = null;
        }
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        $this->truncateTables = array_merge($this->truncateTables, ['tblInboundWebhooks', 'tblPayments', 'tblSubscriptions',
            'tblBillingAttempts', 'tblInvoices', 'tblEmailQueue', 'tblPaymentRefunds']);
        parent::setUp();
        exec('rm -rf ' . escapeshellarg(self::$web . '/provider'));
        mkdir(self::$web . '/provider');
        $secrets = ['payment.stripe.secret_key' => 'sk_test_only', 'payment.stripe.webhook_secret' => self::SECRET,
            'payment.paypal.client_secret' => 'pp_secret', 'payment.cron.secret_token' => 'cron-token',
            'payment.paypal.client_id' => 'pp_id', 'payment.paypal.webhook_id' => 'wh'];
        foreach ($secrets as $key => $value) {
            $this->setting($key, \SecurityUtils::encrypt($value));
            $this->sql('UPDATE tblSettings SET isSensitive = 1 WHERE settingKey = ?', [$key]);
        }
        $plain = ['payment.stripe.mode' => 'test', 'payment.stripe.enabled' => '1', 'payment.paypal.enabled' => '0',
            'payment.paypal.mode' => 'sandbox'];
        foreach ($plain as $key => $value) {
            $this->setting($key, $value);
            $this->sql('UPDATE tblSettings SET isSensitive = 0 WHERE settingKey = ?', [$key]);
        }
    }

    // ------------------------------------------------------------------ helpers

    /** A customer's paid payment of £10.00, £1.67 of it VAT, with its invoice */
    private function paid(string $reference, string $provider = 'stripe', array $more = [], ?int $user = null): int
    {
        $user ??= $this->user()['userID'];
        $id = $this->insertRecord('tblPayments', $more + ['userID' => $user, 'transactionID' => $reference,
            'paymentMethod' => $provider, 'paymentProvider' => $provider, 'amount' => '10.00', 'currency' => 'GBP',
            'taxAmount' => '1.67', 'taxRate' => '20.00', 'netAmount' => '8.33', 'status' => 'completed', 'ipAddress' => '127.0.0.1',
            'description' => 'SIGNula Basic plan']);
        $this->insertRecord('tblInvoices', ['invoiceNumber' => "SIG-TEST-{$id}", 'paymentID' => $id, 'userID' => $user,
            'billedToName' => 'A Buyer', 'billedToEmail' => 'buyer@example.com', 'billedByName' => 'Seller', 'billedByVATNumber' => 'GB123',
            'subtotal' => '8.33', 'taxRate' => '20.00', 'taxAmount' => '1.67', 'total' => '10.00', 'lineItems' => '[]',
            'status' => 'paid', 'issuedAt' => '2026-01-05 10:00:00']);

        return $id;
    }

    /** A running plan whose first period that payment bought */
    private function plan(int $payment, string $providerID = 'sub_1'): int
    {
        $row = $this->sql('SELECT userID, paymentProvider FROM tblPayments WHERE paymentID = ?', [$payment])[0];
        $plan = $this->insertRecord('tblSubscriptions', ['userID' => $row['userID'], 'tierID' => 2, 'subscriptionStatus' => 'active',
            'billingCycle' => 'monthly', 'amount' => '10.00', 'currency' => 'GBP', 'paymentMethod' => $row['paymentProvider'],
            'paymentProviderSubscriptionID' => $providerID, 'startDate' => '2097-01-10',
            'currentPeriodStart' => '2097-01-10', 'currentPeriodEnd' => '2097-02-10']);
        $this->sql('UPDATE tblPayments SET subscriptionID = ? WHERE paymentID = ?', [$plan, $payment]);

        return $plan;
    }

    private function admin(): void
    {
        $this->login((int) $this->user(['isSuperAdmin' => 1])['userID'], 'admin');
    }

    /** Press Refund on the admin page */
    private function refund(int $payment, float $amount, array $more = []): array
    {
        $body = $more + ['action' => 'refund', 'paymentID' => $payment, 'amount' => $amount, 'reason' => 'asked for it',
            'endPlan' => true, 'requestKey' => bin2hex(random_bytes(16)), 'seenRefunded' => (float) $this->value(
                'SELECT COALESCE(refundAmount, 0) FROM tblPayments WHERE paymentID = ?', [$payment])];
        $answer = $this->http('POST', '/admin/api/payment-actions', (string) json_encode($body), ['Content-Type: application/json',
            'X-CSRF-Token: ' . $this->http('GET', '/__csrf', browser: 'admin')['body']], 'admin');

        return json_decode($answer['body'], true) ?? ['status' => 'HTTP ' . $answer['status'], 'body' => $answer['body']];
    }

    /** [status, refunded so far] */
    private function state(int $payment): array
    {
        $row = $this->sql('SELECT status, refundAmount FROM tblPayments WHERE paymentID = ?', [$payment])[0];

        return [$row['status'], (string) ($row['refundAmount'] ?? '0.00')];
    }

    /** @return list<array{0: string, 1: string}> [total, VAT] of each credit note standing */
    private function credits(): array
    {
        return array_map(static fn (array $r): array => [$r['total'], $r['taxAmount']], $this->sql(
            "SELECT total, taxAmount FROM tblInvoices WHERE invoiceType = 'credit_note' AND status <> 'void' ORDER BY invoiceID"));
    }

    /** What the provider was asked, without reads */
    private function sent(string $part): array
    {
        $log = array_map(static fn (string $l) => json_decode($l, true), @file(self::$web . '/provider/log') ?: []);

        return array_values(array_filter($log, static fn (array $r): bool => $r[0] !== 'GET' && str_contains($r[1], $part)));
    }

    private function mode(string $mode): void
    {
        file_put_contents(self::$web . '/provider/mode', $mode);
    }

    private function stripe(string $type, array $object): int
    {
        $body = (string) json_encode(['id' => 'evt_' . bin2hex(random_bytes(6)), 'type' => $type,
            'api_version' => '2025-02-24.acacia', 'data' => ['object' => $object]]);
        $t = time();

        return $this->http('POST', '/webhooks/stripe', $body, ['Content-Type: application/json',
            "Stripe-Signature: t={$t},v1=" . hash_hmac('sha256', "{$t}.{$body}", self::SECRET)])['status'];
    }

    private function charge(string $intent, int $soFar): int
    {
        return $this->stripe('charge.refunded', ['id' => 'ch_1', 'payment_intent' => $intent, 'invoice' => null,
            'amount' => 1000, 'amount_refunded' => $soFar, 'currency' => 'gbp']);
    }

    private function billingJob(): void
    {
        $answer = $this->http('GET', '/cron/billing?token=cron-token');
        $this->assertSame(200, $answer['status'], $answer['body']);
    }

    private function planStatus(int $plan): array
    {
        $row = $this->sql('SELECT subscriptionStatus, autoRenew FROM tblSubscriptions WHERE subscriptionID = ?', [$plan])[0];

        return [$row['subscriptionStatus'], (int) $row['autoRenew']];
    }

    // ------------------------------------------------------------------ tests

    public function testAFullRefundReachesStripeMakesACreditNoteAndEndsThePlan(): void
    {
        $this->admin();
        $payment = $this->paid('in_first');
        $plan = $this->plan($payment);

        $numbered = fn () => $this->value("SELECT settingValue FROM tblSettings WHERE settingKey = 'payment.invoice.last_number'");
        $before = $numbered();

        $answer = $this->refund($payment, 10.00);
        $this->assertSame('done', $answer['status'], json_encode($answer));
        $sent = $this->sent('/v1/refunds');
        $this->assertCount(1, $sent);
        $this->assertSame(['pi_of_in_first', '1000'], [$sent[0][2]['payment_intent'], $sent[0][2]['amount']]);
        $this->assertStringStartsWith('signula-refund-', $sent[0][3]);

        $this->assertSame(['refunded', '10.00'], $this->state($payment));
        $this->assertSame([['10.00', '1.67']], $this->credits());
        $this->assertSame(['cancelled', 0], $this->planStatus($plan));
        $this->assertCount(1, $this->sent('/v1/subscriptions/sub_1'));
        $this->assertSame(1, (int) $this->value("SELECT COUNT(*) FROM tblEmailQueue WHERE subject LIKE 'Your refund%'"));

        // Invoice numbers are untouched, and the customer can open the note
        $this->assertSame($before, $numbered());
        $note = $this->sql("SELECT invoiceID, invoiceNumber, userID FROM tblInvoices WHERE invoiceType = 'credit_note'")[0];
        $this->assertStringContainsString('-CN-', $note['invoiceNumber']);
        $this->login((int) $note['userID'], 'owner');
        $page = $this->http('GET', "/invoices/view/?id={$note['invoiceID']}", browser: 'owner');
        $this->assertStringContainsString('CREDIT NOTE', $page['body']);
        $this->assertStringContainsString("SIG-TEST-{$payment}", $page['body']);
        $billing = $this->http('GET', '/settings/billing', browser: 'owner')['body'];
        $this->assertStringContainsString($note['invoiceNumber'], $billing);
        $this->assertStringContainsString('refunded', $billing);
        $this->login($this->user()['userID'], 'other');
        $this->assertStringNotContainsString('CREDIT NOTE',
            $this->http('GET', "/invoices/view/?id={$note['invoiceID']}", browser: 'other')['body']);
    }

    public function testPartRefundsCreditExactlyTheVatChargedAndLeaveThePlanOn(): void
    {
        $this->admin();
        $payment = $this->paid('pi_parts');
        $plan = $this->plan($payment);
        $this->setting('payment.tax_rate', '5.00');
        $this->setting('payment.tax_enabled', '0');

        $this->assertSame('done', $this->refund($payment, 3.33)['status']);
        $this->assertSame(['active', 1], $this->planStatus($plan));
        $this->assertSame('done', $this->refund($payment, 3.33)['status']);
        $this->assertSame('done', $this->refund($payment, 3.34, ['endPlan' => false])['status']);

        $this->assertSame(['refunded', '10.00'], $this->state($payment));
        $this->assertEqualsWithDelta(1.67, array_sum(array_column($this->credits(), 1)), 0.001);
        $this->assertEqualsWithDelta(10.00, array_sum(array_column($this->credits(), 0)), 0.001);
        // Unticked: the plan stays
        $this->assertSame(['active', 1], $this->planStatus($plan));
    }

    public function testNothingIsRecordedAsRefundedUnlessTheMoneyWent(): void
    {
        $this->admin();
        $payment = $this->paid('pi_no');

        $this->mode('refuse');
        $answer = $this->refund($payment, 10.00);
        $this->assertSame([false, 'failed'], [$answer['success'], $answer['status']]);
        $this->assertSame(['completed', '0.00'], $this->state($payment));
        $this->assertSame([], $this->credits());

        $this->mode('');
        foreach ([0.0, -1.0, 10.01] as $amount) {
            $this->assertSame('refused', $this->refund($payment, $amount)['status'], (string) $amount);
        }
        foreach (['coinbase_commerce', 'manual', 'ko-fi'] as $provider) {
            $other = $this->paid("x_{$provider}", 'stripe', ['paymentMethod' => 'manual', 'paymentProvider' => $provider]);
            $this->assertSame('refused', $this->refund($other, 10.00)['status'], $provider);
            $this->assertSame(['completed', '0.00'], $this->state($other));
        }
        $this->assertCount(1, $this->sent('/refund'));

        // Only a platform administrator may
        $this->login($this->user()['userID'], 'admin');
        $this->assertStringStartsWith('HTTP 403', $this->refund($payment, 1.00)['status'] ?? 'HTTP 403');
        $this->assertSame(['completed', '0.00'], $this->state($payment));
    }

    public function testOneRefundIsNeverSentTwice(): void
    {
        $this->admin();
        $payment = $this->paid('pi_twice');
        $window = ['requestKey' => bin2hex(random_bytes(16)), 'seenRefunded' => 0];

        $this->assertSame('done', $this->refund($payment, 4.00, $window)['status']);
        // Pressed again in the same window
        $this->assertSame('done', $this->refund($payment, 4.00, $window)['status']);
        // A second window opened before the first refund
        $this->assertSame('refused', $this->refund($payment, 4.00, ['seenRefunded' => 0])['status']);
        $this->assertCount(1, $this->sent('/v1/refunds'));

        // Stripe's own message about it adds nothing
        $this->assertSame(200, $this->charge('pi_twice', 400));
        $this->assertSame(['partially_refunded', '4.00'], $this->state($payment));
        $this->assertCount(1, $this->credits());
    }

    public function testAnAnswerThatNeverArrivesBlocksAnotherRefundUntilSettled(): void
    {
        $this->admin();
        $payment = $this->paid('pi_lost');

        $this->mode('lost');
        $this->assertSame('asked', $this->refund($payment, 10.00)['status']);
        $this->assertSame(['completed', '0.00'], $this->state($payment));
        $this->mode('');
        // The message arrives first: it is matched with ours, not added to it
        $this->assertSame(200, $this->charge('pi_lost', 1000));
        $this->assertSame(['refunded', '10.00'], $this->state($payment));
        $this->assertCount(1, $this->credits());
        $this->assertSame(1, (int) $this->value('SELECT COUNT(*) FROM tblPaymentRefunds'));
        $this->assertSame('refused', $this->refund($payment, 1.00)['status']);

        // One that never reached Stripe is given up after a while
        $second = $this->paid('pi_dropped');
        $this->mode('dropped');
        $this->assertSame('asked', $this->refund($second, 10.00)['status']);
        $this->mode('');
        $this->assertSame('refused', $this->refund($second, 10.00)['status']);
        $this->billingJob();
        $this->assertSame('asked', $this->value('SELECT status FROM tblPaymentRefunds WHERE paymentID = ?', [$second]));
        $this->sql('UPDATE tblPaymentRefunds SET triedAt = NOW() - INTERVAL 11 MINUTE WHERE paymentID = ?', [$second]);
        $this->billingJob();
        $this->assertSame('failed', $this->value('SELECT status FROM tblPaymentRefunds WHERE paymentID = ?', [$second]));
        $this->assertSame(['completed', '0.00'], $this->state($second));
        $this->assertSame('done', $this->refund($second, 10.00)['status']);
    }

    public function testARefundMadeAtStripeIsRecordedAndEndsThePlan(): void
    {
        $payment = $this->paid('pi_there');
        $plan = $this->plan($payment, 'sub_there');

        $this->assertSame(200, $this->charge('pi_there', 1000));
        $this->assertSame(200, $this->charge('pi_there', 1000));

        $this->assertSame(['refunded', '10.00'], $this->state($payment));
        $this->assertSame([['10.00', '1.67']], $this->credits());
        $this->assertSame(['cancelled', 0], $this->planStatus($plan));
    }

    public function testAnOlderPeriodOrADoubleChargeLeavesThePlanOn(): void
    {
        $this->admin();
        $first = $this->paid('pi_one');
        $plan = $this->plan($first);
        $user = (int) $this->value('SELECT userID FROM tblPayments WHERE paymentID = ?', [$first]);

        // Charged twice for the first period
        $again = $this->paid('pi_again', 'stripe', ['subscriptionID' => $plan], $user);
        $this->assertSame('done', $this->refund($again, 10.00)['status']);
        $this->assertSame(['active', 1], $this->planStatus($plan));

        // Renewed since: the first payment is an older period's
        $renewal = $this->paid('pi_next', 'stripe', ['subscriptionID' => $plan], $user);
        $this->insertRecord('tblBillingAttempts', ['provider' => 'stripe', 'action' => 'webhook_renewal', 'mode' => 'test',
            'subscriptionID' => $plan, 'userID' => $user, 'idempotencyKey' => 'k1', 'status' => 'succeeded',
            'detail' => json_encode(['paymentID' => $renewal, 'newPeriodEnd' => '2097-02-10'])]);
        $this->assertSame('done', $this->refund($first, 10.00)['status']);
        $this->assertSame(['active', 1], $this->planStatus($plan));

        // The renewal that bought the current period: ends it, and the stop is retried
        $this->mode('nostop');
        $this->assertSame('done', $this->refund($renewal, 10.00)['status']);
        $this->assertSame('cancelled', $this->planStatus($plan)[0]);
        $this->assertNull($this->value('SELECT providerStoppedAt FROM tblSubscriptions WHERE subscriptionID = ?', [$plan]));
        $this->mode('');
        $this->sql('UPDATE tblSubscriptions SET providerStopTriedAt = UTC_TIMESTAMP() - INTERVAL 2 DAY WHERE subscriptionID = ?', [$plan]);
        $this->billingJob();
        $this->assertNotNull($this->value('SELECT providerStoppedAt FROM tblSubscriptions WHERE subscriptionID = ?', [$plan]));
    }

    public function testAPendingRefundCountsOnlyWhenStripeFinishesItAndAFailureIsUndone(): void
    {
        $this->admin();
        $payment = $this->paid('pi_slow');

        $this->mode('pending');
        $this->assertSame('pending', $this->refund($payment, 10.00)['status']);
        $this->assertSame(['completed', '0.00'], $this->state($payment));
        $this->assertSame([], $this->credits());

        $about = fn (string $status): int => $this->stripe('refund.updated', ['id' => 're_0', 'object' => 'refund',
            'payment_intent' => 'pi_slow', 'amount' => 1000, 'currency' => 'gbp', 'status' => $status]);
        $this->assertSame(200, $about('succeeded'));
        $this->assertSame(['refunded', '10.00'], $this->state($payment));
        $this->assertCount(1, $this->credits());

        $this->assertSame(200, $about('failed'));
        $this->assertSame(['completed', '0.00'], $this->state($payment));
        $this->assertSame([], $this->credits());
        // An older message arriving late does not bring it back
        $this->assertSame(200, $about('succeeded'));
        $this->assertSame(['completed', '0.00'], $this->state($payment));
    }

    public function testPayPalRefundsKeepOneRequestIdAndCoverSubscriptionPayments(): void
    {
        $this->admin();
        $payment = $this->paid('CAP-1', 'paypal');

        $this->mode('lost');
        $this->assertSame('asked', $this->refund($payment, 10.00)['status']);
        $this->mode('');
        $this->billingJob();
        $sent = $this->sent('/v2/payments/captures/CAP-1/refund');
        $this->assertCount(2, $sent);
        $this->assertSame($sent[0][3], $sent[1][3]);
        $this->assertSame(['refunded', '10.00'], $this->state($payment));
        $this->assertCount(1, $this->credits());

        $sale = $this->paid('SALE-9', 'paypal');
        $this->assertSame('done', $this->refund($sale, 2.00)['status']);
        $this->assertSame(['partially_refunded', '2.00'], $this->state($sale));
    }

    public function testARepeatThatBringsNoPayPalReferenceStaysNotConfirmed(): void
    {
        $this->admin();
        foreach (['nosignin', 'forbid'] as $trouble) {
            $payment = $this->paid("CAP-{$trouble}", 'paypal');
            $this->mode('lost');
            $this->assertSame('asked', $this->refund($payment, 4.00)['status']);
            $this->mode($trouble);
            $this->billingJob();
            $this->assertSame('asked', $this->value('SELECT status FROM tblPaymentRefunds WHERE paymentID = ?', [$payment]), $trouble);
            $this->assertSame('refused', $this->refund($payment, 4.00)['status'], $trouble);
            $this->mode('');
            $this->billingJob();
            $this->assertSame(['partially_refunded', '4.00'], $this->state($payment), $trouble);
        }
    }

    public function testAStripeMessageWaitsWhileOurOwnRefundIsNotConfirmed(): void
    {
        $this->admin();
        $payment = $this->paid('pi_wait');
        $this->mode('lost');
        $this->assertSame('asked', $this->refund($payment, 4.00)['status']);
        $this->mode('dark');
        $this->assertNotSame(200, $this->charge('pi_wait', 400));
        $this->assertSame(['completed', '0.00'], $this->state($payment));
        $this->assertSame(1, (int) $this->value('SELECT COUNT(*) FROM tblPaymentRefunds'));
    }

    public function testARefundStillPendingIsNotCountedAgainInStripesTotal(): void
    {
        $this->admin();
        $payment = $this->paid('pi_both');
        $this->mode('pending');
        $this->assertSame('pending', $this->refund($payment, 4.00)['status']);
        // Stripe's running total holds ours and 3.00 made on its own site
        $this->assertSame(200, $this->charge('pi_both', 700));
        $this->assertSame(['partially_refunded', '3.00'], $this->state($payment));
    }

    public function testAFailureToldBeforeTheChargeMessageLeavesThePaymentPaid(): void
    {
        $payment = $this->paid('pi_early');
        $plan = $this->plan($payment);

        $this->assertSame(200, $this->stripe('refund.failed', ['id' => 're_dash', 'object' => 'refund',
            'payment_intent' => 'pi_early', 'amount' => 1000, 'currency' => 'gbp', 'status' => 'failed']));
        // An older message, still showing the money as returned
        $this->assertSame(200, $this->charge('pi_early', 1000));

        $this->assertSame(['completed', '0.00'], $this->state($payment));
        $this->assertSame([], $this->credits());
        $this->assertSame(['active', 1], $this->planStatus($plan));
    }

    public function testAPayPalSaleRefundMessageIsRecordedOnce(): void
    {
        $payment = $this->paid('SALE-7', 'paypal');
        $body = (string) json_encode(['id' => 'WH-SR', 'event_type' => 'PAYMENT.SALE.REFUNDED',
            'resource' => ['id' => 'RF1', 'sale_id' => 'SALE-7', 'amount' => ['total' => '-4.00', 'currency' => 'GBP']]]);
        $headers = ['Content-Type: application/json', 'PayPal-Auth-Algo: SHA256withRSA', 'PayPal-Cert-Url: https://example.com/c',
            'PayPal-Transmission-Id: id-1', 'PayPal-Transmission-Sig: good', 'PayPal-Transmission-Time: 2026-01-01T00:00:00Z'];

        $this->assertSame(200, $this->http('POST', '/webhooks/paypal', $body, $headers)['status']);
        $this->assertSame(200, $this->http('POST', '/webhooks/paypal', $body, $headers)['status']);
        $this->assertSame(['partially_refunded', '4.00'], $this->state($payment));
        $this->assertCount(1, $this->credits());
    }

    public function testARefundWithoutTheFormTokenIsNotSent(): void
    {
        $this->admin();
        $payment = $this->paid('pi_token');
        $this->http('POST', '/admin/api/payment-actions', (string) json_encode(['action' => 'refund', 'paymentID' => $payment,
            'amount' => 10.00, 'requestKey' => bin2hex(random_bytes(16)), 'seenRefunded' => 0]),
            ['Content-Type: application/json'], 'admin');

        $this->assertSame([], $this->sent('/refund'));
        $this->assertSame(['completed', '0.00'], $this->state($payment));
        // The window says who can read the reason
        $this->assertStringContainsString('data download', $this->http('GET', '/admin/payments/', browser: 'admin')['body']);
    }

    public function testRenewalsRecordedNewestFirstStillShowWhichOneIsCurrent(): void
    {
        $this->admin();
        $first = $this->paid('pi_start');
        $plan = $this->plan($first);
        $this->sql("UPDATE tblSubscriptions SET currentPeriodStart = '2097-01-10', currentPeriodEnd = '2097-02-10' WHERE subscriptionID = ?", [$plan]);

        file_put_contents(self::$web . '/public_html/renew_driver.php', <<<'PHP'
<?php
require_once dirname(__DIR__) . '/_config/config.php';
require_once SIGNULA_ROOT . '/private_html/payments/PaymentManager.php';
$r = PaymentManager::recordSubscriptionRenewal((int) $_GET['plan'], 'stripe', 10.00, 'GBP', $_GET['ref'], 'k:' . $_GET['ref'],
    'test', ['start' => $_GET['from'], 'end' => $_GET['to']]);
echo $r['success'] ? 'ok' : $r['message'];
PHP);
        foreach (['in_march' => '&from=2097-03-10&to=2097-04-10', 'in_feb' => '&from=2097-02-10&to=2097-03-10'] as $ref => $period) {
            $this->assertStringContainsString('ok',
                $this->http('GET', "/renew_driver?plan={$plan}&ref={$ref}{$period}", browser: 'job')['body']);
        }
        $id = fn (string $ref): int => (int) $this->value('SELECT paymentID FROM tblPayments WHERE transactionID = ?', [$ref]);

        // The current period first: the older payment must not look like a second charge for it
        $this->assertSame('done', $this->refund($id('in_march'), 10.00)['status']);
        $this->assertSame(['cancelled', 0], $this->planStatus($plan));
    }

    public function testACreditNoteIsNotMoneyOwedOnThePartnerInvoicePage(): void
    {
        $user = (int) $this->user()['userID'];
        $partner = $this->insertRecord('tblPartners', ['partnerName' => 'Refund Partner',
            'partnerEmail' => bin2hex(random_bytes(6)) . '@example.test', 'status' => 'active']);
        $this->insertRecord('tblPartnerTeamMembers', ['partnerID' => $partner, 'userID' => $user, 'role' => 'root-admin',
            'isRootAdmin' => 1, 'status' => 'active']);
        $this->insertRecord('tblInvoices', ['invoiceNumber' => 'SIG-CN-TEST', 'invoiceType' => 'credit_note', 'partnerID' => $partner,
            'userID' => $user, 'billedToName' => 'A Buyer', 'billedToEmail' => 'buyer@example.com', 'billedByName' => 'Seller',
            'subtotal' => '5.00', 'total' => '5.00', 'lineItems' => '[]', 'status' => 'issued', 'issuedAt' => '2026-01-05 10:00:00']);
        $this->login($user, 'partner');

        $page = $this->http('GET', "/partners/admin/invoices?partner={$partner}", browser: 'partner');
        $this->assertSame(200, $page['status']);
        $this->assertStringContainsString('id="statOutstanding">0<', $page['body']);
        $this->assertStringContainsString('<small class="text-warning">&pound;0.00</small>', $page['body']);
        $this->sql('DELETE FROM tblPartnerTeamMembers WHERE partnerID = ?', [$partner]);
        $this->sql('DELETE FROM tblPartners WHERE partnerID = ?', [$partner]);
    }

    public function testDeletingAnAccountKeepsTheMoneyRecordsAndDropsTheReason(): void
    {
        $this->admin();
        $payment = $this->paid('pi_gone');
        $this->assertSame('done', $this->refund($payment, 10.00, ['reason' => 'told us something private'])['status']);
        $user = (int) $this->value('SELECT userID FROM tblPayments WHERE paymentID = ?', [$payment]);

        file_put_contents(self::$web . '/public_html/delete_driver.php', <<<'PHP'
<?php
require_once dirname(__DIR__) . '/_config/config.php';
require_once SIGNULA_ROOT . '/private_html/auth/AccountManager.php';
Database::query('UPDATE tblUsers SET deletionRequestedAt = NOW() - INTERVAL 60 DAY, deletionScheduledFor = NOW() - INTERVAL 1 DAY WHERE userID = ?', [(int) $_GET['id']], 'i');
echo AccountManager::permanentlyDeleteAccount((int) $_GET['id']) ? 'ok' : 'no';
PHP);
        $this->assertStringContainsString('ok', $this->http('GET', "/delete_driver?id={$user}", browser: 'job')['body']);

        $this->assertSame(1, (int) $this->value('SELECT COUNT(*) FROM tblPaymentRefunds WHERE reason IS NULL'));
        $this->assertNull($this->value('SELECT refundReason FROM tblPayments WHERE paymentID = ?', [$payment]));
        $this->assertCount(1, $this->credits());
        $this->assertSame(0, (int) $this->value("SELECT COUNT(*) FROM tblActivityLog WHERE CONCAT_WS(' ', description, metadata) LIKE '%something private%'"));
    }
}
