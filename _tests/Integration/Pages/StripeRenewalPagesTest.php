<?php
/**
 * ============================================================================
 * 🧪 Card payments: renewing or once, and what is recorded (#220 step 7)
 * ============================================================================
 *
 * The real checkout, webhook and return pages against a stand-in Stripe (state
 * kept in files). The stand-in follows the field names in the official stripe
 * package 17.7.0; it is no proof of how the real service behaves.
 *
 * @package SIGNula\Tests\Integration\Pages
 */

namespace SIGNula\Tests\Integration\Pages;

require_once __DIR__ . '/PageTestCase.php';

class StripeRenewalPagesTest extends PageTestCase
{
    private const SECRET = 'whsec_test_only';

    private static $stripe = null;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        file_put_contents(self::$web . '/fake_stripe.php', <<<'PHP'
<?php
$uri = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);
$method = $_SERVER["REQUEST_METHOD"];
parse_str(file_get_contents("php://input"), $body);
$dir = __DIR__ . "/stripe";
@mkdir($dir);
header("Content-Type: application/json");
file_put_contents("$dir/log", json_encode([$method, $uri, $body, $_SERVER["HTTP_STRIPE_VERSION"] ?? ""]) . "\n", FILE_APPEND);
$fail = function (int $code) { http_response_code($code); echo json_encode(["error" => ["message" => "no"]]); exit; };
$read = fn (string $id) => is_file("$dir/$id") ? json_decode(file_get_contents("$dir/$id"), true) : $fail(404);
if ($uri === "/v1/checkout/sessions") {
    $id = "cs_" . bin2hex(random_bytes(4));
    $session = ["id" => $id, "object" => "checkout.session", "status" => "open", "payment_status" => "unpaid",
        "mode" => $body["mode"], "metadata" => $body["metadata"], "amount_total" => null,
        "currency" => $body["line_items"][0]["price_data"]["currency"], "subscription" => null,
        "payment_intent" => null, "invoice" => null, "url" => "https://example.com/card"];
    file_put_contents("$dir/$id", json_encode($session));
    echo json_encode($session);
} elseif (preg_match("#^/v1/checkout/sessions/(cs_[^/]+?)(/expire)?$#", $uri, $m)) {
    $session = $read($m[1]);
    if (!empty($m[2])) {
        if ($session["status"] !== "open" || is_file("$dir/no_expire")) { $fail(400); }
        $session["status"] = "expired";
        file_put_contents("$dir/{$m[1]}", json_encode($session));
    }
    echo json_encode($session);
} elseif ($uri === "/v1/coupons") {
    echo json_encode(["id" => "coupon_1"]);
} elseif (preg_match("#^/v1/subscriptions/([^/]+)$#", $uri, $m)) {
    echo json_encode(["id" => $m[1], "status" => $method === "DELETE" ? "canceled" : "active",
        "cancel_at_period_end" => false, "items" => ["data" => []]]);
} elseif (preg_match("#^/v1/charges/([^/]+)$#", $uri, $m)) {
    echo json_encode($read($m[1]));
} else {
    $fail(404);
}
PHP);

        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr(stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);
        self::$stripe = proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:{$port}", self::$web . '/fake_stripe.php'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes
        );
        for ($i = 0; $i < 100 && !@fsockopen('127.0.0.1', $port); $i++) {
            usleep(50000);
        }
        $file = self::$web . '/private_html/payments/StripeProvider.php';
        $source = (string) file_get_contents($file);
        $changed = str_replace("'https://api.stripe.com/v1/'", "'http://127.0.0.1:{$port}/v1/'", $source);
        self::assertNotSame($source, $changed);
        file_put_contents($file, $changed);
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$stripe) {
            proc_terminate(self::$stripe);
            proc_close(self::$stripe);
            self::$stripe = null;
        }
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        $this->truncateTables = array_merge($this->truncateTables, ['tblInboundWebhooks', 'tblPayments', 'tblSubscriptions',
            'tblBillingAttempts', 'tblInvoices', 'tblBillingSchedule', 'tblEmailQueue', 'tblDiscountCodes', 'tblRenewalChoices']);
        parent::setUp();
        exec('rm -rf ' . escapeshellarg(self::$web . '/stripe'));
        mkdir(self::$web . '/stripe');
        foreach (['payment.stripe.secret_key' => 'sk_test_only', 'payment.stripe.webhook_secret' => self::SECRET] as $key => $value) {
            $this->setting($key, \SecurityUtils::encrypt($value));
            $this->sql('UPDATE tblSettings SET isSensitive = 1 WHERE settingKey = ?', [$key]);
        }
        foreach (['payment.stripe.enabled' => '1', 'payment.stripe.mode' => 'test', 'payment.paypal.enabled' => '0'] as $key => $value) {
            $this->setting($key, $value);
            $this->sql('UPDATE tblSettings SET isSensitive = 0 WHERE settingKey = ?', [$key]);
        }
    }

    // ------------------------------------------------------------------ helpers

    private function tier(int $trialDays = 0, string $currency = 'GBP', string $slug = 'card-test'): int
    {
        $id = (int) $this->value('SELECT tierID FROM tblSubscriptionTiers WHERE tierSlug = ?', [$slug]);
        $id = $id ?: $this->insertRecord('tblSubscriptionTiers', ['tierName' => $slug, 'tierSlug' => $slug,
            'monthlyPrice' => '10.00', 'yearlyPrice' => '100.00', 'currency' => 'GBP', 'features' => '[]', 'isActive' => 1]);
        $this->sql('UPDATE tblSubscriptionTiers SET monthlyPrice = 10.00, trialDays = ?, currency = ? WHERE tierID = ?', [$trialDays, $currency, $id]);
        return $id;
    }

    private function code(string $code = 'HALF', array $more = []): void
    {
        $this->insertRecord('tblDiscountCodes', $more + ['code' => $code, 'discountType' => 'percentage',
            'discountValue' => '50', 'isActive' => 1, 'validFrom' => '2020-01-01 00:00:00']);
    }

    private function uses(string $code = 'HALF'): int
    {
        return (int) $this->value('SELECT currentUses FROM tblDiscountCodes WHERE code = ?', [$code]);
    }

    private function buyer(): int
    {
        $user = $this->user()['userID'];
        $this->login($user);
        return $user;
    }

    private function choose(bool $renews, string $code = ''): array
    {
        return $this->post('/checkout/process', ['tier' => 'card-test', 'cycle' => 'monthly', 'discount_code' => $code,
            'pay' => $this->payValue('card-test', 'stripe', $renews, $code)] + ($renews ? ['auto_renew' => '1'] : []));
    }

    /** @return list<array{0: string, 1: string, 2: array, 3: string}> what Stripe was asked, without reads */
    private function sent(string $uri = ''): array
    {
        $log = array_map(static fn (string $l) => json_decode($l, true), @file(self::$web . '/stripe/log') ?: []);
        return array_values(array_filter($log, static fn (array $r): bool => $r[0] !== 'GET' && ($uri === '' || $r[1] === $uri)));
    }

    private function lastSession(): array
    {
        $sent = $this->sent('/v1/checkout/sessions');
        return end($sent)[2];
    }

    private function sessionID(int $user): string
    {
        return (string) $this->value("SELECT transactionID FROM tblPayments WHERE userID = ? ORDER BY paymentID DESC LIMIT 1", [$user]);
    }

    private function there(string $id, array $changes = []): array
    {
        $file = self::$web . "/stripe/{$id}";
        $now = array_replace(is_file($file) ? json_decode(file_get_contents($file), true) : [], $changes);
        file_put_contents($file, json_encode($now));
        return $now;
    }

    /** The buyer paid at Stripe: what the session says afterwards */
    private function paid(string $id, int $amount): array
    {
        $mode = $this->there($id)['mode'];
        return $this->there($id, ['status' => 'complete', 'amount_total' => $amount,
            'payment_status' => $amount === 0 ? 'no_payment_required' : 'paid',
            'payment_intent' => $mode === 'payment' ? "pi_{$id}" : null,
            'subscription' => $mode === 'subscription' ? "sub_{$id}" : null,
            'invoice' => $mode === 'subscription' ? "in_{$id}" : null]);
    }

    private function send(string $type, array $object, array $more = []): array
    {
        $body = (string) json_encode($more + ['id' => 'evt_' . bin2hex(random_bytes(6)), 'type' => $type,
            'api_version' => '2025-02-24.acacia', 'data' => ['object' => $object]]);
        $t = time();
        return $this->http('POST', '/webhooks/stripe', $body, ['Content-Type: application/json',
            "Stripe-Signature: t={$t},v1=" . hash_hmac('sha256', "{$t}.{$body}", self::SECRET)]);
    }

    private function complete(array $session): void
    {
        $answer = $this->send('checkout.session.completed', $session);
        $this->assertSame(200, $answer['status'], $answer['body']);
    }

    /** @return list<array{0: string, 1: string, 2: string}> [status, amount, tax] */
    private function money(int $user): array
    {
        return array_map(static fn (array $r): array => [$r['status'], $r['amount'], $r['taxAmount']],
            $this->sql('SELECT status, amount, taxAmount FROM tblPayments WHERE userID = ? ORDER BY paymentID', [$user]) ?? []);
    }

    private function plans(int $user): array
    {
        return $this->sql('SELECT * FROM tblSubscriptions WHERE userID = ?', [$user]) ?? [];
    }

    private function renewal(string $providerID, int $amount, string $id = 'in_next', string $currency = 'gbp'): void
    {
        $this->assertSame(200, $this->send('invoice.paid', ['id' => $id, 'subscription' => $providerID, 'amount_paid' => $amount,
            'currency' => $currency, 'payment_intent' => "pi_{$id}", 'billing_reason' => 'subscription_cycle'])['status']);
    }

    // ------------------------------------------------------------------ renewing

    public function testARenewingCardIsChargedWhatThePageShowedAndRecordedSo(): void
    {
        $this->tier();
        $this->setting('payment.tax_enabled', '1');
        $this->setting('payment.tax_rate', '20.00');
        $user = $this->buyer();
        $this->assertSame('https://example.com/card', $this->choose(true)['location']);

        $sent = $this->lastSession();
        $this->assertSame(['subscription', '1000', 'gbp', 'month'], [$sent['mode'], $sent['line_items'][0]['price_data']['unit_amount'],
            $sent['line_items'][0]['price_data']['currency'], $sent['line_items'][0]['price_data']['recurring']['interval']]);
        $this->assertArrayNotHasKey('discounts', $sent);
        $this->assertSame('false', $sent['adaptive_pricing']['enabled']);
        $this->assertSame([['pending', '10.00', '0.00']], $this->money($user));
        foreach ($this->sent() as $request) {
            $this->assertSame('2025-02-24.acacia', $request[3], $request[1]);
        }

        $session = $this->paid($this->sessionID($user), 1000);
        $this->complete($session);
        $this->complete($session);
        $this->assertSame([['completed', '10.00', '0.00']], $this->money($user));
        $plan = $this->plans($user)[0];
        $this->assertSame([1, 'active', '10.00', 1], [count($this->plans($user)), $plan['subscriptionStatus'], $plan['amount'],
            (int) $plan['autoRenew']]);
        $this->assertSame((int) $plan['subscriptionID'], (int) $this->value('SELECT subscriptionID FROM tblPayments WHERE userID = ?', [$user]));
        $this->assertSame((int) $plan['subscriptionID'], (int) $this->value('SELECT subscriptionID FROM tblRenewalChoices WHERE userID = ?', [$user]));

        $this->renewal($plan['paymentProviderSubscriptionID'], 1000);
        $this->assertSame([['completed', '10.00', '0.00'], ['completed', '10.00', '0.00']], $this->money($user));
    }

    public function testAFreeTrialRecordsNoMoney(): void
    {
        $this->tier(14);
        $user = $this->buyer();
        $this->choose(true);
        $this->assertSame('14', $this->lastSession()['subscription_data']['trial_period_days']);
        $this->assertSame([['pending', '0.00', '0.00']], $this->money($user));

        $this->complete($this->paid($this->sessionID($user), 0));
        $this->assertSame([['cancelled', '0.00', '0.00']], $this->money($user));
        $this->assertSame(0, (int) $this->value('SELECT COUNT(*) FROM tblInvoices'));
        $this->assertSame('trial', $this->plans($user)[0]['subscriptionStatus']);
        $body = $this->http('GET', "/checkout/success?provider=stripe&session_id={$this->sessionID($user)}")['body'];
        $this->assertStringContainsString('Your Plan Has Started', $body);
        $this->assertStringNotContainsString('Payment Successful', $body);
    }

    public function testADiscountOnARenewingCardComesOffTheFirstPaymentOnly(): void
    {
        $this->tier();
        $this->code();
        $user = $this->buyer();
        $page = html_entity_decode($this->http('GET', '/checkout?tier=card-test&discount=HALF')['body'], ENT_QUOTES);
        $this->assertStringContainsString('Subscribe and pay £5.00 now, then £10.00 every month', $page);
        $this->assertSame('https://example.com/card', $this->choose(true, 'HALF')['location']);

        $coupon = $this->sent('/v1/coupons')[0][2];
        $this->assertSame(['500', 'gbp', 'once', '1'],
            [$coupon['amount_off'], $coupon['currency'], $coupon['duration'], $coupon['max_redemptions']]);
        $sent = $this->lastSession();
        $this->assertSame('1000', $sent['line_items'][0]['price_data']['unit_amount']);
        $this->assertSame('coupon_1', $sent['discounts'][0]['coupon']);
        $this->assertSame(1, $this->uses());

        $this->complete($this->paid($this->sessionID($user), 500));
        $this->renewal($this->plans($user)[0]['paymentProviderSubscriptionID'], 1000);
        $this->assertSame([['completed', '5.00', '0.00'], ['completed', '10.00', '0.00']], $this->money($user));
        $this->assertSame('10.00', $this->plans($user)[0]['amount']);
        $this->assertSame(1, $this->uses());
    }

    // ------------------------------------------------------------------ what is shown is what is charged (#234)

    public static function vatSettings(): array
    {
        return [
            'no VAT' => [['payment.tax_enabled' => '0', 'payment.price_listing' => 'exclusive'], false, false],
            'VAT included' => [['payment.tax_enabled' => '1', 'payment.price_listing' => 'inclusive'], true, false],
            'VAT added' => [['payment.tax_enabled' => '1', 'payment.price_listing' => 'exclusive'], true, true],
        ];
    }

    /** Every price, code and way of paying by card, with one VAT setting; all sums here are in pence */
    #[\PHPUnit\Framework\Attributes\DataProvider('vatSettings')]
    public function testEveryFigureShownIsTheOneChargedAndRecorded(array $settings, bool $vatOn, bool $added): void
    {
        foreach ($settings + ['payment.tax_rate' => '20.00', 'payment.invoice.vat_number' => 'GB123456789'] as $key => $value) {
            $this->setting($key, $value);
        }
        $tier = $this->tier();
        $this->code('HALF');
        $this->code('FIVE', ['discountType' => 'fixed_amount', 'discountValue' => '5']);
        $pounds = static fn (int $pence): string => number_format($pence / 100, 2, '.', '');
        $vatOf = static fn (int $pence): int => $vatOn ? (int) round($pence / 6) : 0;

        foreach ([999, 1000, 9999] as $listed) {
            $this->sql('UPDATE tblSubscriptionTiers SET monthlyPrice = ? WHERE tierID = ?', [$pounds($listed), $tier]);
            foreach (['' => 0, 'HALF' => (int) round($listed / 2), 'FIVE' => 500] as $code => $off) {
                $with = static fn (int $net): int => $added ? $net + (int) round($net / 5) : $net;
                [$full, $now] = [$with($listed), $with($listed - $off)];
                foreach ([true, false] as $renews) {
                    $case = "{$listed} {$code} " . ($renews ? 'renewing' : 'once');
                    $user = $this->buyer();
                    $html = $this->http('GET', "/checkout?tier=card-test&discount={$code}")['body'];
                    $page = preg_replace('/\s+/', ' ', strip_tags(html_entity_decode($html, ENT_QUOTES)));

                    $button = $renews ? "Subscribe and pay £{$pounds($now)} now, then £{$pounds($full)} every month"
                        : "Pay £{$pounds($now)} once";
                    $this->assertStringContainsString($button, $page, $case);
                    $note = $vatOn ? "includes £{$pounds($vatOf($now))} VAT (20%)" : 'no VAT added';
                    $offNote = $code === '' ? '' : ", after £{$pounds($full - $now)} off with {$code}";
                    $this->assertMatchesRegularExpression('/Total ' . preg_quote($note . $offNote, '/') . ' £'
                        . preg_quote($pounds($now), '/') . '(?![\d.])/u', $page, "{$case}: the summary");

                    $this->assertSame('https://example.com/card', $this->choose($renews, $code)['location'], $case);
                    $sent = $this->lastSession();
                    $unit = (int) $sent['line_items'][0]['price_data']['unit_amount'];
                    $this->assertSame($renews ? $full : $now, $unit, $case);
                    $coupons = $this->sent('/v1/coupons');
                    $taken = $unit - (isset($sent['discounts']) ? (int) end($coupons)[2]['amount_off'] : 0);
                    $this->assertSame($now, $taken, $case);

                    $price = $renews ? $full : $now;
                    $this->assertSame([$pounds($price), $pounds($vatOf($price))], array_values($this->sql(
                        'SELECT price, taxAmount FROM tblRenewalChoices WHERE userID = ?', [$user])[0]), $case);
                    $this->complete($this->paid($this->sessionID($user), $now));
                    $this->assertSame([['completed', $pounds($now), $pounds($vatOf($now))]], $this->money($user), $case);
                    $this->assertSame($pounds($price), $this->plans($user)[0]['amount'], $case);

                    // The invoice is for the penny paid, under the payment's own number
                    $invoice = $this->invoices($user)[0];
                    $this->assertSame([$pounds($now), $pounds($vatOf($now))], [$invoice['total'], $invoice['taxAmount']], $case);
                    $this->assertSame($pounds($now), number_format($invoice['subtotal'] - $invoice['discountAmount']
                        + $invoice['taxAmount'], 2, '.', ''), $case);
                    $this->assertSame($this->value('SELECT invoiceNumber FROM tblPayments WHERE userID = ?', [$user]),
                        $invoice['invoiceNumber'], $case);
                }
            }
        }
    }

    /** A price agreed stays; the VAT inside each payment follows the settings on the day */
    public function testARenewalKeepsThePriceAgreedAndRecordsTheVatOfTheDay(): void
    {
        $this->tier();
        $user = $this->buyer();
        $this->choose(true);
        $this->complete($this->paid($this->sessionID($user), 1000));
        $plan = $this->plans($user)[0]['paymentProviderSubscriptionID'];
        $this->setting('payment.invoice.vat_number', 'GB123456789');
        $this->setting('payment.tax_enabled', '1');
        $this->setting('payment.price_listing', 'exclusive');
        $this->renewal($plan, 1000, 'in_vat');
        $this->setting('payment.tax_enabled', '0');
        $this->renewal($plan, 1000, 'in_after');
        $this->assertSame([['completed', '10.00', '0.00'], ['completed', '10.00', '1.67'], ['completed', '10.00', '0.00']],
            $this->money($user));
        $this->assertSame('10.00', $this->plans($user)[0]['amount']);
    }

    public function testASettingChangedBetweenThePageAndTheButtonStartsNothing(): void
    {
        $this->tier();
        $this->buyer();
        $pay = $this->payValue('card-test', 'stripe', false);
        $this->setting('payment.invoice.vat_number', 'GB123456789');
        $this->setting('payment.tax_enabled', '1');
        $answer = $this->post('/checkout/process', ['tier' => 'card-test', 'cycle' => 'monthly', 'pay' => $pay]);
        $this->assertStringStartsWith('/checkout?', (string) $answer['location']);
        $this->assertSame([], $this->sent());
    }

    private function invoices(int $user): array
    {
        return $this->sql('SELECT * FROM tblInvoices WHERE userID = ? ORDER BY invoiceID', [$user]) ?? [];
    }

    /** One paid card purchase of the 9.99 plan; returns the buyer */
    private function buy(array $details = []): int
    {
        $user = $this->buyer();
        $this->choose(false);
        $this->paid($this->sessionID($user), 999);
        $this->complete($this->there($this->sessionID($user), $details));
        return $user;
    }

    public function testInvoicesAreNumberedInOrderAndNeverChangeAfterwards(): void
    {
        $tier = $this->tier();
        $this->sql('UPDATE tblSubscriptionTiers SET monthlyPrice = 9.99, trialDays = 0 WHERE tierID = ?', [$tier]);
        foreach (['payment.tax_enabled' => '1', 'payment.tax_rate' => '20.00', 'payment.price_listing' => 'inclusive',
            'payment.invoice.vat_number' => 'GB123456789', 'payment.invoice.company_name' => 'Seller Ltd',
            'payment.invoice.company_address' => '{"line1":"1 High Street","city":"Leeds"}'] as $key => $value) {
            $this->setting($key, $value);
        }
        $first = $this->buy(['customer_details' => ['name' => 'Pat Buyer', 'email' => 'pat@example.com',
            'address' => ['line1' => '2 Low Road', 'city' => 'York', 'postal_code' => 'YO1 1AA', 'country' => 'GB']]]);
        $this->assertSame('required', $this->lastSession()['billing_address_collection']);
        $one = $this->invoices($first)[0];
        $this->assertSame(['9.99', '1.67', '8.32', 'Seller Ltd', 'GB123456789', 'Pat Buyer'], [$one['total'], $one['taxAmount'],
            $one['subtotal'], $one['billedByName'], $one['billedByVATNumber'], $one['billedToName']]);
        $this->assertStringContainsString('YO1 1AA', (string) $one['billedToAddress']);

        $this->login($first, 'reader');
        $page = $this->http('GET', "/invoices/view/?id={$one['invoiceID']}", browser: 'reader')['body'];
        foreach (['Seller Ltd', '1 High Street', 'GB123456789', 'VAT (20.00%)', '2 Low Road', $one['invoiceNumber']] as $text) {
            $this->assertStringContainsString($text, $page);
        }

        // The e-mails carry their words, with no blank left unfilled
        $mail = $this->sql('SELECT subject, bodyText FROM tblEmailQueue WHERE userID = ?', [$first]);
        $this->assertNotEmpty($mail);
        foreach ($mail as $message) {
            $this->assertStringNotContainsString('{{', $message['subject'] . $message['bodyText']);
            $this->assertStringContainsString($one['invoiceNumber'], $message['subject'] . $message['bodyText']);
        }

        // Later settings touch nothing already issued, and an invoice without VAT says none
        $this->setting('payment.invoice.company_name', 'Other Ltd');
        $this->setting('payment.tax_enabled', '0');
        $second = $this->buy();
        $two = $this->invoices($second)[0];
        $this->assertSame(1, (int) substr($two['invoiceNumber'], -5) - (int) substr($one['invoiceNumber'], -5));
        $this->assertSame(['9.99', '0.00', 'Other Ltd', null], [$two['total'], $two['taxAmount'], $two['billedByName'], $two['billedByVATNumber']]);
        $this->login($second, 'other');
        $this->assertStringNotContainsString('VAT', $this->http('GET', "/invoices/view/?id={$two['invoiceID']}", browser: 'other')['body']);
        $again = $this->http('GET', "/invoices/view/?id={$one['invoiceID']}", browser: 'reader')['body'];
        $this->assertStringContainsString('Seller Ltd', $again);
        $this->assertStringContainsString('VAT (20.00%)', $again);

        // Replacing an invoice keeps its figures and its supplier
        requireSource('private_html/payments/InvoiceManager.php');
        requireSource('private_html/utils/ActivityLogger.php');
        $replaced = \InvoiceManager::reissueInvoice((int) $one['invoiceID']);
        $this->assertTrue($replaced['success'], $replaced['message']);
        $new = $this->invoices($first)[1];
        $this->assertSame(['9.99', '1.67', 'Seller Ltd', 'GB123456789', $replaced['invoiceNumber']], [$new['total'],
            $new['taxAmount'], $new['billedByName'], $new['billedByVATNumber'], $new['invoiceNumber']]);

        // Billing opens the replacement, not the invoice it replaced
        $this->login($first, 'reader');
        $billing = $this->http('GET', '/settings/billing', browser: 'reader')['body'];
        $this->assertStringContainsString("/invoices/view/?id={$new['invoiceID']}\"", $billing);
        $this->assertStringNotContainsString("/invoices/view/?id={$one['invoiceID']}\"", $billing);

        // The data export has who was billed, on the payment and on each invoice
        requireSource('private_html/auth/AccountManager.php');
        $export = (new \ReflectionMethod(\AccountManager::class, 'collectUserData'))->invoke(null, $first,
            \Database::fetchOne('SELECT * FROM tblUsers WHERE userID = ?', [$first], 'i'));
        $this->assertSame(['Pat Buyer', 'YO1 1AA'], [$export['payments'][0]['billingDetails']['name'],
            $export['payments'][0]['billingDetails']['address']['postcode']]);
        $this->assertSame(['Pat Buyer', 'YO1 1AA'], [$export['invoices'][1]['billedToName'],
            $export['invoices'][1]['billedToAddress']['postcode']]);

        // Deleting the account keeps them on the invoices only
        $this->assertTrue(\AccountManager::permanentlyDeleteAccount($first));
        $this->assertNull($this->value("SELECT JSON_EXTRACT(metadata, '$.buyer') FROM tblPayments WHERE userID = ?", [$first]));
        $this->assertSame('Pat Buyer', $this->invoices($first)[0]['billedToName']);
    }

    // ------------------------------------------------------------------ once

    public function testACardWithRenewalOffPaysOnceAndSetsUpNothingThatCharges(): void
    {
        $this->tier(14);
        $user = $this->buyer();
        $this->assertSame('https://example.com/card', $this->choose(false)['location']);
        $sent = $this->lastSession();
        $this->assertSame(['payment', '1000', 'false'], [$sent['mode'], $sent['line_items'][0]['price_data']['unit_amount'],
            $sent['adaptive_pricing']['enabled']]);
        $this->assertArrayNotHasKey('recurring', $sent['line_items'][0]['price_data']);
        $this->assertArrayNotHasKey('subscription_data', $sent);

        $session = $this->paid($this->sessionID($user), 1000);
        $this->complete($session);
        $this->complete($session);
        $this->assertSame([['completed', '10.00', '0.00']], $this->money($user));
        $plan = $this->plans($user)[0];
        $this->assertSame([1, 'active', 0, null], [count($this->plans($user)), $plan['subscriptionStatus'],
            (int) $plan['autoRenew'], $plan['paymentProviderSubscriptionID']]);

        $body = $this->http('GET', "/checkout/success?provider=stripe&session_id={$session['id']}")['body'];
        $this->assertStringContainsString('does not renew automatically', $body);

        // Somebody else is told nothing about it
        $this->buyer();
        $body = $this->http('GET', "/checkout/success?provider=stripe&session_id={$session['id']}")['body'];
        $this->assertStringNotContainsString('has been received', $body);
    }

    public function testComingBackBeforeTheMessageSwitchesThePlanOnOnce(): void
    {
        $this->tier();
        $user = $this->buyer();
        $this->choose(false);
        $session = $this->paid($this->sessionID($user), 1000);
        $body = $this->http('GET', "/checkout/success?provider=stripe&session_id={$session['id']}")['body'];
        $this->assertStringContainsString('Your payment has been received', $body);
        $this->complete($session);
        $this->assertSame([['completed', '10.00', '0.00']], $this->money($user));
        $this->assertCount(1, $this->plans($user));
    }

    public function testADiscountOnOnePaymentLowersWhatStripeIsSent(): void
    {
        $this->tier(14);
        $this->code();
        $user = $this->buyer();
        $this->assertSame('https://example.com/card', $this->choose(false, 'HALF')['location']);
        $this->assertSame('500', $this->lastSession()['line_items'][0]['price_data']['unit_amount']);
        $this->assertSame([], $this->sent('/v1/coupons'));
        $this->assertSame(1, $this->uses());
        $this->complete($this->paid($this->sessionID($user), 500));
        $this->assertSame([['completed', '5.00', '0.00']], $this->money($user));
        $this->assertSame(1, $this->uses());
    }

    public function testACodeThatCannotBeHonouredIsRefusedBeforeStripeIsAsked(): void
    {
        $this->tier(14);
        $this->code();
        $this->code('PPONLY', ['applicablePaymentMethods' => '["paypal"]']);
        $this->code('FREEDAYS', ['discountType' => 'free_trial_days', 'discountValue' => '7']);
        $this->code('ALL', ['discountValue' => '100']);
        $this->buyer();
        foreach ([[true, 'HALF'], [true, 'PPONLY'], [false, 'PPONLY'], [false, 'FREEDAYS'], [false, 'ALL'], [false, 'NOSUCH']] as [$renews, $code]) {
            $this->assertStringStartsWith('/checkout?', (string) $this->choose($renews, $code)['location'], $code);
        }
        $this->assertSame([], $this->sent());
    }

    public function testACodeLeavingLessThanACardPaymentCanBeIsRefusedForARenewingPlan(): void
    {
        $this->tier();
        $this->code('NEARLY', ['discountValue' => '98']);
        $user = $this->buyer();
        $this->assertStringStartsWith('/checkout?', (string) $this->choose(true, 'NEARLY')['location']);
        $this->assertSame([], $this->sent());
        $this->assertSame([], $this->money($user));
        $this->assertStringContainsString('too small for a card payment', $this->http('GET', '/checkout?tier=card-test')['body']);
    }

    public function testAPaymentThatGaveNoPlanIsNotCalledAPlanBought(): void
    {
        $this->tier();
        $user = $this->buyer();
        $this->choose(false);
        $session = $this->paid($this->sessionID($user), 1000);
        $this->insertRecord('tblSubscriptions', ['userID' => $user, 'tierID' => $this->tier(0, 'GBP', 'other-plan'),
            'billingCycle' => 'monthly', 'amount' => '10.00', 'currency' => 'GBP', 'subscriptionStatus' => 'active',
            'startDate' => date('Y-m-d H:i:s'), 'currentPeriodStart' => date('Y-m-d H:i:s'),
            'currentPeriodEnd' => date('Y-m-d H:i:s', strtotime('+1 month')), 'paymentMethod' => 'manual']);
        $this->send('checkout.session.completed', $session);
        $this->assertSame([['completed', '10.00', '0.00']], $this->money($user));

        $body = $this->http('GET', "/checkout/success?provider=stripe&session_id={$session['id']}")['body'];
        $this->assertStringContainsString('Stripe has taken your payment', $body);
        $this->assertStringNotContainsString('It pays for one', $body);
    }

    public function testACodeIsGivenBackWhenItsCheckoutTakesNothing(): void
    {
        $this->tier();
        $this->code('HALF', ['maxUses' => 1]);
        $user = $this->buyer();
        $this->choose(false, 'HALF');
        $first = $this->sessionID($user);

        // Looking at the page again closes the first, so the single use is free
        $this->http('GET', '/checkout?tier=card-test&discount=HALF');
        $this->assertSame(0, $this->uses());
        $this->assertSame('https://example.com/card', $this->choose(false, 'HALF')['location']);
        $this->assertSame('expired', $this->there($first)['status']);
        $this->assertSame(1, $this->uses());
        $this->assertSame(['cancelled', 'pending'], array_column($this->money($user), 0));

        $second = $this->sessionID($user);
        $this->assertSame(200, $this->send('checkout.session.expired', $this->there($second, ['status' => 'expired']))['status']);
        $this->assertSame(0, $this->uses());
        $this->assertSame(['cancelled', 'cancelled'], array_column($this->money($user), 0));
    }

    public function testNoSecondPaymentIsStartedWhileAnEarlierOneMayStillBeTaken(): void
    {
        $this->tier();
        $user = $this->buyer();
        $this->choose(false);
        touch(self::$web . '/stripe/no_expire');
        $answer = $this->choose(false);
        $this->assertStringStartsWith('/checkout?', (string) $answer['location']);
        $this->assertCount(1, $this->sent('/v1/checkout/sessions'));

        $this->paid($this->sessionID($user), 1000);
        $this->assertStringStartsWith('/checkout?', (string) $this->choose(false)['location']);
        $this->assertCount(1, $this->sent('/v1/checkout/sessions'));
        $this->assertSame([['completed', '10.00', '0.00']], $this->money($user));
    }

    // ------------------------------------------------------------------ what is recorded

    public function testADifferentAmountTakenIsRecordedAsTaken(): void
    {
        $this->tier();
        $user = $this->buyer();
        $this->choose(false);
        $this->complete($this->paid($this->sessionID($user), 1200));
        $this->assertSame([['completed', '12.00', '0.00']], $this->money($user));
        $this->assertSame(1, (int) $this->value("SELECT COUNT(*) FROM tblActivityLog WHERE activityType = 'stripe_amount_differs'"));
    }

    public function testACurrencyWithNoSmallerUnitIsRecordedInFull(): void
    {
        $this->tier(0, 'JPY');
        $user = $this->buyer();
        $this->choose(true);
        $this->assertSame('10', $this->lastSession()['line_items'][0]['price_data']['unit_amount']);
        $this->complete($this->paid($this->sessionID($user), 10));
        $this->renewal($this->plans($user)[0]['paymentProviderSubscriptionID'], 10, 'in_yen', 'jpy');
        $this->assertSame(['10.00', '10.00'], array_column($this->money($user), 1));
    }

    public function testAPaidSubscriptionThatCanGiveNoPlanIsCancelled(): void
    {
        $this->tier();
        $user = $this->buyer();
        $this->choose(true);
        $session = $this->paid($this->sessionID($user), 1000);
        $session['metadata']['signula_tier_id'] = '999999';
        $this->complete($session);
        $this->assertContains(['DELETE', "/v1/subscriptions/{$session['subscription']}"],
            array_map(static fn (array $r): array => [$r[0], $r[1]], $this->sent()));
        $this->assertSame([['completed', '10.00', '0.00']], $this->money($user));
    }

    /** A newer endpoint leaves the invoice off a charge (#224) */
    public function testARefundIsFoundWhenTheMessageCarriesNoInvoice(): void
    {
        $this->tier();
        $user = $this->buyer();
        $this->choose(true);
        $this->complete($this->paid($this->sessionID($user), 1000));
        $this->renewal($this->plans($user)[0]['paymentProviderSubscriptionID'], 1000, 'in_back');
        $this->sql("UPDATE tblPayments SET transactionID = 'in_back' WHERE transactionID = 'pi_in_back'");
        $this->there('ch_1', ['id' => 'ch_1', 'invoice' => 'in_back']);
        $answer = $this->send('charge.refunded', ['id' => 'ch_1', 'object' => 'charge', 'payment_intent' => 'pi_other',
            'amount_refunded' => 1000, 'currency' => 'gbp', 'refunded' => true], ['api_version' => '2025-09-30.clover']);
        $this->assertSame(200, $answer['status'], $answer['body']);
        $this->assertSame(['completed', 'refunded'], array_column($this->money($user), 0));
        $this->assertSame(1, (int) $this->value("SELECT COUNT(*) FROM tblActivityLog WHERE activityType = 'stripe_webhook_api_version'"));
    }
}
