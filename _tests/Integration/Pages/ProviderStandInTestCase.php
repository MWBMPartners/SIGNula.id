<?php
/**
 * ============================================================================
 * 🧪 Real billing pages and job against a stand-in Stripe and PayPal
 * ============================================================================
 * The stand-ins keep what they were asked for.
 *
 * @package SIGNula\Tests\Integration\Pages
 */

namespace SIGNula\Tests\Integration\Pages;

require_once __DIR__ . DIRECTORY_SEPARATOR . 'PageTestCase.php';

abstract class ProviderStandInTestCase extends PageTestCase
{
    protected const SECRET = 'whsec_refunds';

    protected static $provider = null;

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
    // "stale": the charge has not yet caught up with a refund that failed
    echo json_encode(["id" => basename($uri), "amount" => 1000, "amount_refunded" => $mode === "stale" ? 1000 : 0]);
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
} elseif (preg_match("#^/v1/billing/subscriptions/([^/]+)(/cancel|/suspend)?$#", $uri, $m)) {
    if (!empty($m[2])) { http_response_code(204); exit; }
    echo json_encode(["id" => $m[1], "status" => "CANCELLED"]);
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
            'tblBillingAttempts', 'tblInvoices', 'tblEmailQueue', 'tblPaymentRefunds',
            'tblRenewalChoices', 'tblPlanNotices', 'tblWithdrawals']);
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
    protected function paid(string $reference, string $provider = 'stripe', array $more = [], ?int $user = null): int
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
    protected function plan(int $payment, string $providerID = 'sub_1'): int
    {
        $row = $this->sql('SELECT userID, paymentProvider FROM tblPayments WHERE paymentID = ?', [$payment])[0];
        $plan = $this->insertRecord('tblSubscriptions', ['userID' => $row['userID'], 'tierID' => 2, 'subscriptionStatus' => 'active',
            'billingCycle' => 'monthly', 'amount' => '10.00', 'currency' => 'GBP', 'paymentMethod' => $row['paymentProvider'],
            'paymentProviderSubscriptionID' => $providerID, 'startDate' => '2097-01-10',
            'currentPeriodStart' => '2097-01-10', 'currentPeriodEnd' => '2097-02-10']);
        $this->sql('UPDATE tblPayments SET subscriptionID = ? WHERE paymentID = ?', [$plan, $payment]);

        return $plan;
    }

    protected function admin(): void
    {
        $this->login((int) $this->user(['isSuperAdmin' => 1])['userID'], 'admin');
    }

    /** Press Refund on the admin page */
    protected function refund(int $payment, float $amount, array $more = []): array
    {
        $body = $more + ['action' => 'refund', 'paymentID' => $payment, 'amount' => $amount, 'reason' => 'asked for it',
            'endPlan' => true, 'requestKey' => bin2hex(random_bytes(16)), 'seenRefunded' => (float) $this->value(
                'SELECT COALESCE(refundAmount, 0) FROM tblPayments WHERE paymentID = ?', [$payment])];
        $answer = $this->http('POST', '/admin/api/payment-actions', (string) json_encode($body), ['Content-Type: application/json',
            'X-CSRF-Token: ' . $this->http('GET', '/__csrf', browser: 'admin')['body']], 'admin');

        return json_decode($answer['body'], true) ?? ['status' => 'HTTP ' . $answer['status'], 'body' => $answer['body']];
    }

    /** [status, refunded so far] */
    protected function state(int $payment): array
    {
        $row = $this->sql('SELECT status, refundAmount FROM tblPayments WHERE paymentID = ?', [$payment])[0];

        return [$row['status'], (string) ($row['refundAmount'] ?? '0.00')];
    }

    /** @return list<array{0: string, 1: string}> [total, VAT] of each credit note standing */
    protected function credits(): array
    {
        return array_map(static fn (array $r): array => [$r['total'], $r['taxAmount']], $this->sql(
            "SELECT total, taxAmount FROM tblInvoices WHERE invoiceType = 'credit_note' AND status <> 'void' ORDER BY invoiceID"));
    }

    /** What the provider was asked, without reads */
    protected function sent(string $part): array
    {
        $log = array_map(static fn (string $l) => json_decode($l, true), @file(self::$web . '/provider/log') ?: []);

        return array_values(array_filter($log, static fn (array $r): bool => $r[0] !== 'GET' && str_contains($r[1], $part)));
    }

    protected function mode(string $mode): void
    {
        file_put_contents(self::$web . '/provider/mode', $mode);
    }

    protected function stripe(string $type, array $object): int
    {
        $body = (string) json_encode(['id' => 'evt_' . bin2hex(random_bytes(6)), 'type' => $type,
            'api_version' => '2025-02-24.acacia', 'data' => ['object' => $object]]);
        $t = time();

        return $this->http('POST', '/webhooks/stripe', $body, ['Content-Type: application/json',
            "Stripe-Signature: t={$t},v1=" . hash_hmac('sha256', "{$t}.{$body}", self::SECRET)])['status'];
    }

    protected function charge(string $intent, int $soFar): int
    {
        return $this->stripe('charge.refunded', ['id' => 'ch_1', 'payment_intent' => $intent, 'invoice' => null,
            'amount' => 1000, 'amount_refunded' => $soFar, 'currency' => 'gbp']);
    }

    protected function billingJob(): void
    {
        $answer = $this->http('GET', '/cron/billing?token=cron-token');
        $this->assertSame(200, $answer['status'], $answer['body']);
    }

    protected function planStatus(int $plan): array
    {
        $row = $this->sql('SELECT subscriptionStatus, autoRenew FROM tblSubscriptions WHERE subscriptionID = ?', [$plan])[0];

        return [$row['subscriptionStatus'], (int) $row['autoRenew']];
    }
}
