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
            if (str_contains($_SERVER["REQUEST_URI"], "oauth2/token")) {
                echo json_encode(["access_token" => "t", "expires_in" => 3600]);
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
            ['tblInboundWebhooks', 'tblPayments', 'tblSubscriptions', 'tblBillingAttempts', 'tblInvoices']);
        parent::setUp();
        $this->mendWrites();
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
    }

    public function testKofi(): void
    {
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
            'userID' => $user, 'tierID' => 1, 'subscriptionStatus' => $status, 'billingCycle' => 'monthly',
            'amount' => '10.00', 'currency' => 'GBP', 'paymentMethod' => $provider,
            'paymentProviderSubscriptionID' => $providerID, 'startDate' => '2027-01-10',
            'currentPeriodStart' => '2027-01-10', 'currentPeriodEnd' => '2027-02-10',
        ]);
    }

    private function periodEnd(int $subscriptionID): string
    {
        return (string) $this->value('SELECT currentPeriodEnd FROM tblSubscriptions WHERE subscriptionID = ?', [$subscriptionID]);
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

        // One that can never succeed is kept for a person to look at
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
            ['PayPal-Auth-Algo: SHA256withRSA', 'PayPal-Cert-Url: https://example.com/c', 'PayPal-Transmission-Id: id-1',
                'PayPal-Transmission-Sig: good', 'PayPal-Transmission-Time: 2026-01-01T00:00:00Z'])['status'];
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
            $this->assertSame('2027-02-10', $this->periodEnd($id));
        } finally {
            $this->mendWrites();
        }

        $this->assertSame(200, $this->stripe($body)['status']);
        $this->assertSame(200, $this->stripe($this->event('evt_r2', 'invoice.payment_succeeded', $invoice))['status']);
        $this->assertSame(1, $this->count_("tblPayments WHERE status = 'completed'"));
        $this->assertSame('2027-03-10', $this->periodEnd($id), 'the period moves once, and stays where the renewal put it');
        $this->assertSame('2027-03-10', (string) $this->value('SELECT nextBillingDate FROM tblSubscriptions WHERE subscriptionID = ?', [$id]));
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
        $this->assertSame('2027-03-10', $this->periodEnd($id));
    }

    public function testOnePayPalSaleRenewsOnceHoweverOftenItIsAnnounced(): void
    {
        $user = $this->user()['userID'];
        $id = $this->subscription($user, 'I-1', 'paypal');
        $sale = ['id' => 'SALE-7', 'billing_agreement_id' => 'I-1', 'amount' => ['total' => '10.00', 'currency' => 'GBP']];

        $this->assertSame(200, $this->paypal('WH-A', 'PAYMENT.SALE.COMPLETED', $sale));
        $this->assertSame(200, $this->paypal('WH-B', 'PAYMENT.SALE.COMPLETED', $sale));
        $this->assertSame(1, $this->count_('tblPayments'));
        $this->assertSame('2027-03-10', $this->periodEnd($id));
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
        $this->assertSame('2027-03-10', $this->periodEnd($stripe));
        $this->assertSame('2027-03-10', $this->periodEnd($paypal));
    }
}
