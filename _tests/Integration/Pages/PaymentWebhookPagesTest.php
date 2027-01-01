<?php
/**
 * 🧪 Payment provider webhook addresses: only proven messages are acted on,
 * and each event records its money once.
 *
 * @package SIGNula\Tests\Integration\Pages
 */

namespace SIGNula\Tests\Integration\Pages;

require_once __DIR__ . '/PageTestCase.php';

class PaymentWebhookPagesTest extends PageTestCase
{
    private const SECRET = 'whsec_test_only';

    private static $paypal = null;
    private static string $paypalBase = '';

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        // A stand-in for PayPal: it approves only the signature "good"
        $stub = self::$web . '/paypal_stub.php';
        file_put_contents($stub, '<?php
            $body = json_decode(file_get_contents("php://input"), true);
            header("Content-Type: application/json");
            $uri = $_SERVER["REQUEST_URI"];
            $db = static fn () => new mysqli(getenv("DB_HOST"), getenv("DB_USER"), getenv("DB_PASS"), getenv("DB_NAME"), (int) getenv("DB_PORT"));
            if ($uri === "/charges") { // Coinbase Commerce
                file_put_contents(__DIR__ . "/crypto_sent", file_get_contents("php://input"));
                echo json_encode(["data" => ["id" => "charge_" . bin2hex(random_bytes(4)), "code" => "C1",
                    "hosted_url" => "https://example.com/coin", "expires_at" => "2099-01-01T00:00:00Z"]]);
            } elseif (preg_match("#/v1/billing/subscriptions/[^/?]+$#", $uri)) {
                $next = @file_get_contents(__DIR__ . "/paypal_next");
                echo json_encode($next ? ["billing_info" => ["next_billing_time" => $next]] : new stdClass());
            } elseif (preg_match("#/v1/subscriptions/([^/?]+)#", $uri, $m)) { // Stripe: cancel
                echo json_encode(["id" => $m[1], "status" => "canceled"]);
            } elseif (preg_match("#/checkout/sessions/(cs_[^/?]+)#", $uri, $m)) { // Stripe: an earlier one
                echo json_encode(["id" => $m[1], "status" => "expired"]);
            } elseif (str_contains($uri, "checkout/sessions")) { // Stripe
                file_put_contents(__DIR__ . "/stripe_sent", file_get_contents("php://input"));
                echo json_encode(["id" => "cs_" . bin2hex(random_bytes(4)), "url" => "https://example.com/card"]);
            } elseif (preg_match("#/v2/payments/captures/CAP-(ORDER-[0-9a-f]+)$#", $uri, $m)) {
                echo json_encode(["id" => "CAP-" . $m[1], "supplementary_data" => ["related_ids" => ["order_id" => $m[1]]]]);
            } elseif (str_contains($uri, "oauth2/token")) {
                echo json_encode(["access_token" => "t", "expires_in" => 3600]);
            } elseif (str_ends_with($uri, "/v2/checkout/orders")) {
                $id = "ORDER-" . bin2hex(random_bytes(4));
                // Kept so a capture answers with the amount that was ordered
                file_put_contents(__DIR__ . "/$id", json_encode(["amount" => $body["purchase_units"][0]["amount"]]));
                $rel = @file_get_contents(__DIR__ . "/paypal_mode") === "payer-action" ? "payer-action" : "approve";
                echo json_encode(["id" => $id, "status" => "CREATED", "links" => [["rel" => $rel, "href" => "https://example.com/approve"]]]);
            } elseif (preg_match("#/v2/checkout/orders/(ORDER-[0-9a-f]+)(/capture)?$#", $uri, $m)) {
                // As PayPal does: an order is captured once, and can then be looked at
                $mode = (string) @file_get_contents(__DIR__ . "/paypal_mode");
                $file = __DIR__ . "/" . $m[1];
                $order = json_decode(file_get_contents($file), true);
                $view = static function (array $order) use ($m): array {
                    $capture = empty($order["capture"]) ? [] : ["purchase_units" => [["payments" => ["captures" => [
                        ["id" => $order["captureID"] ?? "CAP-" . $m[1], "status" => $order["capture"], "amount" => $order["amount"]]],
                        "refunds" => $order["refunds"] ?? []]]]];
                    return ["id" => $m[1], "status" => empty($order["capture"]) ? "APPROVED" : "COMPLETED"] + $capture;
                };
                // "dropped": the capture request takes nothing and gets no answer
                if (str_starts_with($mode, "dropped") && !empty($m[2])) { http_response_code(500); exit; }
                if (empty($m[2])) {
                    if (in_array($mode, ["unreachable", "dropped-unreachable", "again"], true)) { http_response_code(500); exit; }
                    if ($mode === "404-other") {
                        http_response_code(404);
                        echo json_encode(["name" => "INVALID_RESOURCE_ID"]);
                        exit;
                    }
                    if (str_starts_with($mode, "status:")) {
                        echo json_encode(["id" => $m[1], "status" => substr($mode, 7)]);
                        exit;
                    }
                    // Money is recorded while PayPal is being asked
                    if ($mode === "overtaken-lookup") {
                        $db()->query("UPDATE tblPayments SET status = \'completed\' WHERE transactionID = \'{$m[1]}\'");
                    }
                    if ($mode === "gone" || $mode === "expired") {
                        http_response_code(404);
                        echo json_encode(["name" => "RESOURCE_NOT_FOUND"]);
                        exit;
                    }
                    echo json_encode($view($order));
                } elseif ($mode === "expired") {
                    http_response_code(404);
                    echo json_encode(["name" => "RESOURCE_NOT_FOUND"]);
                } elseif ($mode === "again") {
                    // A second capture after a refused one, whose answer never arrives
                    $order["capture"] = "COMPLETED";
                    $order["captureID"] = "CAP2-" . $m[1];
                    file_put_contents($file, json_encode($order));
                    http_response_code(500);
                } elseif ($mode === "refuse" || !empty($order["capture"])) {
                    http_response_code(422);
                    echo json_encode(["name" => "UNPROCESSABLE_ENTITY", "details" => [
                        ["issue" => $mode === "refuse" ? "INSTRUMENT_DECLINED" : "ORDER_ALREADY_CAPTURED"]]]);
                } else {
                    // Whether the request is already on record when the money moves
                    $order["marked"] = (bool) $db()->query("SELECT 1 FROM tblPayments WHERE transactionID = \'{$m[1]}\'
                        AND JSON_EXTRACT(metadata, \'$.capture_asked\') IS NOT NULL")->num_rows;
                    $order["capture"] = in_array($mode, ["PENDING", "DECLINED"], true) ? $mode : "COMPLETED";
                    if ($mode === "amount") { $order["amount"]["value"] = "0.01"; }
                    if ($mode === "currency") { $order["amount"]["currency_code"] = "USD"; }
                    file_put_contents($file, json_encode($order));
                    // The payment is recorded elsewhere before this answer is read
                    if ($mode === "overtaken") {
                        $db()->query("UPDATE tblPayments SET status = \'completed\' WHERE transactionID = \'{$m[1]}\'");
                        $order["capture"] = "PENDING";
                    }
                    // The money moves but the answer never arrives
                    if ($mode === "lost" || $mode === "unreachable") { http_response_code(500); exit; }
                    echo json_encode($view($order));
                }
            } else {
                echo json_encode(["verification_status" => ($body["transmission_sig"] ?? "") === "good" ? "SUCCESS" : "FAILURE"]);
            }');
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr(stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);
        self::$paypalBase = "http://127.0.0.1:{$port}";
        self::$paypal = proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:{$port}", $stub],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes
        );
        for ($i = 0; $i < 100 && !($socket = @fsockopen('127.0.0.1', $port)); $i++) {
            usleep(50000);
        }

        // Point the served copy (never the source) at the stand-in
        $file = self::$web . '/private_html/payments/PayPalProvider.php';
        $source = (string) file_get_contents($file);
        $changed = str_replace('return self::SANDBOX_BASE_URL;', "return '" . self::$paypalBase . "';", $source);
        self::assertNotSame($source, $changed);
        file_put_contents($file, $changed);
        $file = self::$web . '/private_html/payments/StripeProvider.php';
        $source = (string) file_get_contents($file);
        $changed = str_replace("'https://api.stripe.com/v1/'", "'" . self::$paypalBase . "/v1/'", $source);
        self::assertNotSame($source, $changed);
        file_put_contents($file, $changed);
        $file = self::$web . '/private_html/payments/CoinbaseProvider.php';
        $source = (string) file_get_contents($file);
        $changed = str_replace("'https://api.commerce.coinbase.com'", "'" . self::$paypalBase . "'", $source);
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
        $this->truncateTables = array_merge($this->truncateTables,
            ['tblPlanChanges', 'tblInboundWebhooks', 'tblPayments', 'tblSubscriptions', 'tblBillingAttempts', 'tblInvoices', 'tblBillingSchedule',
                'tblEmailQueue', 'tblDiscountCodes', 'tblRenewalChoices', 'tblProviderPlans']);
        parent::setUp();
        $this->mendWrites();
        $this->paypalDoes('');
        foreach (['payment.stripe.webhook_secret', 'payment.crypto.webhook_secret', 'payment.patreon.webhook_secret',
            'payment.kofi.verification_token', 'payment.paypal.webhook_id', 'payment.paypal.client_id',
            'payment.paypal.client_secret'] as $key) {
            $this->secret($key, self::SECRET);
        }
        $this->setting('payment.paypal.mode', 'sandbox');
    }

    private function secret(string $key, string $value): void
    {
        $this->setting($key, \SecurityUtils::encrypt($value));
        $this->sql('UPDATE tblSettings SET isSensitive = 1 WHERE settingKey = ?', [$key]);
    }

    private function payment(int $userID, string $transactionID, string $provider): int
    {
        return $this->insertRecord('tblPayments', [
            'userID' => $userID, 'transactionID' => $transactionID, 'paymentMethod' => $provider === 'coinbase' ? 'crypto' : $provider,
            'paymentProvider' => $provider === 'coinbase' ? 'coinbase_commerce' : $provider, 'amount' => '10.00', 'netAmount' => '10.00',
            'status' => 'pending', 'ipAddress' => '127.0.0.1',
        ]);
    }

    private function paymentStatus(int $paymentID): string
    {
        return (string) $this->value('SELECT status FROM tblPayments WHERE paymentID = ?', [$paymentID]);
    }

    private function count_(string $where): int
    {
        return (int) $this->value("SELECT COUNT(*) FROM {$where}");
    }

    private function processed(string $provider): int
    {
        return $this->count_("tblInboundWebhooks WHERE provider = '{$provider}' AND status = 'processed' AND verified = 1");
    }

    private function send(string $provider, string $body, array $headers = [], string $type = 'application/json'): array
    {
        return $this->http('POST', "/webhooks/{$provider}", $body, array_merge(["Content-Type: {$type}"], $headers));
    }

    private function stripe(string $body, string $secret = self::SECRET): array
    {
        $t = time();
        return $this->send('stripe', $body, ["Stripe-Signature: t={$t},v1=" . hash_hmac('sha256', "{$t}.{$body}", $secret)]);
    }

    public function testStripe(): void
    {
        $user = $this->user()['userID'];
        $paymentID = $this->payment($user, 'cs_test_1', 'stripe');
        $event = (string) json_encode(['id' => 'evt_1', 'type' => 'checkout.session.completed', 'data' => ['object' => [
            'id' => 'cs_test_1', 'mode' => 'payment', 'payment_intent' => 'pi_1', 'payment_status' => 'paid',
            'amount_total' => 1000, 'currency' => 'gbp', 'metadata' => ['signula_user_id' => $user, 'signula_tier_id' => 1],
        ]]]);

        $this->assertSame(401, $this->stripe($event, 'another-secret')['status']);
        $this->assertSame('pending', $this->paymentStatus($paymentID));
        $this->assertSame(400, $this->send('stripe', $event)['status'], 'no signature');
        $this->assertSame(400, $this->send('stripe', 'not json')['status']);
        $this->assertSame(0, $this->processed('stripe'));

        $answer = $this->stripe($event);
        $this->assertSame(200, $answer['status'], $answer['body']);
        $this->assertSame('completed', $this->paymentStatus($paymentID));

        $again = $this->stripe($event);
        $this->assertSame(200, $again['status']);
        $this->assertStringContainsString('already_processed', $again['body']);
        $this->assertSame(1, $this->processed('stripe'));
        $this->assertSame(1, $this->count_('tblPayments'));
    }

    public function testStripeMoneyIsRecordedOnlyWhenPaidAndOnlyOnce(): void
    {
        $user = $this->user()['userID'];
        $paymentID = $this->payment($user, 'cs_late', 'stripe');
        $session = ['id' => 'cs_late', 'mode' => 'payment', 'payment_intent' => 'pi_late', 'payment_status' => 'unpaid',
            'amount_total' => 1000, 'currency' => 'gbp', 'metadata' => ['signula_user_id' => $user, 'signula_tier_id' => 1]];
        $event = static fn (string $id, string $type, array $object): string => (string) json_encode(
            ['id' => $id, 'type' => $type, 'data' => ['object' => $object]]
        );

        $this->assertSame(200, $this->stripe($event('evt_u', 'checkout.session.completed', $session))['status']);
        $this->assertSame('pending', $this->paymentStatus($paymentID), 'not paid yet');
        $session['payment_status'] = 'paid';
        $this->assertSame(200, $this->stripe($event('evt_p', 'checkout.session.async_payment_succeeded', $session))['status']);
        $this->assertSame('completed', $this->paymentStatus($paymentID));

        $this->insertRecord('tblSubscriptions', [
            'userID' => $user, 'tierID' => 1, 'subscriptionStatus' => 'pending', 'billingCycle' => 'monthly',
            'amount' => '10.00', 'currency' => 'GBP', 'paymentMethod' => 'stripe', 'paymentProviderSubscriptionID' => 'sub_1',
            'startDate' => date('Y-m-d'), 'currentPeriodStart' => date('Y-m-d'), 'currentPeriodEnd' => date('Y-m-d', strtotime('+1 month')),
        ]);
        $invoice = ['id' => 'in_1', 'subscription' => 'sub_1', 'amount_paid' => 1000, 'currency' => 'gbp',
            'payment_intent' => 'pi_1st', 'billing_reason' => 'subscription_create'];
        $this->assertSame(200, $this->stripe($event('evt_i1', 'invoice.paid', $invoice))['status']);
        $this->assertSame(1, $this->count_('tblPayments'), 'the first invoice is the checkout money');
        $this->assertSame(1, $this->count_("tblSubscriptions WHERE subscriptionStatus = 'active'"));

        $renewal = ['id' => 'in_2', 'payment_intent' => 'pi_2nd', 'billing_reason' => 'subscription_cycle'] + $invoice;
        $this->assertSame(200, $this->stripe($event('evt_r1', 'invoice.paid', $renewal))['status']);
        $this->assertSame(200, $this->stripe($event('evt_r2', 'invoice.payment_succeeded', $renewal))['status']);
        $this->assertSame(2, $this->count_('tblPayments'), 'one renewal, one payment');
    }

    public function testAnEventBeingHandledElsewhereIsNotHandledTwice(): void
    {
        $user = $this->user()['userID'];
        $paymentID = $this->payment($user, 'pi_busy', 'stripe');
        $event = (string) json_encode(['id' => 'evt_busy', 'type' => 'payment_intent.succeeded',
            'data' => ['object' => ['id' => 'pi_busy', 'amount' => 1000, 'currency' => 'gbp']]]);

        // Hold the claim a second delivery of the same event would hold
        $name = 'wh_' . substr(hash('sha256', 'stripe|evt_busy'), 0, 60);
        $this->assertSame(1, (int) $this->value('SELECT GET_LOCK(?, 0)', [$name]));
        try {
            $this->assertSame(503, $this->stripe($event)['status']);
            $this->assertSame('pending', $this->paymentStatus($paymentID));
        } finally {
            $this->sql('SELECT RELEASE_LOCK(?)', [$name]);
        }
        $this->assertSame(200, $this->stripe($event)['status']);
        $this->assertSame('completed', $this->paymentStatus($paymentID));
    }

    public function testPayPal(): void
    {
        $user = $this->user()['userID'];
        $paymentID = $this->payment($user, 'CAP-1', 'paypal');
        $event = (string) json_encode(['id' => 'WH-1', 'event_type' => 'PAYMENT.CAPTURE.COMPLETED',
            'resource' => ['id' => 'CAP-1', 'amount' => ['value' => '10.00', 'currency_code' => 'GBP']]]);
        $headers = static fn (string $sig): array => ['PayPal-Auth-Algo: SHA256withRSA', 'PayPal-Cert-Url: https://example.com/c',
            'PayPal-Transmission-Id: id-1', "PayPal-Transmission-Sig: {$sig}", 'PayPal-Transmission-Time: 2026-01-01T00:00:00Z'];

        $this->assertSame(401, $this->send('paypal', $event, $headers('bad'))['status']);
        $this->assertSame('pending', $this->paymentStatus($paymentID));

        $answer = $this->send('paypal', $event, $headers('good'));
        $this->assertSame(200, $answer['status'], $answer['body']);
        $this->assertSame('completed', $this->paymentStatus($paymentID));
        $this->assertStringContainsString('already_processed', $this->send('paypal', $event, $headers('good'))['body']);
        $this->assertSame(1, $this->processed('paypal'));
    }

    public function testCoinbaseConfirmedThenResolvedCompletesOnce(): void
    {
        $user = $this->user()['userID'];
        $paymentID = $this->payment($user, 'charge-1', 'coinbase');
        $send = function (string $id, string $type, string $secret = self::SECRET): array {
            $body = (string) json_encode(['id' => "d-{$id}", 'event' => ['id' => $id, 'type' => $type,
                'data' => ['id' => 'charge-1', 'code' => 'C1', 'payments' => [['network' => 'bitcoin']]]]]);
            return $this->send('coinbase', $body, ['X-CC-Webhook-Signature: ' . hash_hmac('sha256', $body, $secret)]);
        };

        $this->assertSame(401, $send('e1', 'charge:confirmed', 'wrong')['status']);
        $this->assertSame('pending', $this->paymentStatus($paymentID));

        $answer = $send('e1', 'charge:confirmed');
        $this->assertSame(200, $answer['status'], $answer['body']);
        $this->assertSame('completed', $this->paymentStatus($paymentID));
        $invoices = $this->count_('tblInvoices');
        $this->assertSame(200, $send('e2', 'charge:resolved')['status']);
        $this->assertSame($invoices, $this->count_('tblInvoices'), 'a completed payment was completed again');
    }

    public function testPatreon(): void
    {
        // VAT is on, and none is recorded: this money is not a sale of ours with VAT in it
        foreach (['payment.tax_enabled' => '1', 'payment.tax_rate' => '20.00', 'payment.invoice.vat_number' => 'GB123456789'] as $key => $value) {
            $this->setting($key, $value);
        }
        $user = $this->user()['userID'];
        $email = $this->value('SELECT email FROM tblUsers WHERE userID = ?', [$user]);
        $send = function (int $pence, string $secret = self::SECRET) use ($email): array {
            $body = (string) json_encode(['data' => ['id' => 'member-1', 'type' => 'member',
                'attributes' => ['email' => $email, 'full_name' => 'A Person', 'pledge_amount_cents' => $pence]]]);
            return $this->send('patreon', $body, ['X-Patreon-Event: members:pledge:create',
                'X-Patreon-Signature: ' . hash_hmac('md5', $body, $secret)]);
        };

        $this->assertSame(401, $send(500, 'wrong')['status']);
        $this->assertSame(0, $this->count_('tblPayments'));

        $answer = $send(500);
        $this->assertSame(200, $answer['status'], $answer['body']);
        $this->assertSame(200, $send(500)['status']);
        $this->assertSame(1, $this->count_("tblPayments WHERE status = 'completed'"));
        // A later, different pledge by the same member is a new payment
        $this->assertSame(200, $send(900)['status']);
        $this->assertSame(2, $this->count_("tblPayments WHERE status = 'completed'"));
        $this->assertSame(0, $this->count_('tblPayments WHERE taxAmount <> 0 OR netAmount <> amount'));
    }

    public function testKofi(): void
    {
        // VAT is on, and none is recorded: this money is not a sale of ours with VAT in it
        foreach (['payment.tax_enabled' => '1', 'payment.tax_rate' => '20.00', 'payment.invoice.vat_number' => 'GB123456789'] as $key => $value) {
            $this->setting($key, $value);
        }
        $user = $this->user()['userID'];
        $email = $this->value('SELECT email FROM tblUsers WHERE userID = ?', [$user]);
        $send = function (string $txn, string $from, string $token = self::SECRET): array {
            $data = json_encode(['verification_token' => $token, 'type' => 'Donation', 'amount' => '3.00',
                'currency' => 'USD', 'email' => $from, 'from_name' => 'A', 'kofi_transaction_id' => $txn]);
            return $this->send('kofi', http_build_query(['data' => $data]), [], 'application/x-www-form-urlencoded');
        };

        $this->assertSame(401, $send('k1', $email, 'wrong')['status']);
        $this->assertSame(0, $this->count_('tblPayments'));

        $answer = $send('k1', $email);
        $this->assertSame(200, $answer['status'], $answer['body']);
        $this->assertSame(200, $send('k1', $email)['status']);
        $this->assertSame(1, $this->count_("tblPayments WHERE status = 'completed'"));
        $this->assertSame(1, $this->processed('kofi'));

        // Nobody to record it against: kept for a person to deal with, not marked done
        $this->assertSame(200, $send('k2', 'stranger@example.com')['status']);
        $this->assertSame(1, $this->count_("tblInboundWebhooks WHERE eventID = 'k2' AND status = 'failed'"));
        $this->assertSame(1, $this->count_('tblPayments'));

        // The shared token is a secret and is not copied into the log
        $this->assertSame(0, $this->count_("tblInboundWebhooks WHERE payload LIKE '%" . self::SECRET
            . "%' OR signature LIKE '%" . self::SECRET . "%'"));
        $this->assertSame(0, $this->count_('tblPayments WHERE taxAmount <> 0 OR netAmount <> amount'));
    }

    /** Make the named change fail, as a database fault would */
    private function breakWrites(string $when, string $table, string $condition = '1'): void
    {
        $this->assertNotFalse($this->db->query("CREATE TRIGGER test_break BEFORE {$when} ON {$table} FOR EACH ROW
            BEGIN IF {$condition} THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'test fault'; END IF; END"));
    }

    private function mendWrites(): void
    {
        $this->db->query('DROP TRIGGER IF EXISTS test_break');
    }

    private function event(string $id, string $type, array $object): string
    {
        return (string) json_encode(['id' => $id, 'type' => $type, 'data' => ['object' => $object]]);
    }

    private function checkoutSession(int $user, string $id, int $tier = 1, array $more = []): array
    {
        return $more + ['id' => $id, 'mode' => 'subscription', 'payment_intent' => null, 'invoice' => "in_{$id}",
            'subscription' => "sub_{$id}", 'payment_status' => 'paid', 'amount_total' => 1000, 'currency' => 'gbp',
            'metadata' => ['signula_user_id' => $user, 'signula_tier_id' => $tier, 'signula_billing_cycle' => 'monthly']];
    }

    private function subscription(int $user, string $providerID, string $provider = 'stripe', string $status = 'active'): int
    {
        return $this->insertRecord('tblSubscriptions', [
            'userID' => $user, 'tierID' => 2, 'subscriptionStatus' => $status, 'billingCycle' => 'monthly',
            'amount' => '10.00', 'currency' => 'GBP', 'paymentMethod' => $provider,
            'paymentProviderSubscriptionID' => $providerID, 'startDate' => '2097-01-10',
            'currentPeriodStart' => '2097-01-10', 'currentPeriodEnd' => '2097-02-10',
        ]);
    }

    private function periodEnd(int $subscriptionID): string
    {
        return (string) $this->value('SELECT currentPeriodEnd FROM tblSubscriptions WHERE subscriptionID = ?', [$subscriptionID]);
    }

    private static function on(int $days): int
    {
        return strtotime(gmdate('Y-m-d') . ' 12:00 UTC') + $days * 86400;
    }

    /** A plan paid up to $paidTo days from today */
    private function paidTo(string $providerID, int $paidTo, string $provider = 'stripe', string $status = 'active'): int
    {
        $plan = $this->subscription($this->user()['userID'], $providerID, $provider, $status);
        $this->sql('UPDATE tblSubscriptions SET startDate = ?, currentPeriodStart = ?, currentPeriodEnd = ? WHERE subscriptionID = ?',
            [gmdate('Y-m-d', self::on($paidTo - 90)), gmdate('Y-m-d', self::on($paidTo - 30)), gmdate('Y-m-d', self::on($paidTo)), $plan]);
        return $plan;
    }

    /** A renewal invoice for the period $from..$to, in either of Stripe's layouts */
    private function invoice(string $id, string $sub, int $from, int $to, bool $newer = false): array
    {
        $line = ['period' => ['start' => self::on($from), 'end' => self::on($to)]];
        $line += $newer ? ['parent' => ['type' => 'subscription_item_details', 'subscription_item_details' => ['proration' => false]]]
            : ['type' => 'subscription', 'proration' => false];
        // An adjustment line reaching further must not be taken for the period
        $adjust = ['period' => ['start' => self::on($from), 'end' => self::on($to + 200)]]
            + ($newer ? ['parent' => ['type' => 'subscription_item_details', 'subscription_item_details' => ['proration' => true]]]
                : ['type' => 'subscription', 'proration' => true]);

        return ['id' => $id, 'amount_paid' => 1000, 'currency' => 'gbp', 'billing_reason' => 'subscription_cycle',
            'lines' => ['data' => [$adjust, $line]]]
            + ($newer ? ['parent' => ['subscription_details' => ['subscription' => $sub]]] : ['subscription' => $sub]);
    }

    private function send_invoice(string $event, array $invoice, string $type = 'invoice.paid'): void
    {
        $answer = $this->stripe($this->event($event, $type, $invoice));
        $this->assertSame(200, $answer['status'], $answer['body']);
    }

    private function ends(int $plan): string
    {
        return $this->periodEnd($plan);
    }

    public function testStripeRenewalsTakeTheDatesOfTheInvoiceInBothLayouts(): void
    {
        foreach ([false, true] as $newer) {
            $sub = 'sub_dates_' . (int) $newer;
            // Two months behind: the notices in between never arrived
            $plan = $this->paidTo($sub, -60, 'stripe', 'past_due');
            $this->send_invoice("evt_d1{$sub}", $this->invoice("in_1{$sub}", $sub, 0, 31, $newer));
            $this->assertSame(gmdate('Y-m-d', self::on(31)), $this->ends($plan), "newer layout {$newer}");
            $this->assertSame(gmdate('Y-m-d', self::on(0)),
                $this->value('SELECT currentPeriodStart FROM tblSubscriptions WHERE subscriptionID = ?', [$plan]));

            // An older invoice arriving afterwards is recorded but moves nothing back
            $this->send_invoice("evt_d2{$sub}", $this->invoice("in_0{$sub}", $sub, -30, 0, $newer));
            $this->assertSame(gmdate('Y-m-d', self::on(31)), $this->ends($plan));
            $this->assertSame(gmdate('Y-m-d', self::on(0)),
                $this->value('SELECT currentPeriodStart FROM tblSubscriptions WHERE subscriptionID = ?', [$plan]));
            $this->assertSame(2, $this->count_("tblPayments WHERE subscriptionID = {$plan}"));
        }
    }

    public function testAStripeInvoiceThatPaysForNoPeriodMovesNothing(): void
    {
        $plan = $this->paidTo('sub_extra', 200, 'stripe', 'past_due');
        $period = ['start' => self::on(0), 'end' => self::on(400)];
        $lines = [
            'part-period adjustment' => [200, ['type' => 'subscription', 'proration' => true, 'period' => $period]],
            'one-off item' => [500, ['type' => 'invoiceitem', 'proration' => false, 'period' => $period]],
            'nothing to pay' => [0, ['parent' => ['type' => 'invoice_item_details'], 'period' => $period]],
        ];
        // The renewal is still unpaid, so its retry must survive
        $this->sql("INSERT INTO tblBillingSchedule (taskType, targetType, targetID, scheduledFor, status, createdAt)
            VALUES ('dunning_retry', 'subscription', ?, NOW() + INTERVAL 1 DAY, 'pending', NOW())", [$plan]);
        $n = 0;
        foreach ($lines as $what => [$amount, $line]) {
            $invoice = ['id' => 'in_x' . ++$n, 'subscription' => 'sub_extra', 'amount_paid' => $amount, 'currency' => 'gbp',
                'billing_reason' => 'subscription_update', 'lines' => ['data' => [$line]]];
            $this->send_invoice("evt_x{$n}", $invoice);
            $this->send_invoice("evt_y{$n}", $invoice, 'invoice.payment_succeeded');
            $this->assertSame(gmdate('Y-m-d', self::on(200)), $this->ends($plan), $what);
        }
        $this->assertSame('past_due', $this->value('SELECT subscriptionStatus FROM tblSubscriptions WHERE subscriptionID = ?', [$plan]));
        $this->assertSame(2, $this->count_("tblPayments WHERE subscriptionID = {$plan} AND status = 'completed'"), 'money taken is on record once');
        $this->assertSame(1, $this->count_("tblBillingSchedule WHERE targetID = {$plan} AND taskType = 'dunning_retry' AND status = 'pending'"));
    }

    public function testTheTrialLengthIsSentToStripeWithTheCheckout(): void
    {
        $this->chooseCard($this->user()['userID']);
        parse_str((string) file_get_contents(self::$web . '/stripe_sent'), $sent);
        $this->assertSame('14', $sent['subscription_data']['trial_period_days'] ?? null);
        $this->assertSame('14', $sent['metadata']['signula_trial_days'] ?? null);
    }

    public function testARenewalWithoutADateCatchesUpAfterMissedNotices(): void
    {
        $plan = $this->paidTo('sub_nodate', -60, 'stripe', 'past_due');
        $this->send_invoice('evt_nd', ['id' => 'in_nd', 'subscription' => 'sub_nodate', 'amount_paid' => 1000, 'currency' => 'gbp',
            'billing_reason' => 'subscription_cycle']);
        $this->assertSame(date('Y-m-d', strtotime(gmdate('Y-m-d') . ' +1 month')), $this->ends($plan));
    }

    public function testPayPalRenewalsTakeTheNextBillingTime(): void
    {
        $sale = fn (string $id, string $sub) => $this->assertSame(200, $this->paypal("WH-{$id}", 'PAYMENT.SALE.COMPLETED',
            ['id' => $id, 'billing_agreement_id' => $sub, 'amount' => ['total' => '10.00', 'currency' => 'GBP']]));
        $plan = $this->paidTo('I-NEXT', -60, 'paypal', 'past_due');
        file_put_contents(self::$web . '/paypal_next', gmdate('Y-m-d\TH:i:s\Z', self::on(20)));
        $sale('SALE-N1', 'I-NEXT');
        $this->assertSame(gmdate('Y-m-d', self::on(20)), $this->ends($plan));

        // PayPal not yet moved on (its time is today): one cycle on instead
        $plan = $this->paidTo('I-SAME', 0, 'paypal');
        file_put_contents(self::$web . '/paypal_next', gmdate('Y-m-d\TH:i:s\Z', self::on(0)));
        $sale('SALE-N2', 'I-SAME');
        $this->assertSame(date('Y-m-d', strtotime(gmdate('Y-m-d') . ' +1 month')), $this->ends($plan));
        unlink(self::$web . '/paypal_next');
    }

    public function testAFailedStripeRenewalEndsThePaidDaysWhereItsPeriodBegan(): void
    {
        $fail = fn (string $id, array $invoice) => $this->send_invoice($id, $invoice, 'invoice.payment_failed');
        // Recorded as paid for a year ahead, but the invoice for the period starting today failed
        $plan = $this->paidTo('sub_year', 350);
        $this->sql('UPDATE tblSubscriptions SET startDate = ?, currentPeriodStart = ? WHERE subscriptionID = ?',
            [gmdate('Y-m-d', self::on(-16)), gmdate('Y-m-d', self::on(-16)), $plan]);
        $fail('evt_fy', $this->invoice('in_fy', 'sub_year', -2, 363, true));
        $this->assertSame(gmdate('Y-m-d', self::on(-2)), $this->ends($plan));
        $this->assertSame('past_due', $this->value('SELECT subscriptionStatus FROM tblSubscriptions WHERE subscriptionID = ?', [$plan]));

        // A failure told late, for a period since paid, changes nothing
        $plan = $this->paidTo('sub_late', -1);
        $invoice = $this->invoice('in_late', 'sub_late', -1, 30);
        $this->send_invoice('evt_lp', $invoice);
        $fail('evt_lf', $invoice);
        $this->assertSame(gmdate('Y-m-d', self::on(30)), $this->ends($plan));
        $this->assertSame('active', $this->value('SELECT subscriptionStatus FROM tblSubscriptions WHERE subscriptionID = ?', [$plan]));

        // Nor does an old failure for an invoice never seen as paid
        $plan = $this->paidTo('sub_old', 20);
        $fail('evt_of', $this->invoice('in_of', 'sub_old', -40, -10));
        $this->assertSame(gmdate('Y-m-d', self::on(20)), $this->ends($plan));
    }

    public function testAStripeTrialIsStoredSoAnUnpaidOneEndsSevenDaysAfterIt(): void
    {
        $user = $this->user()['userID'];
        $this->payment($user, 'cs_trial', 'stripe');
        $session = $this->checkoutSession($user, 'cs_trial');
        $session['billing_cycle'] = 'yearly';
        $session['metadata']['signula_billing_cycle'] = 'yearly';
        $session['metadata']['signula_trial_days'] = '14';
        $this->assertSame(200, $this->stripe($this->event('evt_tr', 'checkout.session.completed', $session))['status']);

        $row = $this->sql('SELECT subscriptionStatus, trialEndsAt, currentPeriodEnd FROM tblSubscriptions WHERE userID = ?', [$user])[0];
        $this->assertSame('trial', $row['subscriptionStatus']);
        $this->assertSame(gmdate('Y-m-d', self::on(14)), substr((string) $row['trialEndsAt'], 0, 10));
        $this->assertSame(gmdate('Y-m-d', self::on(14)), $row['currentPeriodEnd'], 'not a year away');
    }

    public function testStripeSubscriptionIsActiveWhateverOrderTheEventsArriveIn(): void
    {
        $user = $this->user()['userID'];
        $this->payment($user, 'cs_o', 'stripe');
        $invoice = ['id' => 'in_cs_o', 'subscription' => 'sub_cs_o', 'amount_paid' => 1000, 'currency' => 'gbp',
            'billing_reason' => 'subscription_create'];
        $paid = $this->event('evt_o1', 'invoice.paid', $invoice);

        $this->assertSame(500, $this->stripe($paid)['status'], 'the sender must try again');
        $this->assertSame(200, $this->stripe($this->event('evt_o2', 'checkout.session.completed',
            $this->checkoutSession($user, 'cs_o')))['status']);
        $this->assertSame(1, $this->count_("tblSubscriptions WHERE subscriptionStatus = 'active'"));
        $this->assertSame(200, $this->stripe($paid)['status']);
        $this->assertSame(1, $this->count_('tblPayments'));
        $this->assertSame(1, $this->count_('tblSubscriptions'));
    }

    public function testACheckoutIsNotDoneUntilItsSubscriptionExists(): void
    {
        $user = $this->user()['userID'];
        $paymentID = $this->payment($user, 'cs_f', 'stripe');
        $body = $this->event('evt_f', 'checkout.session.completed', $this->checkoutSession($user, 'cs_f'));

        $this->breakWrites('INSERT', 'tblSubscriptions');
        try {
            $this->assertSame(500, $this->stripe($body)['status']);
            $this->assertSame(0, $this->processed('stripe'));
        } finally {
            $this->mendWrites();
        }
        $this->assertSame(200, $this->stripe($body)['status']);
        $this->assertSame('completed', $this->paymentStatus($paymentID));
        $this->assertSame(1, $this->count_("tblSubscriptions WHERE subscriptionStatus = 'active'"));
        $this->assertSame(1, $this->count_('tblPayments'));

        // One that can never succeed is kept for a person to look at; its
        // subscription is cancelled first, which needs the key
        $this->secret('payment.stripe.secret_key', 'sk_test_only');
        $this->payment($user, 'cs_g', 'stripe');
        $this->assertSame(200, $this->stripe($this->event('evt_g', 'checkout.session.completed',
            $this->checkoutSession($user, 'cs_g', 999999)))['status']);
        $this->assertSame(1, $this->count_("tblInboundWebhooks WHERE eventID = 'evt_g' AND status = 'failed'"));
    }

    public function testAStripePaymentThatCannotBeCompletedIsAskedForAgain(): void
    {
        $user = $this->user()['userID'];
        $paymentID = $this->payment($user, 'pi_x', 'stripe');
        $body = $this->event('evt_x', 'payment_intent.succeeded', ['id' => 'pi_x', 'amount' => 1000, 'currency' => 'gbp']);

        $this->breakWrites('UPDATE', 'tblPayments');
        try {
            $this->assertSame(500, $this->stripe($body)['status']);
        } finally {
            $this->mendWrites();
        }
        $this->assertSame('pending', $this->paymentStatus($paymentID));
        $this->assertSame(200, $this->stripe($body)['status']);
        $this->assertSame('completed', $this->paymentStatus($paymentID));
    }

    public function testAFirstInvoiceSentAgainDoesNotSwitchACancelledSubscriptionBackOn(): void
    {
        $user = $this->user()['userID'];
        $id = $this->subscription($user, 'sub_c', 'stripe', 'cancelled');
        $invoice = ['id' => 'in_c', 'subscription' => 'sub_c', 'amount_paid' => 1000, 'currency' => 'gbp',
            'billing_reason' => 'subscription_create'];
        $this->assertSame(200, $this->stripe($this->event('evt_c', 'invoice.paid', $invoice))['status']);
        $this->assertSame('cancelled', $this->value('SELECT subscriptionStatus FROM tblSubscriptions WHERE subscriptionID = ?', [$id]));

        $paypal = $this->subscription($this->user()['userID'], 'I-C', 'paypal', 'cancelled');
        $this->assertSame(200, $this->paypal('WH-C', 'BILLING.SUBSCRIPTION.ACTIVATED', ['id' => 'I-C']));
        $this->assertSame('cancelled', $this->value('SELECT subscriptionStatus FROM tblSubscriptions WHERE subscriptionID = ?', [$paypal]));
    }

    private function paypal(string $id, string $type, array $resource): int
    {
        return $this->send('paypal', (string) json_encode(['id' => $id, 'event_type' => $type, 'resource' => $resource]),
            self::paypalHeaders())['status'];
    }

    private static function paypalHeaders(): array
    {
        return ['PayPal-Auth-Algo: SHA256withRSA', 'PayPal-Cert-Url: https://example.com/c', 'PayPal-Transmission-Id: id-1',
            'PayPal-Transmission-Sig: good', 'PayPal-Transmission-Time: 2026-01-01T00:00:00Z'];
    }

    public function testAPayPalCaptureIsAskedForAgainUntilItIsOnRecord(): void
    {
        $user = $this->user()['userID'];
        // Not yet captured on our side: the row still carries the order ID
        $paymentID = $this->payment($user, 'ORDER-9', 'paypal');
        $capture = ['id' => 'CAP-9', 'amount' => ['value' => '10.00', 'currency_code' => 'GBP'],
            'supplementary_data' => ['related_ids' => ['order_id' => 'ORDER-9']]];

        $this->breakWrites('UPDATE', 'tblPayments');
        try {
            $this->assertSame(500, $this->paypal('WH-9', 'PAYMENT.CAPTURE.COMPLETED', $capture));
        } finally {
            $this->mendWrites();
        }
        $this->assertSame(200, $this->paypal('WH-9', 'PAYMENT.CAPTURE.COMPLETED', $capture));
        $this->assertSame('completed', $this->paymentStatus($paymentID));
        $this->assertSame(500, $this->paypal('WH-10', 'PAYMENT.CAPTURE.COMPLETED', ['id' => 'CAP-UNKNOWN']));
    }

    public function testMoneyWithNothingToPutItAgainstIsNotMarkedDone(): void
    {
        $this->assertSame(500, $this->paypal('WH-S', 'PAYMENT.SALE.COMPLETED',
            ['id' => 'SALE-1', 'billing_agreement_id' => 'I-NONE', 'amount' => ['total' => '10.00', 'currency' => 'GBP']]));
        $body = (string) json_encode(['id' => 'd-c', 'event' => ['id' => 'c', 'type' => 'charge:confirmed',
            'data' => ['id' => 'charge-none', 'code' => 'C9']]]);
        $this->assertSame(500, $this->send('coinbase', $body,
            ['X-CC-Webhook-Signature: ' . hash_hmac('sha256', $body, self::SECRET)])['status']);
        $this->assertSame(0, $this->processed('paypal') + $this->processed('coinbase'));
    }

    public function testARenewalThatFailsPartWayLeavesNothingAndCanBeSentAgain(): void
    {
        $user = $this->user()['userID'];
        $id = $this->subscription($user, 'sub_r');
        $invoice = ['id' => 'in_r', 'subscription' => 'sub_r', 'amount_paid' => 1000, 'currency' => 'gbp',
            'billing_reason' => 'subscription_cycle'];
        $body = $this->event('evt_r', 'invoice.paid', $invoice);

        $this->breakWrites('UPDATE', 'tblSubscriptions', 'NEW.currentPeriodEnd <> OLD.currentPeriodEnd');
        try {
            $this->assertSame(500, $this->stripe($body)['status']);
            $this->assertSame(0, $this->count_('tblPayments'), 'money recorded without the period it pays for');
            $this->assertSame('2097-02-10', $this->periodEnd($id));
        } finally {
            $this->mendWrites();
        }

        $this->assertSame(200, $this->stripe($body)['status']);
        $this->assertSame(200, $this->stripe($this->event('evt_r2', 'invoice.payment_succeeded', $invoice))['status']);
        $this->assertSame(1, $this->count_("tblPayments WHERE status = 'completed'"));
        $this->assertSame('2097-03-10', $this->periodEnd($id), 'the period moves once, and stays where the renewal put it');
        $this->assertSame('2097-03-10', (string) $this->value('SELECT nextBillingDate FROM tblSubscriptions WHERE subscriptionID = ?', [$id]));
    }

    public function testARenewalLeftHalfDoneIsFinishedWithoutASecondPayment(): void
    {
        $user = $this->user()['userID'];
        $id = $this->subscription($user, 'sub_h');
        $paymentID = $this->payment($user, 'in_h', 'stripe');
        $this->sql("UPDATE tblPayments SET status = 'completed', subscriptionID = ? WHERE paymentID = ?", [$id, $paymentID]);
        $body = $this->event('evt_h', 'invoice.paid', ['id' => 'in_h', 'subscription' => 'sub_h', 'amount_paid' => 1000,
            'currency' => 'gbp', 'billing_reason' => 'subscription_cycle']);

        $this->assertSame(200, $this->stripe($body)['status']);
        $this->assertSame(1, $this->count_('tblPayments'));
        $this->assertSame('2097-03-10', $this->periodEnd($id));
    }

    public function testOnePayPalSaleRenewsOnceHoweverOftenItIsAnnounced(): void
    {
        $user = $this->user()['userID'];
        $id = $this->subscription($user, 'I-1', 'paypal');
        $sale = ['id' => 'SALE-7', 'billing_agreement_id' => 'I-1', 'amount' => ['total' => '10.00', 'currency' => 'GBP']];

        $this->assertSame(200, $this->paypal('WH-A', 'PAYMENT.SALE.COMPLETED', $sale));
        $this->assertSame(200, $this->paypal('WH-B', 'PAYMENT.SALE.COMPLETED', $sale));
        $this->assertSame(1, $this->count_('tblPayments'));
        $this->assertSame('2097-03-10', $this->periodEnd($id));
    }

    public function testPartRefundsAddUpAndEachCountsOnce(): void
    {
        $user = $this->user()['userID'];
        $stripe = $this->payment($user, 'in_back', 'stripe');
        $paypal = $this->payment($user, 'CAP-B', 'paypal');
        $refunded = fn (int $id): array => $this->sql('SELECT status, refundAmount FROM tblPayments WHERE paymentID = ?', [$id])[0];
        $charge = fn (string $id, int $soFar): int => $this->stripe($this->event($id, 'charge.refunded',
            ['id' => 'ch_1', 'payment_intent' => 'pi_x1', 'invoice' => 'in_back', 'amount' => 1000,
                'amount_refunded' => $soFar, 'currency' => 'gbp']))['status'];

        // Not completed yet: asked for again
        $this->assertSame(500, $charge('evt_b0', 300));
        $this->sql("UPDATE tblPayments SET status = 'completed'");

        $this->assertSame(200, $charge('evt_b1', 300));
        $this->assertSame(200, $charge('evt_b2', 700));
        $this->assertSame(200, $charge('evt_b0', 300));   // an older total arriving late
        $this->assertSame(['status' => 'partially_refunded', 'refundAmount' => '7.00'], $refunded($stripe));
        $this->assertSame(200, $charge('evt_b3', 1000));
        $this->assertSame(['status' => 'refunded', 'refundAmount' => '10.00'], $refunded($stripe));

        $back = fn (string $event, string $refund): int => $this->paypal($event, 'PAYMENT.CAPTURE.REFUNDED',
            ['id' => $refund, 'amount' => ['value' => '3.00', 'currency_code' => 'GBP'],
                'links' => [['rel' => 'up', 'href' => 'https://example.com/v2/payments/captures/CAP-B']]]);
        $this->assertSame(200, $back('WH-R1', 'R1'));
        $this->assertSame(200, $back('WH-R2', 'R2'));
        $this->assertSame(200, $back('WH-R3', 'R2'));   // the same refund announced again
        $this->assertSame(['status' => 'partially_refunded', 'refundAmount' => '6.00'], $refunded($paypal));
    }

    public function testARenewalWithNothingToPayStillMovesThePeriodOnlyOnce(): void
    {
        $user = $this->user()['userID'];
        $stripe = $this->subscription($user, 'sub_z');
        $paypal = $this->subscription($this->user()['userID'], 'I-Z', 'paypal');
        $invoice = ['id' => 'in_z', 'subscription' => 'sub_z', 'amount_paid' => 0, 'currency' => 'gbp',
            'billing_reason' => 'subscription_cycle'];
        $sale = ['id' => 'SALE-Z', 'billing_agreement_id' => 'I-Z', 'amount' => ['total' => '0.00', 'currency' => 'GBP']];

        $this->assertSame(200, $this->stripe($this->event('evt_z1', 'invoice.paid', $invoice))['status']);
        $this->assertSame(200, $this->stripe($this->event('evt_z2', 'invoice.payment_succeeded', $invoice))['status']);
        $this->assertSame(200, $this->paypal('WH-Z1', 'PAYMENT.SALE.COMPLETED', $sale));
        $this->assertSame(200, $this->paypal('WH-Z2', 'PAYMENT.SALE.COMPLETED', $sale));
        $this->assertSame('2097-03-10', $this->periodEnd($stripe));
        $this->assertSame('2097-03-10', $this->periodEnd($paypal));
    }

    private function otherTier(): int
    {
        $slug = 'other-' . bin2hex(random_bytes(4));
        return $this->insertRecord('tblSubscriptionTiers', ['tierName' => $slug, 'tierSlug' => $slug,
            'monthlyPrice' => '10.00', 'yearlyPrice' => '100.00', 'currency' => 'GBP', 'trialDays' => 14, 'features' => '[]', 'featureLimits' => '{}']);
    }

    private function coinbase(string $id, string $type, string $charge): int
    {
        $body = (string) json_encode(['id' => "d-{$id}", 'event' => ['id' => $id, 'type' => $type,
            'data' => ['id' => $charge, 'code' => 'C1']]]);
        return $this->send('coinbase', $body,
            ['X-CC-Webhook-Signature: ' . hash_hmac('sha256', $body, self::SECRET)])['status'];
    }

    /** The message is answered "send it again" while $table cannot be written */
    private function assertAskedForAgainWhileBroken(callable $deliver, string $when, string $table, string $condition = '1'): void
    {
        $this->breakWrites($when, $table, $condition);
        try {
            $this->assertSame(500, $deliver());
        } finally {
            $this->mendWrites();
        }
    }

    public function testEachPaymentThatCannotBeCompletedIsAskedForAgain(): void
    {
        $user = $this->user()['userID'];
        $checkout = $this->payment($user, 'cs_f', 'stripe');
        $deliver = fn (): int => $this->stripe($this->event('evt_f', 'checkout.session.completed',
            $this->checkoutSession($user, 'cs_f', 1, ['mode' => 'payment'])))['status'];
        $this->assertAskedForAgainWhileBroken($deliver, 'UPDATE', 'tblPayments');
        $this->assertSame(200, $deliver());
        $this->assertSame('completed', $this->paymentStatus($checkout));

        foreach (['charge:confirmed', 'charge:resolved'] as $n => $type) {
            $payment = $this->payment($user, "charge-f{$n}", 'coinbase');
            $deliver = fn (): int => $this->coinbase("f{$n}", $type, "charge-f{$n}");
            $this->assertAskedForAgainWhileBroken($deliver, 'UPDATE', 'tblPayments');
            $this->assertSame(200, $deliver(), $type);
            $this->assertSame('completed', $this->paymentStatus($payment));
        }
    }

    public function testMessagesAheadOfTheirRecordAreAskedForAgain(): void
    {
        $user = $this->user()['userID'];
        $this->assertSame(500, $this->stripe($this->event('evt_n', 'checkout.session.completed',
            $this->checkoutSession($user, 'cs_none', 1, ['mode' => 'payment'])))['status'], 'checkout with no payment');

        $this->payment($user, 'CAP-P', 'paypal');
        $refund = fn (string $capture): int => $this->paypal("WH-{$capture}", 'PAYMENT.CAPTURE.REFUNDED',
            ['id' => "R-{$capture}", 'amount' => ['value' => '3.00', 'currency_code' => 'GBP'],
                'links' => [['rel' => 'up', 'href' => "https://example.com/v2/payments/captures/{$capture}"]]]);
        $this->assertSame(500, $refund('CAP-P'), 'refund of a payment not completed yet');
        $this->assertSame(500, $refund('CAP-NONE'), 'refund of a payment not on record');

        $this->assertSame(500, $this->paypal('WH-A', 'BILLING.SUBSCRIPTION.ACTIVATED', ['id' => 'I-NONE']), 'early activation');
        $this->assertSame(500, $this->coinbase('r0', 'charge:resolved', 'charge-none'), 'resolved charge with no payment');
    }

    public function testAPayPalRenewalThatFailsIsAskedForAgain(): void
    {
        $id = $this->subscription($this->user()['userID'], 'I-R', 'paypal');
        $deliver = fn (): int => $this->paypal('WH-PR', 'PAYMENT.SALE.COMPLETED',
            ['id' => 'SALE-R', 'billing_agreement_id' => 'I-R', 'amount' => ['total' => '10.00', 'currency' => 'GBP']]);
        $this->assertAskedForAgainWhileBroken($deliver, 'UPDATE', 'tblSubscriptions');
        $this->assertSame(200, $deliver());
        $this->assertSame('2097-03-10', $this->periodEnd($id));
    }

    public function testACompletedCheckoutSwitchesItsSubscriptionOn(): void
    {
        $user = $this->user()['userID'];
        $this->payment($user, 'cs_on', 'stripe');
        $this->assertSame(200, $this->stripe($this->event('evt_on', 'checkout.session.completed',
            $this->checkoutSession($user, 'cs_on')))['status']);
        $this->assertSame(1, $this->count_("tblSubscriptions WHERE paymentProviderSubscriptionID = 'sub_cs_on' AND subscriptionStatus = 'active'"));
    }

    public function testAPaymentAndItsSubscriptionAreCompletedTogether(): void
    {
        $user = $this->user()['userID'];
        $id = $this->subscription($user, 'sub_t', 'stripe', 'pending');
        $payment = $this->payment($user, 'pi_t', 'stripe');
        $this->sql('UPDATE tblPayments SET subscriptionID = ? WHERE paymentID = ?', [$id, $payment]);
        $deliver = fn (): int => $this->stripe($this->event('evt_t', 'payment_intent.succeeded',
            ['id' => 'pi_t', 'amount' => 1000, 'currency' => 'gbp']))['status'];
        $this->assertAskedForAgainWhileBroken($deliver, 'UPDATE', 'tblSubscriptions');
        $this->assertSame('pending', $this->paymentStatus($payment), 'completed without its subscription');
        $this->assertSame(200, $deliver());
        $this->assertSame('completed', $this->paymentStatus($payment));
    }

    public function testARefundNeverExceedsWhatWasPaid(): void
    {
        $payment = $this->payment($this->user()['userID'], 'pi_cap', 'stripe');
        $this->sql("UPDATE tblPayments SET status = 'completed'");
        $this->assertSame(200, $this->stripe($this->event('evt_cap', 'charge.refunded',
            ['id' => 'ch_c', 'payment_intent' => 'pi_cap', 'amount' => 1500, 'amount_refunded' => 1500, 'currency' => 'gbp']))['status']);
        $this->assertSame('10.00', $this->value('SELECT refundAmount FROM tblPayments WHERE paymentID = ?', [$payment]));

        $other = $this->payment($this->user()['userID'], 'CAP-M', 'paypal');
        $this->sql("UPDATE tblPayments SET status = 'completed' WHERE paymentID = ?", [$other]);
        $this->assertSame(200, $this->paypal('WH-M', 'PAYMENT.CAPTURE.REFUNDED', ['id' => 'R-M',
            'amount' => ['value' => '15.00', 'currency_code' => 'GBP'],
            'links' => [['rel' => 'up', 'href' => 'https://example.com/v2/payments/captures/CAP-M']]]));
        $this->assertSame('10.00', $this->value('SELECT refundAmount FROM tblPayments WHERE paymentID = ?', [$other]));
    }

    public function testAMessageThatFailsUnexpectedlyIsAskedForAgain(): void
    {
        $this->payment($this->user()['userID'], 'pi_u', 'stripe');
        $this->sql("UPDATE tblPayments SET status = 'completed'");
        $deliver = fn (): int => $this->stripe($this->event('evt_u', 'charge.refunded',
            ['id' => 'ch_u', 'payment_intent' => 'pi_u', 'amount' => 1000, 'amount_refunded' => 1000, 'currency' => 'gbp']))['status'];
        $this->assertAskedForAgainWhileBroken($deliver, 'UPDATE', 'tblPayments');
        $this->assertSame(200, $deliver());
    }

    public function testARenewalKeepsItsProofAndItsPlanChangeOrDoesNothing(): void
    {
        $id = $this->subscription($this->user()['userID'], 'sub_k');
        $tier = $this->otherTier();
        $this->sql("INSERT INTO tblPlanChanges (subscriptionID, userID, fromTierID, toTierID, fromCycle, toCycle, fromPrice,
                price, currency, choiceID, providerPlanID, status, effectiveAt, askedAt)
             SELECT subscriptionID, userID, tierID, ?, 'monthly', 'monthly', 10, 10, 'GBP', 1, 'price_k', 'agreed',
                currentPeriodEnd, UTC_TIMESTAMP() FROM tblSubscriptions WHERE subscriptionID = ?", [$tier, $id]);
        $invoice = ['id' => 'in_k', 'subscription' => 'sub_k', 'amount_paid' => 1000, 'currency' => 'gbp',
            'billing_reason' => 'subscription_cycle', 'lines' => ['data' => [['type' => 'subscription', 'proration' => false,
                'price' => ['id' => 'price_k'], 'period' => ['start' => strtotime('2097-02-10 UTC'),
                    'end' => strtotime('2097-03-10 UTC')]]]]];
        $deliver = fn (string $event = 'evt_k'): int => $this->stripe($this->event($event, 'invoice.paid', $invoice))['status'];

        $this->assertAskedForAgainWhileBroken($deliver, 'INSERT', 'tblBillingAttempts');
        $this->assertSame('2097-02-10', $this->periodEnd($id), 'renewed with no record that it was');
        $this->assertSame(0, $this->count_('tblPayments'));
        $this->assertAskedForAgainWhileBroken($deliver, 'UPDATE', 'tblSubscriptions', 'NEW.tierID <> OLD.tierID');
        $this->assertSame('2097-02-10', $this->periodEnd($id), 'renewed on the old plan');

        $this->assertSame(200, $deliver());
        $this->assertSame($tier, (int) $this->value('SELECT tierID FROM tblSubscriptions WHERE subscriptionID = ?', [$id]));

        // The same payment announced under another key does not move the period again
        $this->sql("UPDATE tblBillingAttempts SET idempotencyKey = 'other-route'");
        $this->assertSame(200, $deliver('evt_k2'));
        $this->assertSame('2097-03-10', $this->periodEnd($id));
    }

    /**
     * Send $body to Stripe while another connection holds a row, let that
     * connection finish its own change, then return the answer's status.
     */
    private function deliverWhileRowIsHeld(string $lock, string $body, callable $meanwhile, string $provider = 'stripe'): int
    {
        $this->db->begin_transaction();
        $this->sql($lock);
        $t = time();
        $curl = curl_init(self::$base . "/webhooks/{$provider}");
        curl_setopt_array($curl, [CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json'], $provider === 'paypal'
                ? self::paypalHeaders()
                : ["Stripe-Signature: t={$t},v1=" . hash_hmac('sha256', "{$t}.{$body}", self::SECRET)])]);
        $multi = curl_multi_init();
        curl_multi_add_handle($multi, $curl);
        $running = 1;
        $pump = static function (float $seconds) use ($multi, &$running): void {
            $until = microtime(true) + $seconds;
            do {
                curl_multi_exec($multi, $running);
                curl_multi_select($multi, 0.05);
            } while ($running && microtime(true) < $until);
        };
        try {
            $pump(2.0);
            $this->assertSame(1, $running, 'the delivery did not wait for the row');
            $meanwhile();
        } finally {
            $this->db->commit();
        }
        $pump(30.0);
        return (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
    }

    public function testARefundWaitsForAnotherRefundOfTheSamePayment(): void
    {
        $payment = $this->payment($this->user()['userID'], 'pi_w', 'stripe');
        $this->sql("UPDATE tblPayments SET status = 'completed'");
        $body = $this->event('evt_w', 'charge.refunded',
            ['id' => 'ch_w', 'payment_intent' => 'pi_w', 'amount' => 1000, 'amount_refunded' => 300, 'currency' => 'gbp']);
        $status = $this->deliverWhileRowIsHeld("SELECT * FROM tblPayments WHERE paymentID = {$payment} FOR UPDATE", $body,
            fn () => $this->sql("UPDATE tblPayments SET status = 'partially_refunded', refundAmount = 7.00 WHERE paymentID = ?", [$payment]));
        $this->assertSame(200, $status);
        $this->assertSame('7.00', $this->value('SELECT refundAmount FROM tblPayments WHERE paymentID = ?', [$payment]));
    }

    public function testARenewalWaitsForAnotherDeliveryOfTheSameRenewal(): void
    {
        $user = $this->user()['userID'];
        $id = $this->subscription($user, 'sub_w');
        $body = $this->event('evt_wr', 'invoice.paid', ['id' => 'in_w', 'subscription' => 'sub_w', 'amount_paid' => 1000,
            'currency' => 'gbp', 'billing_reason' => 'subscription_cycle']);
        $status = $this->deliverWhileRowIsHeld("SELECT * FROM tblSubscriptions WHERE subscriptionID = {$id} FOR UPDATE", $body,
            function () use ($user, $id): void {
                $payment = $this->payment($user, 'in_w', 'stripe');
                $this->sql("UPDATE tblPayments SET status = 'completed', subscriptionID = ? WHERE paymentID = ?", [$id, $payment]);
                $this->sql("UPDATE tblSubscriptions SET currentPeriodEnd = '2097-03-10' WHERE subscriptionID = ?", [$id]);
                $this->sql("INSERT INTO tblBillingAttempts (provider, action, mode, subscriptionID, userID, idempotencyKey, status, detail)
                    VALUES ('stripe', 'webhook_renewal', 'test', ?, ?, 'stripe:invoice:in_w', 'succeeded', ?)",
                    [$id, $user, json_encode(['paymentID' => $payment])]);
            });
        $this->assertSame(200, $status);
        $this->assertSame('2097-03-10', $this->periodEnd($id));
        $this->assertSame(1, $this->count_('tblPayments'));
    }

    /** Sign in and choose PayPal at the checkout */
    private function choosePayPal(int $user, array $more = [], string $browser = 'one'): array
    {
        $this->setting('payment.paypal.enabled', '1');
        $this->login($user, $browser);
        $tier = $this->value('SELECT tierSlug FROM tblSubscriptionTiers WHERE tierID = ?', [$this->otherTier()]);
        $code = $more['discount_code'] ?? '';
        $cycle = $more['cycle'] ?? 'monthly';
        if ($code !== '') {
            // As a buyer does: the page is looked at first, which settles earlier orders
            $this->http('GET', '/checkout?' . http_build_query(['tier' => $tier, 'cycle' => $cycle, 'discount' => $code]),
                browser: $browser);
        }
        // "Renew automatically" unticked: one payment
        return $this->post('/checkout/process', $more + ['tier' => $tier, 'cycle' => $cycle,
            'pay' => $this->payValue($tier, 'paypal', false, $code, $cycle)], $browser);
    }

    private function paypalDoes(string $mode): void
    {
        file_put_contents(self::$web . '/paypal_mode', $mode);
    }

    private function comeBack(string $browser = 'one'): string
    {
        return $this->http('GET', '/checkout/success?provider=paypal', null, [], $browser)['body'];
    }

    private function order(int $user): string
    {
        return (string) $this->value("SELECT JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.paypal_order_id')) FROM tblPayments
            WHERE userID = ? ORDER BY paymentID DESC LIMIT 1", [$user]);
    }

    /** Whether PayPal took the money for the buyer's last order */
    private function moneyTaken(int $user): bool
    {
        return !empty(json_decode(file_get_contents(self::$web . '/' . $this->order($user)), true)['capture']);
    }

    private function code(int $maxUses = 1): void
    {
        $this->insertRecord('tblDiscountCodes', ['code' => 'ONCE', 'discountType' => 'percentage',
            'discountValue' => '50.00', 'maxUses' => $maxUses, 'validFrom' => '2020-01-01 00:00:00']);
    }

    private function uses(): int
    {
        return (int) $this->value("SELECT currentUses FROM tblDiscountCodes WHERE code = 'ONCE'");
    }

    private function mails(int $user): int
    {
        return (int) $this->value('SELECT COUNT(*) FROM tblEmailQueue WHERE userID = ?', [$user]);
    }

    private function captured(string $order, ?string $value = null): array
    {
        $payment = $this->sql("SELECT amount, currency FROM tblPayments WHERE transactionID IN (?, ?)", [$order, "CAP-{$order}"])[0];
        return ['id' => "CAP-{$order}", 'amount' => ['value' => $value ?? $payment['amount'], 'currency_code' => $payment['currency']],
            'supplementary_data' => ['related_ids' => ['order_id' => $order]]];
    }

    private function assertOnePaidPlan(int $user): void
    {
        $this->assertSame(1, $this->count_("tblSubscriptions WHERE userID = {$user} AND subscriptionStatus = 'active'
            AND autoRenew = 0 AND nextBillingDate IS NULL AND trialEndsAt IS NULL"));
        $this->assertSame(0, $this->count_('tblBillingSchedule'), 'a renewal was scheduled for a one-off purchase');
        $this->assertSame(1, $this->count_('tblSubscriptions'));
        $this->assertSame(1, $this->count_("tblPayments p JOIN tblSubscriptions s ON s.subscriptionID = p.subscriptionID
            WHERE p.userID = {$user} AND p.status = 'completed'"));
        $this->assertSame(1, $this->count_('tblPayments'));
    }

    public function testAPayPalPurchaseIsRecordedAndSwitchedOnByTheReturnPage(): void
    {
        $user = $this->user()['userID'];
        $answer = $this->choosePayPal($user);
        $this->assertSame(302, $answer['status'], $answer['body']);
        $order = (string) $this->value('SELECT transactionID FROM tblPayments WHERE userID = ?', [$user]);
        $this->assertStringStartsWith('ORDER-', $order, 'the order was not recorded');

        $page = $this->http('GET', '/checkout/success?provider=paypal');
        $this->assertStringContainsString('does not renew automatically', $page['body']);
        $this->assertOnePaidPlan($user);

        // The provider's message arrives after the buyer's return
        $this->assertSame(200, $this->paypal('WH-P1', 'PAYMENT.CAPTURE.COMPLETED', $this->captured($order)));
        $this->assertOnePaidPlan($user);
    }

    public function testAPayPalPurchaseIsSwitchedOnByTheMessageAlone(): void
    {
        $user = $this->user()['userID'];
        $this->choosePayPal($user);
        $order = (string) $this->value('SELECT transactionID FROM tblPayments WHERE userID = ?', [$user]);
        $capture = $this->captured($order);

        $this->assertAskedForAgainWhileBroken(
            fn (): int => $this->paypal('WH-P2', 'PAYMENT.CAPTURE.COMPLETED', $capture), 'INSERT', 'tblSubscriptions');
        $this->assertSame(1, $this->count_("tblPayments WHERE status = 'pending'"), 'recorded without its plan');

        $this->assertSame(200, $this->paypal('WH-P2', 'PAYMENT.CAPTURE.COMPLETED', $capture));
        $this->assertOnePaidPlan($user);

        // The buyer's return arrives after the message
        $this->assertStringContainsString('does not renew automatically',
            $this->http('GET', '/checkout/success?provider=paypal')['body']);
        $this->assertOnePaidPlan($user);
    }

    public function testAPayPalCaptureForAnotherAmountSwitchesNothingOn(): void
    {
        $user = $this->user()['userID'];
        $this->choosePayPal($user);
        $order = (string) $this->value('SELECT transactionID FROM tblPayments WHERE userID = ?', [$user]);
        $this->assertSame(200, $this->paypal('WH-P3', 'PAYMENT.CAPTURE.COMPLETED', $this->captured($order, '0.01')));
        $this->assertSame(0, $this->processed('paypal'), 'marked done');
        $this->assertSame(0, $this->count_('tblSubscriptions'));
        $this->assertSame(1, $this->count_("tblPayments WHERE status = 'pending'"));
    }

    public function testNoPayPalPaymentIsAskedForWhenItCannotBeUsed(): void
    {
        $user = $this->user()['userID'];
        $this->breakWrites('INSERT', 'tblPayments');
        try {
            $answer = $this->choosePayPal($user);
        } finally {
            $this->mendWrites();
        }
        $this->assertStringStartsWith('/checkout?', (string) $answer['location'], 'the buyer was sent to pay');

        $this->subscription($user, 'sub_have');
        $answer = $this->choosePayPal($user);
        $this->assertStringStartsWith('/checkout?', (string) $answer['location'], 'sent to pay with a plan already running');
        $this->assertSame(0, $this->count_('tblPayments'));
    }

    public function testAPayPalMessageWaitsForTheReturnPageWorkingOnTheSamePayment(): void
    {
        $user = $this->user()['userID'];
        $this->choosePayPal($user);
        $order = (string) $this->value('SELECT transactionID FROM tblPayments WHERE userID = ?', [$user]);
        $payment = (int) $this->value('SELECT paymentID FROM tblPayments WHERE userID = ?', [$user]);
        $body = (string) json_encode(['id' => 'WH-P4', 'event_type' => 'PAYMENT.CAPTURE.COMPLETED', 'resource' => $this->captured($order)]);

        // The return page takes the account first, and so must the message
        $status = $this->deliverWhileRowIsHeld("SELECT userID FROM tblUsers WHERE userID = {$user} FOR UPDATE", $body,
            function () use ($user, $payment): void {
                $id = $this->subscription($user, "ordered-{$payment}", 'paypal');
                $this->sql('UPDATE tblSubscriptions SET autoRenew = 0, nextBillingDate = NULL WHERE subscriptionID = ?', [$id]);
                $this->sql("UPDATE tblPayments SET status = 'completed', subscriptionID = ? WHERE paymentID = ?", [$id, $payment]);
            }, 'paypal');

        $this->assertSame(200, $status);
        $this->assertOnePaidPlan($user);
    }

    public function testAnyAnswerFromPayPalIsReportedTruthfully(): void
    {
        foreach (['PENDING' => 'still processing', 'lost' => 'does not renew automatically',
            'unreachable' => 'Please do not pay again'] as $mode => $words) {
            $user = $this->user()['userID'];
            $this->choosePayPal($user);
            $this->paypalDoes($mode);
            foreach ([1, 2] as $visit) { // and again on reload
                $body = $this->comeBack();
                $this->assertStringContainsString($words, $body, "{$mode}, visit {$visit}");
                $this->assertStringNotContainsString('Try Again', $body, $mode);
                $this->assertStringNotContainsString('Payment Failed', $body, $mode);
            }
            $this->assertTrue($this->moneyTaken($user));
        }

        // A payment still waiting at PayPal is not paid for twice
        $user = $this->user()['userID'];
        $this->choosePayPal($user);
        $this->paypalDoes('PENDING');
        $this->comeBack();
        $this->assertSame(1, $this->count_("tblPayments WHERE userID = {$user} AND status = 'processing'"));
        $this->assertStringStartsWith('/checkout?', (string) $this->choosePayPal($user)['location']);
        $this->assertSame(1, $this->count_("tblPayments WHERE userID = {$user}"));

        // and it is switched on by PayPal's message
        $this->paypalDoes('');
        $this->assertSame(200, $this->paypal('WH-W', 'PAYMENT.CAPTURE.COMPLETED', $this->captured($this->order($user))));
        $this->assertSame(1, $this->count_("tblSubscriptions WHERE userID = {$user} AND subscriptionStatus = 'active'"));
    }

    public function testARefusedPaymentCanBeTriedAgain(): void
    {
        foreach (['refuse', 'DECLINED'] as $mode) {
            $user = $this->user()['userID'];
            $this->choosePayPal($user);
            $this->paypalDoes($mode);
            $body = $this->comeBack();
            $this->assertStringContainsString('did not take your payment', $body, $mode);
            $this->assertStringContainsString('Try Again', $body, $mode);
            $this->assertSame(0, $this->count_("tblSubscriptions WHERE userID = {$user}"), $mode);
            $this->assertSame($mode === 'DECLINED' ? 'failed' : 'pending', $this->lastStatus($user), $mode);
            $this->paypalDoes('');
            $this->assertTrue($this->sentToPayPal($this->choosePayPal($user)), "{$mode}: cannot try again");
        }
    }

    public function testMoneyIsNotTakenWhenThePlanCouldNotBeSwitchedOn(): void
    {
        // A plan bought another way while the buyer was at PayPal
        foreach (['active', 'trial', 'past_due'] as $status) {
            $user = $this->user()['userID'];
            $this->choosePayPal($user);
            $this->subscription($user, "other-{$status}", 'stripe', $status);
            $body = $this->comeBack();
            $this->assertStringContainsString('No payment has been taken', $body, $status);
            $this->assertFalse($this->moneyTaken($user), $status);
            $this->assertStringStartsWith('/checkout?', (string) $this->choosePayPal($user)['location'], $status);
        }

        // Two orders of one person, open in two browsers
        $user = $this->user()['userID'];
        $this->choosePayPal($user);
        $this->choosePayPal($user, [], 'two');
        $this->assertStringContainsString('does not renew automatically', $this->comeBack('two'));
        $first = (string) $this->value("SELECT transactionID FROM tblPayments WHERE userID = ? ORDER BY paymentID LIMIT 1", [$user]);
        $this->assertStringContainsString('No payment has been taken', $this->comeBack());
        $this->assertEmpty(json_decode(file_get_contents(self::$web . "/{$first}"), true)['capture'] ?? null);

        // PayPal switched off meanwhile
        $user = $this->user()['userID'];
        $this->choosePayPal($user);
        $this->setting('payment.paypal.enabled', '0');
        $this->assertStringContainsString('No payment has been taken', $this->comeBack());
        $this->assertFalse($this->moneyTaken($user));
    }

    public function testTheCheckoutSaysWhyTheBuyerCameBack(): void
    {
        $user = $this->user()['userID'];
        $this->subscription($user, 'sub_shown');
        $location = (string) $this->choosePayPal($user)['location'];
        $this->assertStringContainsString('so PayPal cannot be used', $this->http('GET', $location)['body']);
        $this->assertStringNotContainsString('so PayPal cannot be used', $this->http('GET', $location)['body'], 'shown twice');
    }

    public function testTheCheckoutDoesNotPromiseATrialWithPayPal(): void
    {
        $this->setting('payment.paypal.enabled', '1');
        $tier = $this->otherTier();
        $this->sql('UPDATE tblSubscriptionTiers SET trialDays = 14 WHERE tierID = ?', [$tier]);
        $slug = $this->value('SELECT tierSlug FROM tblSubscriptionTiers WHERE tierID = ?', [$tier]);
        $this->login($this->user()['userID']);
        try {
            $this->setting('payment.stripe.enabled', '0');
            $body = $this->http('GET', "/checkout?tier={$slug}")['body'];
            $this->assertStringContainsString('No free trial applies with PayPal', $body);
            $this->assertStringContainsString('No free trial applies.', $body);
            $this->assertStringContainsString('It does not renew', $body);
            $this->assertStringNotContainsString('free trial starts today', $body);

            $this->setting('payment.stripe.enabled', '1');
            $body = $this->http('GET', "/checkout?tier={$slug}")['body'];
            $this->assertStringContainsString('Paying by Card / Link with automatic renewal on: your', $body);
        } finally {
            $this->setting('payment.stripe.enabled', '0');
            $this->sql('UPDATE tblSubscriptionTiers SET trialDays = 0 WHERE tierID = ?', [$tier]);
        }
    }

    public function testTheInvoiceIsForWhatWasPaidAndIsMarkedPaid(): void
    {
        $this->setting('payment.tax_enabled', '1');
        $this->setting('payment.tax_rate', '20.00');
        $this->setting('payment.invoice.vat_number', 'GB123456789');
        $this->setting('payment.price_listing', 'exclusive');
        $this->code(5);
        foreach ([[], ['discount_code' => 'ONCE']] as $more) {
            $user = $this->user()['userID'];
            $this->choosePayPal($user, $more);
            $this->comeBack();
            $payment = $this->sql('SELECT amount, taxAmount, netAmount, discountAmount FROM tblPayments WHERE userID = ?', [$user])[0];
            $invoice = $this->sql('SELECT subtotal, discountAmount, taxAmount, total, status FROM tblInvoices WHERE userID = ?', [$user])[0];
            $this->assertSame($payment['amount'], $invoice['total']);
            $this->assertSame($payment['taxAmount'], $invoice['taxAmount']);
            $this->assertEqualsWithDelta($payment['amount'] / 1.2, $payment['netAmount'], 0.011);
            // The invoice's line and discount are both before VAT
            $this->assertEqualsWithDelta($payment['netAmount'], $invoice['subtotal'] - $invoice['discountAmount'], 0.001);
            $this->assertSame('paid', $invoice['status']);
        }
    }

    public function testADiscountCodeIsCountedWhenTheMoneyIsTaken(): void
    {
        $this->code();
        $code = ['discount_code' => 'ONCE'];

        // Abandoned and refused payments use nothing up
        $first = $this->user()['userID'];
        $this->choosePayPal($first, $code);
        $this->assertSame(0, $this->uses(), 'used up by an order nobody paid');
        $this->paypalDoes('refuse');
        $this->comeBack();
        $this->assertSame(0, $this->uses(), 'used up by a refused payment');

        // Two buyers have an order each; only one may have the price
        $this->paypalDoes('');
        $second = $this->user()['userID'];
        $this->choosePayPal($second, $code, 'two');
        $this->assertStringContainsString('does not renew automatically', $this->comeBack('two'));
        $this->comeBack('two');
        $this->assertSame(1, $this->uses(), 'counted once however often the page is loaded');
        $this->assertStringContainsString('used up', $this->comeBack());
        $this->assertFalse($this->moneyTaken($first));
        $this->assertSame(1, $this->uses());

        // and a later buyer is told before being sent to PayPal
        $third = $this->user()['userID'];
        $this->assertStringStartsWith('/checkout?', (string) $this->choosePayPal($third, $code)['location']);
        $this->assertSame(0, $this->count_("tblPayments WHERE userID = {$third}"));
    }

    public function testAReloadWhileTheAnswerIsUnknownCountsTheCodeOnce(): void
    {
        $this->code(5);
        $this->choosePayPal($this->user()['userID'], ['discount_code' => 'ONCE']);
        $this->paypalDoes('unreachable');
        $this->comeBack();
        $this->comeBack();
        $this->assertSame(1, $this->uses());
    }

    public function testTheLastUseGoesToOneOfTwoBuyersAtOnce(): void
    {
        $this->code();
        $this->choosePayPal($user = $this->user()['userID'], ['discount_code' => 'ONCE']);
        // Another buyer takes the last use while this one's count is being made
        $this->db->begin_transaction();
        $this->sql("UPDATE tblDiscountCodes SET currentUses = 1 WHERE code = 'ONCE'");
        $curl = curl_init(self::$base . '/checkout/success?provider=paypal');
        curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_USERAGENT => 'page-test',
            CURLOPT_COOKIE => implode('; ', array_map(static fn ($k, $v) => "{$k}={$v}",
                array_keys($this->cookies['one']), $this->cookies['one']))]);
        $multi = curl_multi_init();
        curl_multi_add_handle($multi, $curl);
        $running = 1;
        for ($until = microtime(true) + 2; $running && microtime(true) < $until;) {
            curl_multi_exec($multi, $running);
            curl_multi_select($multi, 0.05);
        }
        $this->assertSame(1, $running, 'the count did not wait');
        $this->db->commit();
        while ($running) {
            curl_multi_exec($multi, $running);
            curl_multi_select($multi, 0.05);
        }
        $this->assertStringContainsString('used up', (string) curl_multi_getcontent($curl));
        $this->assertFalse($this->moneyTaken($user));
        $this->assertSame(1, $this->uses());
    }

    public function testWhatWasOrderedIsWhatIsSwitchedOn(): void
    {
        $user = $this->user()['userID'];
        $this->choosePayPal($user, ['cycle' => 'yearly']);
        $this->assertStringContainsString('one year', $this->comeBack());
        $plan = $this->sql('SELECT tierID, billingCycle, currentPeriodEnd, endDate FROM tblSubscriptions WHERE userID = ?', [$user])[0];
        $this->assertSame((int) $this->value('SELECT MAX(tierID) FROM tblSubscriptionTiers'), (int) $plan['tierID']);
        $this->assertNotSame(1, (int) $plan['tierID']);
        $this->assertSame('yearly', $plan['billingCycle']);
        $this->assertSame(date('Y-m-d', strtotime('+1 year')), substr((string) $plan['currentPeriodEnd'], 0, 10));
        $this->assertSame(substr((string) $plan['currentPeriodEnd'], 0, 10), substr((string) $plan['endDate'], 0, 10));
    }

    public function testACaptureThatDoesNotMatchTheOrderSwitchesNothingOn(): void
    {
        foreach (['amount', 'currency'] as $mode) {
            $user = $this->user()['userID'];
            $this->choosePayPal($user);
            $this->paypalDoes($mode);
            $this->assertStringContainsString('plan is not switched on', $this->comeBack(), $mode);
            $this->assertSame(0, $this->count_("tblSubscriptions WHERE userID = {$user}"), $mode);
        }
    }

    public function testAPurchaseReportedAgainSendsNothingMore(): void
    {
        // Other suites empty the templates
        $this->sql("INSERT IGNORE INTO tblEmailTemplates (templateKey, templateName, subject, bodyHTML, bodyText)
            VALUES ('payment_receipt', 'Payment Receipt', 'Receipt', '<p>Receipt</p>', 'Receipt')");
        $user = $this->user()['userID'];
        $this->choosePayPal($user);
        $this->comeBack();
        $invoices = $this->count_('tblInvoices');
        $mails = $this->mails($user);
        $this->assertSame(1, $invoices);
        $this->assertGreaterThan(0, $mails);

        $this->comeBack();
        $this->assertSame(200, $this->paypal('WH-AGAIN', 'PAYMENT.CAPTURE.COMPLETED', $this->captured($this->order($user))));
        $this->assertSame($invoices, $this->count_('tblInvoices'));
        $this->assertSame($mails, $this->mails($user));
        $this->assertOnePaidPlan($user);
    }

    public function testMoneyTakenWithNoPlanIsSaidToBeSo(): void
    {
        $user = $this->user()['userID'];
        $this->choosePayPal($user);
        $this->subscription($user, 'sub_first');
        $this->assertSame(200, $this->paypal('WH-NP', 'PAYMENT.CAPTURE.COMPLETED', $this->captured($this->order($user))));
        $this->assertSame(0, $this->processed('paypal'), 'marked done');
        $this->assertSame(1, $this->count_("tblPayments WHERE status = 'completed' AND subscriptionID IS NULL"));
        $body = $this->comeBack();
        $this->assertStringContainsString('plan is not switched on', $body);
        $this->assertStringNotContainsString('Your subscription is now active', $body);
    }

    public function testARefundedPurchaseSwitchesNothingOn(): void
    {
        $user = $this->user()['userID'];
        $this->choosePayPal($user);
        $capture = $this->captured($this->order($user));
        $this->sql("UPDATE tblPayments SET status = 'refunded'");
        $this->assertSame(200, $this->paypal('WH-RF', 'PAYMENT.CAPTURE.COMPLETED', $capture));
        $this->assertStringContainsString('has been refunded', $this->comeBack());
        $this->assertSame(0, $this->count_('tblSubscriptions'));
        $this->assertFalse($this->moneyTaken($user));
    }

    public function testAPurchaseWaitsForARefundBeingRecorded(): void
    {
        $user = $this->user()['userID'];
        $this->choosePayPal($user);
        $payment = (int) $this->value('SELECT paymentID FROM tblPayments WHERE userID = ?', [$user]);
        $body = (string) json_encode(['id' => 'WH-RW', 'event_type' => 'PAYMENT.CAPTURE.COMPLETED',
            'resource' => $this->captured($this->order($user))]);
        $status = $this->deliverWhileRowIsHeld("SELECT * FROM tblPayments WHERE paymentID = {$payment} FOR UPDATE", $body,
            fn () => $this->sql("UPDATE tblPayments SET status = 'refunded' WHERE paymentID = ?", [$payment]), 'paypal');
        $this->assertSame(200, $status);
        $this->assertSame(0, $this->count_('tblSubscriptions'));
    }

    public function testOneBuyersReturnsTakeTurns(): void
    {
        $user = $this->user()['userID'];
        $this->choosePayPal($user);
        $this->assertSame(1, (int) $this->value('SELECT GET_LOCK(?, 0)', ["signula_buy_{$user}"]));
        $curl = curl_init(self::$base . '/checkout/success?provider=paypal');
        curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_USERAGENT => 'page-test',
            CURLOPT_COOKIE => implode('; ', array_map(static fn ($k, $v) => "{$k}={$v}",
                array_keys($this->cookies['one']), $this->cookies['one']))]);
        $multi = curl_multi_init();
        curl_multi_add_handle($multi, $curl);
        $running = 1;
        try {
            for ($until = microtime(true) + 2; $running && microtime(true) < $until;) {
                curl_multi_exec($multi, $running);
                curl_multi_select($multi, 0.05);
            }
            $this->assertSame(1, $running, 'did not wait for the other return');
            $this->assertFalse($this->moneyTaken($user));
        } finally {
            $this->sql('SELECT RELEASE_LOCK(?)', ["signula_buy_{$user}"]);
        }
        while ($running) {
            curl_multi_exec($multi, $running);
            curl_multi_select($multi, 0.05);
        }
        $this->assertOnePaidPlan($user);
    }

    /** Make the buyer's earlier capture requests look an hour old */
    private function anHourLater(int $user): void
    {
        $this->sql("UPDATE tblPayments SET metadata = JSON_SET(metadata, '$.capture_asked', ?)
            WHERE userID = ? AND JSON_EXTRACT(metadata, '$.capture_asked') IS NOT NULL", [time() - 3600, $user]);
    }

    private function sentToPayPal(array $answer): bool
    {
        return $answer['location'] === 'https://example.com/approve';
    }

    private function lastStatus(int $user): string
    {
        return (string) $this->value('SELECT status FROM tblPayments WHERE userID = ? ORDER BY paymentID DESC LIMIT 1', [$user]);
    }

    public function testEitherNameOfTheBuyerLinkIsFollowed(): void
    {
        foreach (['', 'payer-action'] as $mode) {
            $this->paypalDoes($mode);
            $user = $this->user()['userID'];
            $this->assertTrue($this->sentToPayPal($this->choosePayPal($user)), $mode);
            $this->assertSame(1, $this->count_("tblPayments WHERE userID = {$user}"), $mode);
        }
    }

    public function testAnOrderNobodyReturnedFromStopsNothing(): void
    {
        $user = $this->user()['userID'];
        $this->choosePayPal($user);
        $this->assertTrue($this->sentToPayPal($this->choosePayPal($user)));
        $this->comeBack();
        $this->assertSame(1, $this->count_("tblSubscriptions WHERE userID = {$user}"));
    }

    public function testAnOrderWithNoKnownOutcomeStopsAnother(): void
    {
        $user = $this->user()['userID'];
        $this->choosePayPal($user);
        $this->paypalDoes('unreachable');
        $this->comeBack();

        $answer = $this->choosePayPal($user);
        $this->assertStringStartsWith('/checkout?', (string) $answer['location'], 'sent to pay twice');
        $this->assertStringContainsString('has not been settled', $this->http('GET', $answer['location'])['body']);
        $this->assertSame(1, $this->count_("tblPayments WHERE userID = {$user}"));

        // Once PayPal answers, the earlier payment is recorded and its plan switched on
        $this->paypalDoes('');
        $this->assertStringStartsWith('/checkout?', (string) $this->choosePayPal($user)['location']);
        $this->assertOnePaidPlan($user);
    }

    public function testAnOrderOpenElsewhereIsNotCapturedWhileAnotherIsUnknown(): void
    {
        $user = $this->user()['userID'];
        $this->choosePayPal($user);
        $this->choosePayPal($user, [], 'two');
        $second = $this->order($user);
        $this->paypalDoes('dropped');
        $this->comeBack();

        // PayPal answers again, but the first capture was asked for moments ago
        $this->paypalDoes('');
        $this->assertStringContainsString('has not been settled', $this->comeBack('two'));
        $this->assertFalse($this->moneyTaken($user));
        $this->assertSame($second, $this->order($user));

        $this->anHourLater($user);
        $this->comeBack('two');
        $this->assertTrue($this->moneyTaken($user));
    }

    public function testAnOrderPayPalShowsUntakenIsGivenUpAfterAWhile(): void
    {
        foreach (['', 'gone'] as $lookup) {
            $this->sql('DELETE FROM tblDiscountCodes');
            $this->code();
            $user = $this->user()['userID'];
            $this->choosePayPal($user, ['discount_code' => 'ONCE']);
            $first = $this->order($user);
            $this->paypalDoes('dropped');
            $this->assertStringContainsString('Please do not pay again', $this->comeBack());
            $this->assertSame(1, $this->uses());

            $this->paypalDoes($lookup);
            $code = ['discount_code' => 'ONCE'];
            $this->assertStringStartsWith('/checkout?', (string) $this->choosePayPal($user, $code, 'two')['location'], 'too soon');

            $this->anHourLater($user);
            $this->assertTrue($this->sentToPayPal($this->choosePayPal($user, $code, 'two')), "{$lookup}: code refused");
            $this->assertSame(0, $this->uses(), 'the code stayed used up');
            $this->assertSame(1, $this->count_("tblPayments WHERE userID = {$user} AND status = 'failed'"));

            // The order given up is never captured, even once the way is clear
            $this->paypalDoes('');
            $this->assertStringContainsString('no longer in use', $this->comeBack());
            $this->assertEmpty(json_decode(file_get_contents(self::$web . "/{$first}"), true)['capture'] ?? null);
        }
    }

    public function testAnOrderStaysOpenWhilePayPalCannotBeRead(): void
    {
        $user = $this->user()['userID'];
        $this->choosePayPal($user);
        $this->paypalDoes('dropped-unreachable');
        $this->comeBack();
        $this->anHourLater($user);
        $this->assertStringStartsWith('/checkout?', (string) $this->choosePayPal($user)['location']);
        $this->assertSame('pending', $this->lastStatus($user));
    }

    public function testNothingIsSaidToBeUntakenWithoutPayPalsWord(): void
    {
        // The money was taken and the answer lost; a plan then came another way
        $user = $this->user()['userID'];
        $this->choosePayPal($user);
        $this->paypalDoes('unreachable');
        $this->comeBack();
        $this->anHourLater($user);
        $this->subscription($user, 'sub_after');

        $body = $this->comeBack();
        $this->assertStringNotContainsString('No payment has been taken', $body, 'PayPal silent');
        $this->assertStringContainsString('Please do not pay again', $body);

        $this->paypalDoes('');
        $body = $this->comeBack();
        $this->assertStringNotContainsString('No payment has been taken', $body, 'PayPal took it');
        $this->assertStringContainsString('plan is not switched on', $body);

        // Never asked to capture, and PayPal cannot be read
        $user = $this->user()['userID'];
        $this->choosePayPal($user);
        $this->subscription($user, 'sub_before');
        $this->paypalDoes('unreachable');
        $this->assertStringNotContainsString('No payment has been taken', $this->comeBack());
    }

    public function testAStoppedPurchaseGivesTheCodeBack(): void
    {
        $this->code();
        $user = $this->user()['userID'];
        $this->choosePayPal($user, ['discount_code' => 'ONCE']);
        $this->paypalDoes('dropped');
        $this->comeBack();
        $this->subscription($user, 'sub_meanwhile');
        $this->paypalDoes('');

        // Too soon to say
        $this->assertStringNotContainsString('No payment has been taken', $this->comeBack());
        $this->assertSame(1, $this->uses());

        $this->anHourLater($user);
        $this->assertStringContainsString('No payment has been taken', $this->comeBack());
        $this->assertSame(0, $this->uses());
        $this->assertFalse($this->moneyTaken($user));
    }

    public function testAPaymentUnderReviewThatPayPalRefuses(): void
    {
        $this->code();
        $user = $this->user()['userID'];
        $this->choosePayPal($user, ['discount_code' => 'ONCE']);
        $this->paypalDoes('PENDING');
        $this->comeBack();
        $this->assertSame(1, $this->uses());

        $this->paypalDoes('');
        $this->assertSame(200, $this->paypal('WH-DEN', 'PAYMENT.CAPTURE.DENIED', ['id' => 'CAP-' . $this->order($user)]));
        $this->assertSame('failed', $this->lastStatus($user));
        $this->assertSame(0, $this->uses(), 'the code stayed used up');
        $this->assertTrue($this->sentToPayPal($this->choosePayPal($user)));
    }

    public function testARefusalThatArrivedTooEarlyIsFoundAtTheNextCheckout(): void
    {
        $this->code();
        $user = $this->user()['userID'];
        $this->choosePayPal($user, ['discount_code' => 'ONCE']);
        $order = $this->order($user);
        $this->paypalDoes('PENDING');
        $this->comeBack();
        // PayPal has since refused it, and no message about that is coming
        $file = self::$web . "/{$order}";
        file_put_contents($file, json_encode(['capture' => 'DECLINED'] + json_decode(file_get_contents($file), true)));
        $this->paypalDoes('');

        $this->assertTrue($this->sentToPayPal($this->choosePayPal($user)));
        $this->assertSame(1, $this->count_("tblPayments WHERE userID = {$user} AND status = 'failed'"));
        $this->assertSame(0, $this->uses());
    }

    public function testALatePendingAnswerDoesNotReopenAFinishedPayment(): void
    {
        $user = $this->user()['userID'];
        $this->choosePayPal($user);
        $this->paypalDoes('overtaken');
        $this->comeBack();
        $this->assertSame('completed', $this->lastStatus($user));
    }

    public function testAPlanSinceEndedIsNotCalledActive(): void
    {
        $user = $this->user()['userID'];
        $this->choosePayPal($user);
        $this->comeBack();
        $this->sql("UPDATE tblSubscriptions SET subscriptionStatus = 'cancelled' WHERE userID = ?", [$user]);
        $body = $this->comeBack();
        $this->assertStringContainsString('no longer active', $body);
        $this->assertStringNotContainsString('Your subscription is now active', $body);
    }

    public function testACodeThatTakesNothingOffIsSaidToDoSo(): void
    {
        $this->insertRecord('tblDiscountCodes', ['code' => 'TRIAL', 'discountType' => 'free_trial_days',
            'discountValue' => '14.00', 'validFrom' => '2020-01-01 00:00:00']);
        $user = $this->user()['userID'];
        $answer = $this->choosePayPal($user, ['discount_code' => 'TRIAL']);
        $this->assertStringStartsWith('/checkout?', (string) $answer['location'], 'charged the full price without a word');
        $this->assertStringContainsString('does not reduce the price', $this->http('GET', $answer['location'])['body']);
    }

    public function testAPlanRemovedMeanwhileIsNotPaidFor(): void
    {
        $user = $this->user()['userID'];
        $this->choosePayPal($user);
        $this->sql("DELETE FROM tblSubscriptionTiers WHERE tierID =
            (SELECT JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.tier_id')) FROM tblPayments WHERE userID = ?)", [$user]);
        $this->assertStringContainsString('no longer offered', $this->comeBack());
        $this->assertFalse($this->moneyTaken($user));
    }

    public function testOnlyTheBuyersOwnOrderIsFinished(): void
    {
        $buyer = $this->user()['userID'];
        $this->choosePayPal($buyer);
        // Someone else signs in on the same browser, order number and all
        $this->login($this->user()['userID']);
        $this->assertNotEmpty($this->session()['paypal_order_id'] ?? null);
        $this->comeBack();
        $this->assertFalse($this->moneyTaken($buyer));
        $this->assertSame('pending', $this->lastStatus($buyer));
    }

    /** A buyer whose capture was asked for and whose outcome is not known; $mode says why */
    private function unknownPayment(string $mode = 'unreachable', array $more = []): int
    {
        $user = $this->user()['userID'];
        $this->paypalDoes('');
        $this->choosePayPal($user, $more);
        $this->paypalDoes($mode);
        $this->comeBack();
        return $user;
    }

    /** Change what PayPal holds about the buyer's last order */
    private function atPayPal(int $user, array $changes): void
    {
        $file = self::$web . '/' . $this->order($user);
        file_put_contents($file, json_encode($changes + json_decode(file_get_contents($file), true)));
    }

    private function row(int $user): array
    {
        return $this->sql('SELECT * FROM tblPayments WHERE userID = ? ORDER BY paymentID DESC LIMIT 1', [$user])[0];
    }

    private function checkoutPage(string $query = ''): string
    {
        $slug = $this->value('SELECT tierSlug FROM tblSubscriptionTiers WHERE tierID = ?', [$this->otherTier()]);
        return $this->http('GET', "/checkout?tier={$slug}{$query}")['body'];
    }

    public function testTheCheckoutPageShowsTheCodeOfAGivenUpOrder(): void
    {
        $this->code();
        $user = $this->unknownPayment('dropped', ['discount_code' => 'ONCE']);
        $this->paypalDoes('');
        $this->anHourLater($user);
        $this->assertStringContainsString('off with ONCE', $this->checkoutPage('&discount=ONCE'));
    }

    public function testTheCaptureIsOnRecordBeforePayPalIsAsked(): void
    {
        $user = $this->unknownPayment('');
        $this->assertTrue(json_decode(file_get_contents(self::$web . '/' . $this->order($user)), true)['marked']);
    }

    public function testSettlingEarlierOrdersWaitsForTheBuyersOtherRequest(): void
    {
        $user = $this->unknownPayment('dropped');
        $this->paypalDoes('');
        $this->anHourLater($user);
        $this->assertSame(1, (int) $this->value('SELECT GET_LOCK(?, 0)', ["signula_buy_{$user}"]));
        $slug = $this->value('SELECT tierSlug FROM tblSubscriptionTiers WHERE tierID = ?', [$this->otherTier()]);
        $curl = curl_init(self::$base . "/checkout?tier={$slug}");
        curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_USERAGENT => 'page-test',
            CURLOPT_COOKIE => implode('; ', array_map(static fn ($k, $v) => "{$k}={$v}",
                array_keys($this->cookies['one']), $this->cookies['one']))]);
        $multi = curl_multi_init();
        curl_multi_add_handle($multi, $curl);
        $running = 1;
        try {
            for ($until = microtime(true) + 2; $running && microtime(true) < $until;) {
                curl_multi_exec($multi, $running);
                curl_multi_select($multi, 0.05);
            }
            $this->assertSame(1, $running, 'did not wait for the other request');
            $this->assertSame('pending', $this->lastStatus($user));
        } finally {
            $this->sql('SELECT RELEASE_LOCK(?)', ["signula_buy_{$user}"]);
        }
        while ($running) {
            curl_multi_exec($multi, $running);
            curl_multi_select($multi, 0.05);
        }
        $this->assertSame('failed', $this->lastStatus($user));
    }

    public function testAnOrderRecordedWhilePayPalWasAskedIsNotGivenUp(): void
    {
        $this->code(5);
        $user = $this->unknownPayment('dropped', ['discount_code' => 'ONCE']);
        $this->anHourLater($user);
        $this->paypalDoes('overtaken-lookup');
        $this->checkoutPage();
        $this->assertSame('completed', $this->lastStatus($user));
        $this->assertSame(1, $this->uses(), 'the code of a paid order was given back');
    }

    public function testAnOrderIsNotGivenUpWithinTheQuarterHour(): void
    {
        $user = $this->unknownPayment('dropped');
        $this->paypalDoes('');
        $this->sql("UPDATE tblPayments SET metadata = JSON_SET(metadata, '$.capture_asked', ?) WHERE userID = ?",
            [time() - 600, $user]);
        $this->assertStringStartsWith('/checkout?', (string) $this->choosePayPal($user)['location']);
        $this->assertSame('pending', $this->lastStatus($user));
    }

    public function testOnlyAnAnswerThatShowsNothingTakenGivesAnOrderUp(): void
    {
        foreach (['status:CREATED' => true, 'status:PAYER_ACTION_REQUIRED' => true, 'status:VOIDED' => true,
            'status:COMPLETED' => false, '404-other' => false] as $lookup => $givenUp) {
            $user = $this->unknownPayment('dropped');
            $this->anHourLater($user);
            $this->paypalDoes($lookup);
            $this->assertSame($givenUp, $this->sentToPayPal($this->choosePayPal($user)), $lookup);
        }
        // the same for an order whose row an earlier refusal had already marked
        $user = $this->unknownPayment('dropped');
        $this->sql("UPDATE tblPayments SET status = 'failed' WHERE userID = ?", [$user]);
        $this->paypalDoes('');
        $this->assertFalse($this->sentToPayPal($this->choosePayPal($user)));
        $this->anHourLater($user);
        $this->assertTrue($this->sentToPayPal($this->choosePayPal($user)));
    }

    public function testAnOrderPayPalNoLongerHasIsReportedAsNotTaken(): void
    {
        $user = $this->user()['userID'];
        $this->choosePayPal($user);
        $this->paypalDoes('expired');
        $this->assertStringContainsString('did not take your payment', $this->comeBack());
        $this->paypalDoes('');
        $this->assertTrue($this->sentToPayPal($this->choosePayPal($user)));
    }

    public function testALostAnswerAfterARefusalStopsAnotherPayment(): void
    {
        $user = $this->unknownPayment('DECLINED');
        $this->assertSame('failed', $this->lastStatus($user));
        $this->paypalDoes('again');
        $this->comeBack();
        $this->assertSame('failed', $this->lastStatus($user));
        $this->paypalDoes('unreachable');
        $this->assertStringStartsWith('/checkout?', (string) $this->choosePayPal($user)['location'], 'sent to pay twice');

        $this->paypalDoes('');
        $this->assertStringStartsWith('/checkout?', (string) $this->choosePayPal($user)['location']);
        $this->assertOnePaidPlan($user);
    }

    public function testAPaymentRefundedBeforeItWasRecordedNoLongerStopsAnother(): void
    {
        $user = $this->unknownPayment();
        $this->atPayPal($user, ['capture' => 'REFUNDED']);
        $this->paypalDoes('');
        $this->assertStringContainsString('has been refunded', $this->comeBack());
        $row = $this->row($user);
        $this->assertSame('refunded', $row['status']);
        $this->assertSame($row['amount'], $row['refundAmount']);
        $this->assertSame(0, $this->count_("tblSubscriptions WHERE userID = {$user}"));
        $this->assertTrue($this->sentToPayPal($this->choosePayPal($user)));
    }

    public function testARefundMessageForAnUnrecordedPaymentIsRecorded(): void
    {
        foreach (['REFUNDED' => 'refunded', 'PARTIALLY_REFUNDED' => 'partially_refunded'] as $capture => $status) {
            $user = $this->unknownPayment();
            $value = $capture === 'REFUNDED' ? $this->row($user)['amount'] : '1.00';
            $this->atPayPal($user, ['capture' => $capture]
                + ($capture === 'REFUNDED' ? [] : ['refunds' => [['id' => 'R-part', 'status' => 'COMPLETED', 'amount' => ['value' => $value]]]]));
            $this->paypalDoes('');
            $message = ['id' => 'R-part', 'amount' => ['value' => $value, 'currency_code' => 'GBP'],
                'links' => [['rel' => 'up', 'href' => 'https://example.com/v2/payments/captures/CAP-' . $this->order($user)]]];
            $this->assertSame(200, $this->paypal("WH-{$capture}", 'PAYMENT.CAPTURE.REFUNDED', $message), $capture);
            $row = $this->row($user);
            $this->assertSame($status, $row['status']);
            $this->assertSame((float) $value, (float) $row['refundAmount'], $capture);
            $this->assertSame($capture === 'REFUNDED' ? 0 : 1, $this->count_("tblSubscriptions WHERE userID = {$user}"), $capture);
        }
    }

    public function testAPartRefundFoundAtTheCheckoutIsRecorded(): void
    {
        $user = $this->unknownPayment();
        $this->atPayPal($user, ['capture' => 'PARTIALLY_REFUNDED',
            'refunds' => [['id' => 'R-seen', 'status' => 'COMPLETED', 'amount' => ['value' => '2.00']]]]);
        $this->paypalDoes('');
        $this->checkoutPage();
        $row = $this->row($user);
        $this->assertSame('partially_refunded', $row['status']);
        $this->assertSame(2.0, (float) $row['refundAmount']);
        $this->assertSame(1, $this->count_("tblSubscriptions WHERE userID = {$user} AND subscriptionStatus = 'active'"));
    }

    public function testAPaidPlanThatHasRunOutCanBeBoughtAgain(): void
    {
        $user = $this->unknownPayment('');
        // cancelled or not renewing, but not over yet: still the buyer's plan
        $this->sql('UPDATE tblSubscriptions SET currentPeriodEnd = CURDATE() WHERE userID = ?', [$user]);
        $this->assertStringContainsString('Your subscription is now active', $this->comeBack());
        $this->assertFalse($this->sentToPayPal($this->choosePayPal($user)));

        $this->sql('UPDATE tblSubscriptions SET currentPeriodEnd = CURDATE() - INTERVAL 1 DAY WHERE userID = ?', [$user]);
        $body = $this->comeBack();
        $this->assertStringContainsString('no longer active', $body);
        $this->assertStringNotContainsString('Your subscription is now active', $body);

        $this->assertTrue($this->sentToPayPal($this->choosePayPal($user)));
        $this->assertStringContainsString('Your subscription is now active', $this->comeBack());
        $this->assertSame(1, $this->count_("tblSubscriptions WHERE userID = {$user} AND subscriptionStatus = 'active'"));
        $this->assertSame(1, $this->count_("tblSubscriptions WHERE userID = {$user} AND subscriptionStatus = 'expired'"));

        // one that renews is left alone whatever its dates say
        $this->sql("UPDATE tblSubscriptions SET autoRenew = 1, currentPeriodEnd = CURDATE() - INTERVAL 1 DAY
            WHERE userID = ? AND subscriptionStatus = 'active'", [$user]);
        $this->assertFalse($this->sentToPayPal($this->choosePayPal($user)));
    }

    public static function vatChoices(): array
    {
        // settings; then the price and VAT for one payment of a 9.99 plan: plain, half price, and by cryptocurrency (5% off)
        return [
            'no VAT' => [['payment.tax_enabled' => '0'], ['9.99', '0.00'], ['4.99', '0.00'], ['9.49', '0.00']],
            'VAT included' => [['payment.tax_enabled' => '1'], ['9.99', '1.67'], ['4.99', '0.83'], ['9.49', '1.58']],
            'VAT added' => [['payment.tax_enabled' => '1', 'payment.price_listing' => 'exclusive'],
                ['11.99', '2.00'], ['5.99', '1.00'], ['11.39', '1.90']],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('vatChoices')]
    public function testPayPalAndCryptocurrencyAreSentThePriceTheCheckoutShows(array $settings, array $plain, array $half, array $crypto): void
    {
        foreach ($settings + ['payment.tax_rate' => '20.00', 'payment.price_listing' => 'inclusive',
            'payment.invoice.vat_number' => 'GB123456789', 'payment.paypal.enabled' => '1', 'payment.crypto.enabled' => '1',
            'payment.crypto.discount_percent' => '5',
            // Cryptocurrency is real money, so real payments must be allowed
            'billing.test_mode_guard' => '0'] as $key => $value) {
            $this->setting($key, $value);
        }
        $this->secret('payment.crypto.api_key', 'key_test_only');
        $this->code(100);
        $tier = $this->otherTier();
        $this->sql('UPDATE tblSubscriptionTiers SET monthlyPrice = 9.99, trialDays = 0 WHERE tierID = ?', [$tier]);
        $slug = $this->value('SELECT tierSlug FROM tblSubscriptionTiers WHERE tierID = ?', [$tier]);

        foreach (['' => $plain, 'ONCE' => $half] as $code => [$price, $vat]) {
            $user = $this->user()['userID'];
            $this->login($user);
            $page = html_entity_decode($this->http('GET', "/checkout?tier={$slug}&discount={$code}")['body'], ENT_QUOTES);
            $this->assertStringContainsString("Pay £{$price} once</button>", $page, 'the PayPal button');
            $this->post('/checkout/process', ['tier' => $slug, 'cycle' => 'monthly', 'discount_code' => $code,
                'pay' => $this->payValue($slug, 'paypal', false, $code)]);
            $this->assertSame($price, json_decode(file_get_contents(self::$web . '/' . $this->order($user)), true)['amount']['value']);
            $payment = $this->sql('SELECT amount, taxAmount FROM tblPayments WHERE userID = ?', [$user])[0];
            $this->assertSame([$price, $vat], [$payment['amount'], $payment['taxAmount']]);
            $this->assertSame([$price, $vat], array_values($this->sql(
                'SELECT price, taxAmount FROM tblRenewalChoices WHERE userID = ?', [$user])[0]));
        }

        $user = $this->user()['userID'];
        $this->login($user);
        @unlink(self::$web . '/crypto_sent');
        $page = html_entity_decode($this->http('GET', "/checkout?tier={$slug}")['body'], ENT_QUOTES);
        $this->assertStringContainsString("Pay with Crypto — £{$crypto[0]}", $page);
        preg_match('/name="pay" value="(coinbase:[0-9a-f]+)"/', $page, $button);
        $this->post('/checkout/process', ['tier' => $slug, 'cycle' => 'monthly', 'pay' => $button[1] ?? '']);
        $sent = json_decode((string) @file_get_contents(self::$web . '/crypto_sent'), true);
        $this->assertSame($crypto[0], $sent['local_price']['amount'] ?? null, 'the discount is taken off once');
        $payment = $this->sql('SELECT amount, taxAmount FROM tblPayments WHERE userID = ?', [$user])[0];
        $this->assertSame($crypto, [$payment['amount'], $payment['taxAmount']]);
    }

    private function chooseCard(int $user): array
    {
        $this->setting('payment.stripe.enabled', '1');
        $this->secret('payment.stripe.secret_key', 'sk_test_only');
        $this->login($user);
        $slug = $this->value('SELECT tierSlug FROM tblSubscriptionTiers WHERE tierID = ?', [$this->otherTier()]);
        return $this->post('/checkout/process', ['tier' => $slug, 'cycle' => 'monthly', 'auto_renew' => '1',
            'pay' => $this->payValue($slug, 'stripe', true)]);
    }

    public function testACardAgreementIsRecordedAndOnlyAsShown(): void
    {
        $this->setting('payment.tax_enabled', '1');
        $this->setting('payment.tax_rate', '20.00');
        $user = $this->user()['userID'];
        $this->assertStringStartsWith('https://example.com/card', $this->chooseCard($user)['location']);
        $choice = $this->sql('SELECT * FROM tblRenewalChoices WHERE userID = ?', [$user])[0];
        $this->assertSame([1, '10.00', '0.00', 'stripe'],
            [(int) $choice['autoRenew'], $choice['price'], $choice['taxAmount'], $choice['provider']]);
        $this->assertStringStartsWith('Start your 14-day free trial, then pay £10.00 every month', $choice['wording']);
        $this->assertStringContainsString('No VAT is added', $choice['wording']);

        $slug = $this->value('SELECT tierSlug FROM tblSubscriptionTiers WHERE tierID = ?', [$this->otherTier()]);
        $body = $this->http('GET', "/checkout?tier={$slug}")['body'];
        $this->assertStringContainsString('value="' . $this->payValue($slug, 'stripe', true) . '"', $body);
        $this->assertStringContainsString('value="' . $this->payValue($slug, 'stripe', false) . '"', $body);
        $pay = $this->payValue($slug, 'stripe', true);
        $send = fn (array $more): array => $this->post('/checkout/process',
            $more + ['tier' => $slug, 'cycle' => 'monthly', 'pay' => $pay]);
        @unlink(self::$web . '/stripe_sent');
        // The button for renewing does not agree to one payment
        $this->assertStringContainsString('renew=0', (string) $send([])['location'], 'box unticked');
        $this->code();
        $this->assertStringStartsWith('/checkout?', (string) $send(['auto_renew' => '1', 'discount_code' => 'ONCE'])['location']);
        $this->assertStringStartsWith('/checkout?', (string) $this->post('/checkout/process',
            ['tier' => $slug, 'cycle' => 'monthly', 'auto_renew' => '1', 'pay' => 'stripe:wrong'])['location']);
        $this->assertFileDoesNotExist(self::$web . '/stripe_sent');
    }

    public function testTheOrderSummaryShowsOnlyWhatEachWayOfPayingCharges(): void
    {
        $this->setting('payment.tax_enabled', '1');
        $this->setting('payment.tax_rate', '20.00');
        $this->setting('payment.invoice.vat_number', 'GB123456789');
        $this->setting('payment.price_listing', 'exclusive');
        $this->setting('payment.stripe.enabled', '1');
        $this->setting('payment.paypal.enabled', '0');
        $this->insertRecord('tblDiscountCodes', ['code' => 'PPONLY', 'discountType' => 'percentage', 'discountValue' => '50',
            'applicablePaymentMethods' => '["paypal"]', 'isActive' => 1, 'validFrom' => '2020-01-01 00:00:00']);
        $slug = $this->value('SELECT tierSlug FROM tblSubscriptionTiers WHERE tierID = ?', [$this->otherTier()]);
        $this->login($this->user()['userID']);
        $content = function (string $query) use ($slug): string {
            $body = $this->http('GET', "/checkout?tier={$slug}{$query}")['body'];
            $from = strpos($body, '<section class="checkout-content');
            return html_entity_decode(substr($body, $from, strpos($body, '</section>', $from) - $from), ENT_QUOTES);
        };
        $amounts = static function (string $html): array {
            preg_match_all('/£[\d,]+\.\d\d/u', $html, $found);
            $found = array_values(array_unique($found[0]));
            sort($found);
            return $found;
        };
        try {
            foreach (['', '&discount=PPONLY'] as $query) {
                $page = $content($query);
                // By card: the whole price, with the VAT in it, and nothing else
                $this->assertSame(['£12.00', '£2.00'], $amounts($page), $query);
                $this->assertSame($query !== '', str_contains($page, 'Remove the code'), $query);
            }

            $this->setting('payment.paypal.enabled', '1');
            $page = $content('&discount=PPONLY');
            $summary = preg_replace('/\s+/', ' ', strip_tags(substr($page, strpos($page, 'id="orderTotals"'))));
            $this->assertMatchesRegularExpression('/By card includes £2\.00 VAT \(20%\) £12\.00/u', $summary);
            $this->assertMatchesRegularExpression('/With PayPal, renewing includes £2\.00 VAT \(20%\) £12\.00/u', $summary);
            $this->assertMatchesRegularExpression('/With PayPal, once includes £1\.00 VAT \(20%\), after £6\.00 off with PPONLY £6\.00/u', $summary);
        } finally {
            $this->setting('payment.stripe.enabled', '0');
        }
    }

    public function testNoCardPaymentIsTakenWhileAPayPalOneIsUnknown(): void
    {
        // an abandoned PayPal checkout does not stand in the way
        $user = $this->user()['userID'];
        $this->choosePayPal($user);
        $this->assertSame('https://example.com/card', $this->chooseCard($user)['location']);

        $user = $this->unknownPayment();
        $answer = $this->chooseCard($user);
        $this->assertStringStartsWith('/checkout?', (string) $answer['location'], 'sent to pay twice');
        $this->assertStringContainsString('has not been settled', $this->http('GET', $answer['location'])['body']);

        // once PayPal shows nothing was taken, long enough after, card works again
        $user = $this->unknownPayment('dropped');
        $this->paypalDoes('');
        $this->assertStringStartsWith('/checkout?', (string) $this->chooseCard($user)['location']);
        $this->anHourLater($user);
        $this->assertSame('https://example.com/card', $this->chooseCard($user)['location']);
    }

    public function testAPaymentFoundTakenWithNoPlanIsSaidBeforeAnyOtherIsTaken(): void
    {
        $noPlan = function (): int {
            $user = $this->unknownPayment();
            $this->sql("UPDATE tblPayments SET metadata = JSON_SET(metadata, '$.tier_id', 999999) WHERE userID = ?", [$user]);
            $this->paypalDoes('');
            return $user;
        };
        $words = 'plan is not switched on';

        foreach (['choosePayPal', 'chooseCard'] as $way) {
            $user = $noPlan();
            $answer = $this->$way($user);
            $this->assertStringStartsWith('/checkout?', (string) $answer['location'], $way);
            $this->assertStringContainsString($words, $this->http('GET', $answer['location'])['body'], $way);
            $this->assertSame(1, $this->count_("tblPayments WHERE userID = {$user}"), $way);
        }

        $noPlan();
        $this->assertStringContainsString($words, $this->checkoutPage());

        // and when it is found on returning with another order
        $user = $this->user()['userID'];
        $this->choosePayPal($user);
        $this->choosePayPal($user, [], 'two');
        $second = $this->order($user);
        $first = (string) $this->value('SELECT transactionID FROM tblPayments WHERE userID = ? ORDER BY paymentID LIMIT 1', [$user]);
        $this->paypalDoes('unreachable');
        $this->comeBack();
        $this->sql("UPDATE tblPayments SET metadata = JSON_SET(metadata, '$.tier_id', 999999) WHERE transactionID = ?", [$first]);
        $this->paypalDoes('');
        $this->assertStringContainsString($words, $this->comeBack('two'));
        $this->comeBack('two');
        $this->assertEmpty(json_decode(file_get_contents(self::$web . "/{$second}"), true)['capture'] ?? null);
    }

    public function testCryptocurrencyIsNeitherOfferedNorAcceptedWhileSwitchedOff(): void
    {
        $this->setting('payment.crypto.enabled', '0');
        $this->secret('payment.crypto.api_key', 'key_test_only');
        $user = $this->user()['userID'];
        $this->login($user);
        $slug = $this->value('SELECT tierSlug FROM tblSubscriptionTiers WHERE tierID = ?', [$this->otherTier()]);

        foreach (['/pricing', "/checkout?tier={$slug}"] as $page) {
            $body = $this->http('GET', $page)['body'];
            $this->assertStringContainsString($page === '/pricing' ? 'Accepted Payment Methods' : 'Payment Method', $body);
            foreach (['cryptocurrency (', 'Pay with Crypto', 'fa-bitcoin me-1'] as $offer) {
                $this->assertStringNotContainsString($offer, $body, "{$page}: {$offer}");
            }
        }

        $answer = $this->post('/checkout/process', ['pay' => 'coinbase', 'tier' => $slug, 'cycle' => 'monthly']);
        $this->assertStringStartsWith('/checkout?', (string) $answer['location'], 'accepted');
        $this->assertSame(0, $this->count_("tblPayments WHERE userID = {$user}"));
        $this->assertStringContainsString('Cryptocurrency payments are not currently available', (string) $this->value(
            "SELECT description FROM tblActivityLog WHERE userID = ? ORDER BY logID DESC LIMIT 1", [$user]));

        // A charge made earlier is still recorded when Coinbase reports it
        $payment = $this->payment($user, 'charge_earlier', 'coinbase');
        $this->assertSame(200, $this->coinbase('evt_earlier', 'charge:confirmed', 'charge_earlier'));
        $this->assertSame('completed', $this->paymentStatus($payment));

        // and it is offered again only if someone switches it on
        $this->setting('payment.crypto.enabled', '1');
        $this->assertStringContainsString('Pay with Crypto', $this->http('GET', "/checkout?tier={$slug}")['body']);
        $this->assertStringContainsString('cryptocurrency (', $this->http('GET', '/pricing')['body']);
    }

    public function testTheUpdateThatSwitchesCryptocurrencyOffRunsOnce(): void
    {
        $update = function (): void {
            $this->db->multi_query((string) file_get_contents(PROJECT_ROOT . '/_database/migrations/076_crypto_off.sql'));
            do {
                if ($result = $this->db->store_result()) {
                    $result->free();
                }
            } while ($this->db->more_results() && $this->db->next_result());
        };
        $enabled = fn (): string => (string) $this->value("SELECT settingValue FROM tblSettings WHERE settingKey = 'payment.crypto.enabled'");

        $this->sql("DELETE FROM tblSettings WHERE settingKey = 'payment.crypto.off_applied'");
        $this->setting('payment.crypto.enabled', '1');
        $update();
        $this->assertSame('0', $enabled());
        $this->setting('payment.crypto.enabled', '1');
        $update();
        $this->assertSame('1', $enabled(), 'switched off again');
    }

    public function testAnEarlierPaymentFoundTakenStopsThatRequest(): void
    {
        $words = 'has gone through';

        foreach (['choosePayPal', 'chooseCard'] as $way) {
            $user = $this->unknownPayment();
            $this->paypalDoes('');
            $answer = $this->$way($user);
            $this->assertStringStartsWith('/checkout?', (string) $answer['location'], "{$way}: a second payment was started");
            $this->assertStringContainsString($words, $this->http('GET', $answer['location'])['body'], $way);
            $this->assertOnePlanFor($user);
        }

        // the checkout page says so, and offers nothing to pay with
        $user = $this->unknownPayment();
        $this->paypalDoes('');
        $this->setting('payment.stripe.enabled', '1');
        $body = $this->checkoutPage();
        $this->assertStringContainsString($words, $body);
        $this->assertStringNotContainsString('action="/checkout/process"', $body);
        $this->assertOnePlanFor($user);

        // and on returning with another order, which is not then captured
        $user = $this->user()['userID'];
        $this->choosePayPal($user);
        $this->choosePayPal($user, [], 'two');
        $second = $this->order($user);
        $this->paypalDoes('unreachable');
        $this->comeBack();
        $this->paypalDoes('');
        $this->assertStringContainsString($words, $this->comeBack('two'));
        $this->comeBack('two');
        $this->assertEmpty(json_decode(file_get_contents(self::$web . "/{$second}"), true)['capture'] ?? null);
    }

    private function assertOnePlanFor(int $user): void
    {
        $this->assertSame(1, $this->count_("tblSubscriptions WHERE userID = {$user} AND subscriptionStatus = 'active'"));
        $this->assertSame(1, $this->count_("tblPayments WHERE userID = {$user}"));
    }

    public function testBuyingLeavesAPlanThatStillRunsAlone(): void
    {
        // ending but with days left, and one past its date that renews and is
        // still within the seven days
        foreach ([[0, 20], [1, -5]] as [$renews, $days]) {
            $user = $this->user()['userID'];
            $this->choosePayPal($user);
            $plan = $this->subscription($user, "running-{$renews}");
            $this->sql('UPDATE tblSubscriptions SET autoRenew = ?, currentPeriodEnd = CURDATE() + INTERVAL ? DAY
                WHERE subscriptionID = ?', [$renews, $days, $plan]);
            $this->paypal("WH-run-{$renews}", 'PAYMENT.CAPTURE.COMPLETED', $this->captured($this->order($user)));
            $this->assertSame('active', $this->value('SELECT subscriptionStatus FROM tblSubscriptions WHERE subscriptionID = ?',
                [$plan]), "renews {$renews}, {$days} days");
            $this->assertSame(1, $this->count_("tblSubscriptions WHERE userID = {$user}"));
        }
    }

    public function testNothingMoreIsSoldWhileAPaidPlanRuns(): void
    {
        $this->setting('payment.crypto.enabled', '1');
        $this->secret('payment.crypto.api_key', 'key_test_only');
        $holding = function (string $status, int $renews, int $days, int $tier = 1): int {
            $user = $this->user()['userID'];
            $plan = $this->subscription($user, "held-{$user}", 'stripe', $status);
            $this->sql('UPDATE tblSubscriptions SET tierID = ?, autoRenew = ?, currentPeriodEnd = CURDATE() + INTERVAL ? DAY
                WHERE subscriptionID = ?', [$tier, $renews, $days, $plan]);
            $this->paypalDoes('');
            $this->login($user);
            $this->setting('payment.stripe.enabled', '1');
            return $user;
        };
        $paid = $this->otherTier();
        // Its own: other test classes empty the tier table
        $this->sql("INSERT IGNORE INTO tblSubscriptionTiers (tierName, tierSlug, monthlyPrice, yearlyPrice, currency, features, isActive)
            VALUES ('Free for this test', 'free-for-this-test', 0, 0, 'GBP', '[]', 1)");
        $free = (int) $this->value("SELECT tierID FROM tblSubscriptionTiers WHERE tierSlug = 'free-for-this-test'");

        // renewing, ending with days left, on trial, or behind with a renewal
        foreach ([['active', 1, -3], ['active', 0, 20], ['trial', 1, 10], ['past_due', 1, -3]] as [$status, $renews, $days]) {
            $user = $holding($status, $renews, $days, $paid);
            $body = $this->checkoutPage();
            $this->assertStringContainsString('You already have a plan', $body, "{$status} {$renews}");
            $this->assertStringNotContainsString('action="/checkout/process"', $body, "{$status} {$renews}");
            $this->assertStringNotContainsString('trial starts today', $body, "{$status} {$renews}");
            foreach (['a card' => 'chooseCard', 'PayPal' => 'choosePayPal'] as $way => $choose) {
                $answer = $this->$choose($user);
                $this->assertStringStartsWith('/checkout?', (string) $answer['location'], "{$status} {$renews}: {$way}");
                $this->assertStringContainsString("so {$way} cannot be used", $this->http('GET', $answer['location'])['body']);
            }
            $slug = $this->value('SELECT tierSlug FROM tblSubscriptionTiers WHERE tierID = ?', [$paid]);
            $answer = $this->post('/checkout/process', ['pay' => 'coinbase', 'tier' => $slug, 'cycle' => 'monthly']);
            $this->assertStringContainsString('so cryptocurrency cannot be used',
                $this->http('GET', $answer['location'])['body'], "{$status} {$renews}");
        }

        // a free plan, a run-out one or a cancelled one does not count
        foreach ([['active', 1, 20, $free], ['active', 0, -1, $paid], ['cancelled', 0, 20, $paid]] as $i => [$status, $renews, $days, $tier]) {
            $user = $holding($status, $renews, $days, $tier);
            $body = $this->checkoutPage();
            $this->assertStringContainsString('action="/checkout/process"', $body, "case {$i}");
            $this->assertStringContainsString('trial starts today', $body, "case {$i}");
            $this->assertSame('https://example.com/card', $this->chooseCard($user)['location'], "case {$i}");
            $this->assertTrue($this->sentToPayPal($this->choosePayPal($user)), "case {$i}");
        }

        // and paying over a free plan switches the paid one on in its place
        $user = $holding('active', 1, 20, $free);
        $this->choosePayPal($user);
        $this->assertStringContainsString('does not renew automatically', $this->comeBack());
        $this->assertSame(1, $this->count_("tblSubscriptions WHERE userID = {$user} AND subscriptionStatus = 'active' AND tierID <> {$free}"));
        $this->assertSame(1, $this->count_("tblSubscriptions WHERE userID = {$user} AND subscriptionStatus = 'expired' AND tierID = {$free}"));
    }

    public function testNoCardPaymentIsTakenWhilePayPalReviewsOne(): void
    {
        $user = $this->unknownPayment('PENDING');
        $this->paypalDoes('');
        $answer = $this->chooseCard($user);
        $this->assertStringStartsWith('/checkout?', (string) $answer['location'], 'sent to pay twice');
        $this->assertStringContainsString('still processing', $this->http('GET', $answer['location'])['body']);
    }

    public function testTheUpdateThatSwitchesPayPalOffRunsOnce(): void
    {
        $update = function (): void {
            $this->db->multi_query((string) file_get_contents(PROJECT_ROOT . '/_database/migrations/075_paypal_off.sql'));
            do {
                if ($result = $this->db->store_result()) {
                    $result->free();
                }
            } while ($this->db->more_results() && $this->db->next_result());
        };
        $enabled = fn (): string => (string) $this->value("SELECT settingValue FROM tblSettings WHERE settingKey = 'payment.paypal.enabled'");

        $this->sql("DELETE FROM tblSettings WHERE settingKey = 'payment.paypal.off_applied'");
        $this->setting('payment.paypal.enabled', '1');
        $update();
        $this->assertSame('0', $enabled());
        $this->setting('payment.paypal.enabled', '1');
        $update();
        $this->assertSame('1', $enabled(), 'switched off again');
    }

    public function testPayPalIsOnlyListedAsAcceptedWhenItIs(): void
    {
        $this->setting('payment.paypal.enabled', '0');
        $this->assertStringNotContainsString('PayPal', $this->http('GET', '/pricing')['body']);
        $this->setting('payment.paypal.enabled', '1');
        $this->assertStringContainsString('Google Pay, PayPal.', $this->http('GET', '/pricing')['body']);
    }
}
