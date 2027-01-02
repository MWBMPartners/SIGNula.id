<?php
/**
 * ============================================================================
 * 🧪 Changing plan from the next payment date (#220 step 11)
 * ============================================================================
 *
 * Against a stand-in Stripe that holds prices and subscription schedules (state
 * in files). The pages, the webhook and the billing job are the real ones. The
 * stand-in follows the published SDK types for 2025-02-24.acacia; it is no
 * proof of how Stripe behaves. A Stripe test clock has to show that.
 *
 * @package SIGNula\Tests\Integration\Pages
 */

namespace SIGNula\Tests\Integration\Pages;

require_once __DIR__ . '/PageTestCase.php';

class PlanChangePagesTest extends PageTestCase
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
$mode = (string) @file_get_contents("$dir/mode");
header("Content-Type: application/json");
if ($method !== "GET") { file_put_contents("$dir/log", json_encode([$method, $uri, $body]) . "\n", FILE_APPEND); }
$end = function (int $code, array $answer) { http_response_code($code); echo json_encode($answer); exit; };
$fail = fn (int $code) => $end($code, ["error" => ["message" => "no"]]);
if ($mode === "down") { $fail(500); }
$load = fn (string $id) => is_file("$dir/$id") ? json_decode(file_get_contents("$dir/$id"), true) : $fail(404);
$save = function (array $x) use ($dir) { file_put_contents("$dir/{$x['id']}", json_encode($x)); };
// What is asked of this call: "refuse:<call>" does nothing, "lost:<call>" does it and loses the answer
$answer = function (string $call, array $x) use ($mode, $fail, $save, $end) {
    $save($x);
    if ($mode === "lost:$call") { $fail(504); }
    $end(200, $x);
};
$refuse = function (string $call) use ($mode, $fail) { if ($mode === "refuse:$call") { $fail(400); } };
if ($uri === "/v1/prices") {
    $refuse("price");
    $answer("price", ["id" => "price_" . (count(glob("$dir/price_*")) + 1), "product" => "prod_1",
        "unit_amount" => (int) $body["unit_amount"], "currency" => $body["currency"], "recurring" => $body["recurring"]]);
} elseif ($uri === "/v1/subscription_schedules") {
    $refuse("schedule");
    $sub = $load($body["from_subscription"]);
    if (!empty($sub["schedule"])) { $fail(400); }
    $id = "sub_sched_" . (count(glob("$dir/sub_sched_*")) + 1);
    $periodEnd = $sub["items"]["data"][0]["current_period_end"];
    $sub["schedule"] = $id;
    $save($sub);
    $answer("schedule", ["id" => $id, "status" => "active", "subscription" => $sub["id"], "phases" => [[
        "start_date" => $periodEnd - 30 * 86400, "end_date" => $periodEnd - ($mode === "shortphase" ? 86400 : 0),
        "items" => [["price" => $sub["items"]["data"][0]["price"]["id"], "quantity" => 1]]]]]);
} elseif (preg_match("#^/v1/subscription_schedules/([^/]+?)(/release)?$#", $uri, $m)) {
    $schedule = $load($m[1]);
    if ($method === "GET") { $end(200, $schedule); }
    if (!empty($m[2])) {
        $refuse("release");
        if ($schedule["status"] !== "active") { $fail(400); }
        $schedule["status"] = "released";
        $sub = $load($schedule["subscription"]);
        $sub["schedule"] = null;
        $save($sub);
        $answer("release", $schedule);
    }
    $refuse("phases");
    $schedule["end_behavior"] = $body["end_behavior"];
    $phases = $body["phases"];
    foreach ($phases as &$phase) {
        foreach (["start_date", "end_date"] as $date) { if (isset($phase[$date])) { $phase[$date] = (int) $phase[$date]; } }
    }
    $phases[1]["start_date"] = $phases[0]["end_date"];
    $schedule["phases"] = $phases;
    $answer("phases", $schedule);
} elseif (preg_match("#^/v1/subscriptions/([^/]+)$#", $uri, $m)) {
    $sub = $load($m[1]);
    if ($method === "DELETE") { $sub["status"] = "canceled"; $save($sub); }
    elseif ($method === "POST") {
        // As understood of Stripe: not while a schedule holds the subscription
        if (!empty($sub["schedule"]) || $sub["status"] === "canceled") { $fail(400); }
        $sub["cancel_at_period_end"] = ($body["cancel_at_period_end"] ?? "") === "true";
        $save($sub);
    }
    $end(200, $sub);
} elseif ($uri === "/v1/invoices") {
    $end(200, ["data" => []]);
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
        // Do not wait long for the lock a test holds on purpose
        $file = self::$web . '/private_html/payments/SubscriptionBilling.php';
        $source = (string) file_get_contents($file);
        $changed = str_replace("'SELECT GET_LOCK(?, 20) AS got'", "'SELECT GET_LOCK(?, 3) AS got'", $source);
        self::assertNotSame($source, $changed);
        file_put_contents($file, $changed);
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
            'tblBillingAttempts', 'tblInvoices', 'tblBillingSchedule', 'tblEmailQueue', 'tblRenewalChoices', 'tblProviderPlans',
            'tblPlanChanges', 'tblPlanNotices', 'tblWithdrawals']);
        parent::setUp();
        exec('rm -rf ' . escapeshellarg(self::$web . '/stripe'));
        mkdir(self::$web . '/stripe');
        foreach (['payment.stripe.secret_key' => 'sk_test_only', 'payment.stripe.webhook_secret' => self::SECRET] as $key => $value) {
            $this->setting($key, \SecurityUtils::encrypt($value));
            $this->sql('UPDATE tblSettings SET isSensitive = 1 WHERE settingKey = ?', [$key]);
        }
        foreach (['payment.stripe.mode' => 'test', 'payment.stripe.enabled' => '1',
            'payment.cron.secret_token' => 'job-token'] as $key => $value) {
            $this->setting($key, $value);
            $this->sql('UPDATE tblSettings SET isSensitive = 0 WHERE settingKey = ?', [$key]);
        }
    }

    // ------------------------------------------------------------------ helpers

    private function tier(string $slug = 'change-a', string $name = 'Alpha', string $monthly = '10.00', string $yearly = '100.00'): int
    {
        $id = (int) $this->value('SELECT tierID FROM tblSubscriptionTiers WHERE tierSlug = ?', [$slug]);
        return $id ?: $this->insertRecord('tblSubscriptionTiers', ['tierName' => $name, 'tierSlug' => $slug,
            'monthlyPrice' => $monthly, 'yearlyPrice' => $yearly, 'currency' => 'GBP', 'features' => '[]', 'isActive' => 1]);
    }

    private function big(): int
    {
        return $this->tier('change-b', 'Bravo', '20.00', '200.00');
    }

    /** A signed-in customer paying £10 a month by card, paid up for $days more */
    private function customer(int $days = 20, array $plan = [], array $there = []): array
    {
        static $n = 0;
        $id = 'sub_' . (++$n);
        $user = $this->user()['userID'];
        $this->big();
        $end = time() + $days * 86400;
        $subscriptionID = $this->insertRecord('tblSubscriptions', $plan + ['userID' => $user, 'tierID' => $this->tier(),
            'subscriptionStatus' => 'active', 'billingCycle' => 'monthly', 'amount' => '10.00', 'currency' => 'GBP',
            'paymentMethod' => 'stripe', 'paymentProviderSubscriptionID' => $id, 'startDate' => gmdate('Y-m-d', $end - 30 * 86400),
            'currentPeriodStart' => gmdate('Y-m-d', $end - 30 * 86400), 'currentPeriodEnd' => gmdate('Y-m-d', $end),
            'nextBillingDate' => gmdate('Y-m-d', $end), 'autoRenew' => 1]);
        $this->there($id, $there + ['id' => $id, 'status' => 'active', 'cancel_at_period_end' => false, 'schedule' => null,
            'default_payment_method' => 'pm_card', 'items' => ['data' => [['current_period_end' => $end,
                'price' => ['id' => 'price_old', 'unit_amount' => 1000, 'currency' => 'gbp']]]]]);
        $this->login($user);
        return ['user' => $user, 'plan' => $subscriptionID, 'id' => $id, 'end' => $end];
    }

    private function there(string $id, array $changes = []): array
    {
        $file = self::$web . "/stripe/{$id}";
        $now = array_replace(is_file($file) ? json_decode(file_get_contents($file), true) : [], $changes);
        if ($changes !== []) {
            file_put_contents($file, json_encode($now));
        }
        return $now;
    }

    private function mode(string $mode): void
    {
        file_put_contents(self::$web . '/stripe/mode', $mode);
    }

    /** @return list<array{0: string, 1: string, 2: array}> what was asked of Stripe, reads aside */
    private function sent(string $uri = ''): array
    {
        $log = array_map(static fn (string $l) => json_decode($l, true), @file(self::$web . '/stripe/log') ?: []);
        return array_values(array_filter($log, static fn (array $r): bool => $uri === '' || str_contains($r[1], $uri)));
    }

    private function billing(string $query = ''): string
    {
        $answer = $this->http('GET', '/settings/billing' . $query);
        $this->assertSame(200, $answer['status'], $answer['body']);
        return $answer['body'];
    }

    private function press(string $action, int $subscriptionID, array $more = []): string
    {
        $answer = $this->post('/settings/billing', $more + ['action' => $action, 'subscriptionID' => $subscriptionID]);
        $this->assertSame([302, '/settings/billing'], [$answer['status'], $answer['location']], $answer['body']);
        return $this->billing();
    }

    /** Agree to a change exactly as the page offers it */
    private function change(array $c, int $tier, string $cycle): string
    {
        $page = $this->billing("?change={$tier}-{$cycle}");
        $this->assertSame(1, preg_match('/name="agreed" value="([0-9a-f]{32})"/', $page, $m), $page);
        return $this->press('change', $c['plan'], ['tier' => $tier, 'cycle' => $cycle, 'agreed' => $m[1]]);
    }

    private function changes(): array
    {
        return $this->sql('SELECT * FROM tblPlanChanges ORDER BY changeID') ?? [];
    }

    private function row(int $subscriptionID): array
    {
        return $this->sql('SELECT * FROM tblSubscriptions WHERE subscriptionID = ?', [$subscriptionID])[0];
    }

    private function job(): array
    {
        $answer = $this->http('GET', '/cron/billing?token=job-token', browser: 'job');
        $this->assertSame(200, $answer['status'], $answer['body']);
        return json_decode($answer['body'], true);
    }

    private function mails(): array
    {
        return array_column($this->sql('SELECT subject FROM tblEmailQueue ORDER BY emailID') ?? [], 'subject');
    }

    /** The change's date has come: Stripe charges the new price, and no money has been recorded yet */
    private function becomeDue(array $c, string $priceID = 'price_1', int $amount = 20000): void
    {
        $this->sql('UPDATE tblPlanChanges SET effectiveAt = UTC_TIMESTAMP() - INTERVAL 1 HOUR');
        $this->sql('UPDATE tblSubscriptions SET currentPeriodEnd = CURDATE(), nextBillingDate = CURDATE()
            WHERE subscriptionID = ?', [$c['plan']]);
        $this->there($c['id'], ['items' => ['data' => [['current_period_end' => strtotime('+1 year'),
            'price' => ['id' => $priceID, 'unit_amount' => $amount, 'currency' => 'gbp']]]]]);
    }

    private function failedMails(): string
    {
        return implode("\n", array_column($this->sql("SELECT q.bodyText FROM tblEmailQueue q JOIN tblEmailTemplates t
            ON t.templateID = q.templateID WHERE t.templateKey IN ('payment_failed', 'dunning_final_notice')") ?? [], 'bodyText'));
    }

    // ------------------------------------------------------------------ between the date and the money

    public function testAFailedFirstPaymentIsCalledByTheNewPriceAndPlan(): void
    {
        $c = $this->customer();
        $this->change($c, $this->big(), 'yearly');
        $this->becomeDue($c);
        $this->sql("UPDATE tblSubscriptions SET subscriptionStatus = 'past_due' WHERE subscriptionID = ?", [$c['plan']]);
        $this->sql("INSERT INTO tblBillingSchedule (taskType, targetType, targetID, scheduledFor, status, attempts, maxAttempts,
                metadata, createdAt) VALUES ('dunning_retry', 'subscription', ?, NOW() - INTERVAL 1 MINUTE, 'pending', 0, 3,
                '{\"attemptNumber\":4}', NOW())", [$c['plan']]);
        $this->job();
        $mail = $this->failedMails();
        // The retry e-mail and the final notice
        $this->assertSame(2, substr_count($mail, '200.00'), $mail);
        $this->assertStringContainsString('Bravo', $mail);
        $this->assertStringNotContainsString('10.00', str_replace('200.00', '', $mail));
        $this->assertStringNotContainsString('Alpha', $mail);
    }

    public function testThePageAndTheWordsToAgreeKeepThePriceWithItsPeriod(): void
    {
        $c = $this->customer();
        $this->change($c, $this->big(), 'yearly');
        $this->becomeDue($c);
        $page = $this->billing();
        $this->assertStringContainsString('£200.00 every year', $page);
        $this->assertStringNotContainsString('£200.00 every month', $page);
        $this->assertStringContainsString('is taking effect', $page);

        $page = $this->press('off', $c['plan']);
        $this->assertStringNotContainsString('has been dropped', $page);
        $this->assertStringContainsString('Turn renewal on: pay £200.00 every year', $page);
        $this->assertStringContainsString('£200.00 every year', $page);
        $this->assertStringNotContainsString('£200.00 every month', $page);
        preg_match('/name="agreed" value="([0-9a-f]{32})"/', $page, $m);
        $this->press('on', $c['plan'], ['agreed' => $m[1]]);
        $this->assertSame([(string) $this->big(), 'yearly'], array_values(array_map('strval', $this->sql(
            'SELECT tierID, billingCycle FROM tblRenewalChoices ORDER BY choiceID DESC LIMIT 1')[0])));
    }

    public function testAYearlyPlanBecomingMonthlyIsNotShownAsAYearAtTheMonthlyPrice(): void
    {
        $end = time() + 20 * 86400;
        $c = $this->customer(20, ['billingCycle' => 'yearly', 'amount' => '200.00', 'tierID' => $this->big()],
            ['items' => ['data' => [['current_period_end' => $end,
                'price' => ['id' => 'price_old', 'unit_amount' => 20000, 'currency' => 'gbp']]]]]);
        $this->change($c, $this->tier(), 'monthly');
        $this->becomeDue($c, 'price_1', 1000);
        $page = $this->billing();
        $this->assertStringContainsString('£10.00 every month', $page);
        $this->assertStringNotContainsString('£10.00 every year', $page);
    }

    public function testAPlanStoppedAfterTheNewPriceStartedStillMovesWhenThatMoneyArrives(): void
    {
        $c = $this->customer();
        $this->change($c, $this->big(), 'yearly');
        $this->becomeDue($c);
        $this->press('off', $c['plan']);
        $this->invoice($c, 'price_1', 20000, '+1 year');
        $this->assertSame([$this->big(), 'yearly'],
            [(int) $this->row($c['plan'])['tierID'], $this->row($c['plan'])['billingCycle']]);
        $this->assertNull($this->changes()[0]['problem']);
    }

    public function testKeepIsRefusedOnceTheNewPriceIsInForce(): void
    {
        $c = $this->customer();
        $this->change($c, $this->big(), 'yearly');
        $this->there($c['id'], ['items' => ['data' => [['current_period_end' => strtotime('+1 year'),
            'price' => ['id' => 'price_1', 'unit_amount' => 20000, 'currency' => 'gbp']]]]]);
        $this->assertStringContainsString('already in force', $this->press('keep', $c['plan']));
        $this->assertSame('sub_sched_1', $this->there($c['id'])['schedule'], 'the schedule is left alone');
        $this->assertSame('agreed', $this->changes()[0]['status']);
    }

    public function testANewPriceForAPeriodOfTheWrongLengthMovesNothing(): void
    {
        $c = $this->customer();
        $this->change($c, $this->big(), 'yearly');
        $this->invoice($c, 'price_1', 20000, '+1 month');
        $this->assertSame([$this->tier(), 'monthly'],
            [(int) $this->row($c['plan'])['tierID'], $this->row($c['plan'])['billingCycle']]);
        $this->assertNotNull($this->changes()[0]['problem']);

        // The page must not go on saying it is taking effect, or that no payment came
        $this->becomeDue($c);
        $page = $this->billing();
        $this->assertStringContainsString('did not match what was expected', $page);
        $this->assertStringNotContainsString('taking effect', $page);
        $this->assertStringNotContainsString('not had the first payment', $page);
    }

    public function testAStoppedPlansFailedPaymentStillNamesThePriceBeingCharged(): void
    {
        $c = $this->customer();
        $this->change($c, $this->big(), 'yearly');
        $this->becomeDue($c);
        $page = $this->press('off', $c['plan']);
        preg_match('/name="agreed" value="([0-9a-f]{32})"/', $page, $m);
        $this->press('on', $c['plan'], ['agreed' => $m[1]]);
        $this->sql("UPDATE tblSubscriptions SET subscriptionStatus = 'past_due' WHERE subscriptionID = ?", [$c['plan']]);
        $this->sql("INSERT INTO tblBillingSchedule (taskType, targetType, targetID, scheduledFor, status, attempts, maxAttempts,
                metadata, createdAt) VALUES ('dunning_retry', 'subscription', ?, NOW() - INTERVAL 1 MINUTE, 'pending', 0, 3,
                '{\"attemptNumber\":1}', NOW())", [$c['plan']]);
        $this->job();
        $mail = $this->failedMails();
        // The retry e-mail states the price, not the plan
        $this->assertStringContainsString('200.00', $mail);
    }

    public function testAReminderSentOnceTheNewPriceIsChargedNamesTheNewPlan(): void
    {
        $c = $this->customer(5);
        $this->change($c, $this->big(), 'yearly');
        $this->becomeDue($c);
        $this->job();
        $body = (string) $this->value("SELECT bodyText FROM tblEmailQueue WHERE subject LIKE '%renew%' ORDER BY emailID DESC LIMIT 1");
        $this->assertStringContainsString('£200.00 every year', $body, implode(', ', $this->mails()));
        $this->assertStringContainsString('Bravo', $body);
        // Due on the paid-to date, not on the provider's payment a year after it
        $this->assertStringContainsString('Date: ' . gmdate('j F Y'), $body);
    }

    public function testAnUnconfirmedChangeIsNotCalledBookedWhenStripeCannotBeRead(): void
    {
        $c = $this->customer();
        $this->change($c, $this->big(), 'yearly');
        $this->becomeDue($c);
        $this->sql("UPDATE tblPlanChanges SET status = 'asked', confirmedAt = NULL");
        $this->sql("UPDATE tblSubscriptions SET subscriptionStatus = 'past_due' WHERE subscriptionID = ?", [$c['plan']]);
        $this->sql("INSERT INTO tblBillingSchedule (taskType, targetType, targetID, scheduledFor, status, attempts, maxAttempts,
                metadata, createdAt) VALUES ('dunning_retry', 'subscription', ?, NOW() - INTERVAL 1 MINUTE, 'pending', 0, 3,
                '{\"attemptNumber\":1}', NOW())", [$c['plan']]);
        $this->mode('down');
        $this->job();
        $mail = $this->failedMails();
        $this->assertStringContainsString('10.00', $mail);
        $this->assertStringNotContainsString('200.00', $mail);
    }

    public function testChangingOnlyThePeriodIsWordedAsSuch(): void
    {
        $c = $this->customer(5);
        $this->change($c, $this->tier(), 'yearly');
        $this->job();
        $body = (string) $this->value("SELECT bodyText FROM tblEmailQueue WHERE subject LIKE '%renew%' ORDER BY emailID DESC LIMIT 1");
        $this->assertStringContainsString('Alpha plan changes to being paid every year', $body);
        $this->becomeDue($c, 'price_1', 10000);
        $page = $this->billing();
        $this->assertStringContainsString('the change to paying yearly is taking effect', $page);
        $this->assertStringNotContainsString('change from Alpha', $page);
    }

    public function testAnOlderInvoiceArrivingLateKeepsTheOldPlansName(): void
    {
        $c = $this->customer();
        $this->change($c, $this->big(), 'yearly');
        $this->invoice($c, 'price_1', 20000, '+1 year', 'subscription_update');
        $this->invoice($c, 'price_old', 1000, '+30 days', 'subscription_cycle', 'in_old', $c['end'] - 30 * 86400);
        $words = (string) $this->value("SELECT description FROM tblPayments WHERE transactionID IN ('in_old', 'pi_in_old')");
        $this->assertStringContainsString('SIGNula Alpha plan (monthly): ' . gmdate('j F Y', $c['end'] - 30 * 86400), $words);
    }

    public function testNothingIsBookedWhenStripesPhaseDoesNotEndOnThePaidToDate(): void
    {
        $c = $this->customer();
        $this->mode('shortphase');
        $this->assertStringContainsString('nothing has changed', $this->change($c, $this->big(), 'yearly'));
        $this->assertSame('failed', $this->changes()[0]['status']);
        $this->assertNull($this->there($c['id'])['schedule']);
        $this->assertSame([], array_filter($this->sent(), static fn (array $r): bool => isset($r[2]['phases'])));
    }

    public function testAFailedInvoiceGivenAsAnUpdateEndsThePaidTimeAtItsStart(): void
    {
        $c = $this->customer();
        $this->sql('UPDATE tblSubscriptions SET currentPeriodEnd = currentPeriodEnd + INTERVAL 5 DAY WHERE subscriptionID = ?',
            [$c['plan']]);
        $body = (string) json_encode(['id' => 'evt_f', 'type' => 'invoice.payment_failed', 'api_version' => '2025-02-24.acacia',
            'data' => ['object' => ['id' => 'in_f', 'subscription' => $c['id'], 'amount_due' => 1000, 'currency' => 'gbp',
                'billing_reason' => 'subscription_update', 'lines' => ['data' => [['type' => 'subscription', 'proration' => false,
                    'period' => ['start' => $c['end'], 'end' => strtotime('+1 month', $c['end'])]]]]]]]);
        $t = time();
        $this->assertSame(200, $this->http('POST', '/webhooks/stripe', $body, ['Content-Type: application/json',
            "Stripe-Signature: t={$t},v1=" . hash_hmac('sha256', "{$t}.{$body}", self::SECRET)])['status']);
        $this->assertSame(gmdate('Y-m-d', $c['end']), $this->row($c['plan'])['currentPeriodEnd']);
    }

    public function testAChangeNeedsARecentSignInAndNoWaitingDeletion(): void
    {
        $c = $this->customer();
        $page = $this->billing("?change={$this->big()}-yearly");
        preg_match('/name="agreed" value="([0-9a-f]{32})"/', $page, $m);
        $agree = ['action' => 'change', 'subscriptionID' => $c['plan'], 'tier' => $this->big(), 'cycle' => 'yearly',
            'agreed' => $m[1]];

        $this->sql('UPDATE tblUserSessions SET createdAt = NOW() - INTERVAL 1 DAY');
        $this->assertStringStartsWith('/login', $this->post('/settings/billing', $agree)['location']);
        $this->sql('UPDATE tblUserSessions SET createdAt = NOW()');

        $this->sql('UPDATE tblUsers SET deletionRequestedAt = NOW() WHERE userID = ?', [$c['user']]);
        $this->assertStringContainsString('due to be deleted, so the plan cannot be changed',
            $this->press('change', $c['plan'], $agree));
        $this->assertSame([], $this->sent());
        $this->assertSame([], $this->changes());
    }

    public function testNothingIsStartedWhileAnotherChangeToThePlanIsBeingMade(): void
    {
        $c = $this->customer();
        $page = $this->billing("?change={$this->big()}-yearly");
        preg_match('/name="agreed" value="([0-9a-f]{32})"/', $page, $m);
        $this->sql('SELECT GET_LOCK(?, 0)', ["signula_billing_{$c['user']}"]);
        try {
            $this->assertStringContainsString('Another change to your plan is being made', $this->press('change', $c['plan'],
                ['tier' => $this->big(), 'cycle' => 'yearly', 'agreed' => $m[1]]));
        } finally {
            $this->sql('SELECT RELEASE_LOCK(?)', ["signula_billing_{$c['user']}"]);
        }
        $this->assertSame([], $this->sent());
    }

    /** Stripe says an invoice was paid for the period starting at the paid-to date */
    private function invoice(array $c, string $priceID, int $amount, string $length, string $reason = 'subscription_cycle',
        string $id = 'in_new', ?int $start = null): void
    {
        $body = (string) json_encode(['id' => 'evt_' . bin2hex(random_bytes(6)), 'type' => 'invoice.paid',
            'api_version' => '2025-02-24.acacia', 'data' => ['object' => ['id' => $id, 'subscription' => $c['id'],
                'amount_paid' => $amount, 'currency' => 'gbp', 'payment_intent' => "pi_{$id}", 'billing_reason' => $reason,
                'lines' => ['data' => [['type' => 'subscription', 'proration' => false, 'price' => ['id' => $priceID],
                    'period' => ['start' => $start ?? $c['end'], 'end' => strtotime($length, $start ?? $c['end'])]]]]]]]);
        $t = time();
        $answer = $this->http('POST', '/webhooks/stripe', $body, ['Content-Type: application/json',
            "Stripe-Signature: t={$t},v1=" . hash_hmac('sha256', "{$t}.{$body}", self::SECRET)]);
        $this->assertSame(200, $answer['status'], $answer['body']);
    }

    // ------------------------------------------------------------------ booking and undoing

    public function testMonthlyToYearlyIsBookedForThePaidToDateAndCanBeUndone(): void
    {
        $c = $this->customer();
        $this->assertStringContainsString('?change=1', $this->billing());
        $list = $this->billing('?change=1');
        foreach (['Alpha, £100.00 a year', 'Bravo, £20.00 a month', 'Bravo, £200.00 a year'] as $words) {
            $this->assertStringContainsString($words, $list);
        }
        $this->assertStringNotContainsString('Alpha, £10.00 a month<', $list);
        $date = gmdate('j F Y', $c['end']);
        $confirm = $this->billing("?change={$this->big()}-yearly");
        foreach (["Change to Bravo, yearly: pay £200.00 on {$date}, then every year", 'one-year term',
            'Nothing is taken today'] as $words) {
            $this->assertStringContainsString($words, $confirm);
        }
        $this->assertSame([], $this->sent(), 'looking changes nothing at Stripe');

        $page = $this->change($c, $this->big(), 'yearly');
        $this->assertStringContainsString("Alpha, £10.00 a month, until {$date}. Then Bravo, £200.00 a year.", $page);
        $this->assertSame(['/v1/prices', '/v1/subscription_schedules', '/v1/subscription_schedules/sub_sched_1'],
            array_column($this->sent(), 1));
        $this->assertSame(['from_subscription' => $c['id']], $this->sent()[1][2]);
        $phases = $this->sent()[2][2]['phases'];
        $this->assertSame(['none', 'phase_start', '1', 'price_1', 'pm_card', 'pm_card', 'release'], [
            $this->sent()[2][2]['proration_behavior'], $phases[1]['billing_cycle_anchor'], $phases[1]['iterations'],
            $phases[1]['items'][0]['price'], $phases[0]['default_payment_method'], $phases[1]['default_payment_method'],
            $this->sent()[2][2]['end_behavior']]);
        // Neither phase is pro rata, no discount carries over, and the old one ends on the paid-to date
        $this->assertSame(['none', 'none', '', $c['end']], [$phases[0]['proration_behavior'],
            $phases[1]['proration_behavior'], $phases[1]['discounts'], (int) $phases[0]['end_date']]);
        $change = $this->changes()[0];
        $this->assertSame(['agreed', 'yearly', '200.00', gmdate('Y-m-d H:i:s', $c['end'])],
            [$change['status'], $change['toCycle'], $change['price'], $change['effectiveAt']]);
        // Our plan is untouched until money is taken
        $this->assertSame([$this->tier(), 'monthly', '10.00'],
            [(int) $this->row($c['plan'])['tierID'], $this->row($c['plan'])['billingCycle'], $this->row($c['plan'])['amount']]);
        $this->assertSame(['Your change of plan is booked - SIGNula'], $this->mails());
        $this->assertStringContainsString('already waiting',
            $this->press('change', $c['plan'], ['tier' => $this->big(), 'cycle' => 'monthly', 'agreed' => 'x']));

        $page = $this->press('keep', $c['plan']);
        $this->assertStringContainsString('You keep the Alpha plan', $page);
        $this->assertNull($this->there($c['id'])['schedule']);
        $this->assertSame('undone', $this->changes()[0]['status']);
    }

    public function testTheSamePeriodKeepsTheBillingDayAndAYearlyPlanCanBecomeMonthly(): void
    {
        $c = $this->customer();
        $this->change($c, $this->big(), 'monthly');
        $this->assertArrayNotHasKey('billing_cycle_anchor', $this->sent('sub_sched_1')[0][2]['phases'][1]);

        $y = $this->customer(20, ['billingCycle' => 'yearly', 'amount' => '200.00', 'tierID' => $this->big()],
            ['items' => ['data' => [['current_period_end' => time() + 20 * 86400,
                'price' => ['id' => 'price_old', 'unit_amount' => 20000, 'currency' => 'gbp']]]]]);
        // The paid-to date has to be the one Stripe holds
        $this->sql('UPDATE tblSubscriptions SET currentPeriodEnd = ? WHERE subscriptionID = ?',
            [gmdate('Y-m-d', $this->there($y['id'])['items']['data'][0]['current_period_end']), $y['plan']]);
        $this->assertStringContainsString('Then Alpha, £10.00 a month.', $this->change($y, $this->tier(), 'monthly'));
    }

    public function testAPlanOffSaleCanStillChangeHowOftenItIsPaid(): void
    {
        $this->customer();
        $this->sql('UPDATE tblSubscriptionTiers SET isActive = 0 WHERE tierID = ?', [$this->tier()]);
        try {
            $page = $this->billing('?change=1');
            $this->assertStringContainsString("?change={$this->tier()}-yearly", $page);
            $this->assertStringNotContainsString("?change={$this->tier()}-monthly", $page);
            $this->assertStringContainsString("?change={$this->big()}-monthly", $page);
        } finally {
            $this->sql('UPDATE tblSubscriptionTiers SET isActive = 1 WHERE tierID = ?', [$this->tier()]);
        }
    }

    public function testWhatCannotBeChanged(): void
    {
        $trial = $this->customer(20, ['subscriptionStatus' => 'trial']);
        $this->assertStringNotContainsString('?change=1', $this->billing());
        $this->assertStringContainsString('A free trial has to end first', $this->billing('?change=1'));

        $soon = $this->customer(1);
        $this->assertStringContainsString('less than 2 days away', $this->billing('?change=1'));

        $c = $this->customer();
        $this->assertStringContainsString('did not match',
            $this->press('change', $c['plan'], ['tier' => $this->big(), 'cycle' => 'monthly', 'agreed' => str_repeat('0', 32)]));
        // Someone else's plan, and a form without its token
        $this->assertStringContainsString('There is no such plan',
            $this->press('change', $soon['plan'], ['tier' => $this->big(), 'cycle' => 'monthly', 'agreed' => 'x']));
        $this->http('POST', '/settings/billing', ['action' => 'change', 'subscriptionID' => $c['plan'],
            'tier' => $this->big(), 'cycle' => 'monthly']);
        // The price on sale moves after the words were shown
        $page = $this->billing("?change={$this->big()}-monthly");
        preg_match('/name="agreed" value="([0-9a-f]{32})"/', $page, $m);
        $this->sql('UPDATE tblSubscriptionTiers SET monthlyPrice = 21 WHERE tierID = ?', [$this->big()]);
        $this->assertStringContainsString('did not match',
            $this->press('change', $c['plan'], ['tier' => $this->big(), 'cycle' => 'monthly', 'agreed' => $m[1]]));
        $this->sql('UPDATE tblSubscriptionTiers SET monthlyPrice = 20 WHERE tierID = ?', [$this->big()]);
        $this->assertSame([], $this->sent());
        $this->assertSame([], $this->changes());
    }

    public static function lostAnswers(): array
    {
        // call whose answer is lost, what the job then makes of it
        return [['price', 'failed'], ['schedule', 'failed'], ['phases', null]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('lostAnswers')]
    public function testALostAnswerIsNeverCalledBookedUnlessStripeShowsIt(string $call, ?string $later): void
    {
        $c = $this->customer();
        $this->mode("lost:{$call}");
        $page = $this->change($c, $this->big(), 'yearly');
        if ($later === null) {
            // Read back, so it is known to be there
            $this->assertStringContainsString('is booked', $page);
            $this->assertSame('agreed', $this->changes()[0]['status']);
            return;
        }
        $this->assertStringContainsString('cannot tell yet', $page);
        $this->assertStringContainsString('has not confirmed this change', $page);
        $this->assertSame('asked', $this->changes()[0]['status']);
        $this->mode('');
        $this->sql('UPDATE tblPlanChanges SET askedAt = UTC_TIMESTAMP() - INTERVAL 1 HOUR');
        $this->job();
        $this->assertSame($later, $this->changes()[0]['status']);
        $this->assertNull($this->there($c['id'])['schedule']);
        $this->assertContains('Your change of plan was not made - SIGNula', $this->mails());
    }

    public function testARefusalLeavesNothingBehind(): void
    {
        $c = $this->customer();
        $this->mode('refuse:phases');
        $this->assertStringContainsString('nothing has changed', $this->change($c, $this->big(), 'yearly'));
        $this->assertSame('failed', $this->changes()[0]['status']);
        $this->assertNull($this->there($c['id'])['schedule']);
    }

    // ------------------------------------------------------------------ stopping

    public static function stops(): array
    {
        return [['off'], ['cancel']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('stops')]
    public function testStoppingWorksWithAChangeBooked(string $action): void
    {
        $c = $this->customer();
        $this->change($c, $this->big(), 'yearly');
        $page = $this->press($action, $c['plan']);
        $this->assertStringContainsString('has been dropped', $page);
        $there = $this->there($c['id']);
        $this->assertNull($there['schedule']);
        $this->assertTrue($action === 'off' ? $there['cancel_at_period_end'] : $there['status'] === 'canceled');
        $this->assertSame('undone', $this->changes()[0]['status']);
        $this->assertSame([0, null], [(int) $this->row($c['plan'])['autoRenew'], $this->row($c['plan'])['providerStopAsked']]);
    }

    public function testAStopStillHappensWhenStripeWillNotReleaseTheChange(): void
    {
        $c = $this->customer();
        $this->change($c, $this->big(), 'yearly');
        $this->mode('refuse:release');
        $this->assertStringContainsString('may still be taken', $this->press('off', $c['plan']));
        $this->assertNull($this->row($c['plan'])['providerStoppedAt']);
        for ($i = 0; $i < 3; $i++) {
            $this->sql('UPDATE tblSubscriptions SET providerStopTriedAt = UTC_TIMESTAMP() - INTERVAL 1 DAY');
            $this->job();
        }
        $this->assertSame('canceled', $this->there($c['id'])['status']);
        $this->assertNotNull($this->row($c['plan'])['providerStoppedAt']);
    }

    // ------------------------------------------------------------------ the money

    public function testTheFirstPaymentAtTheNewPriceMovesThePlan(): void
    {
        $c = $this->customer(20, ['createdAt' => gmdate('Y-m-d H:i:s', time() - 28 * 86400)]);
        $this->change($c, $this->big(), 'yearly');
        $this->invoice($c, 'price_1', 20000, '+1 year', 'subscription_update');
        $this->invoice($c, 'price_1', 20000, '+1 year', 'subscription_update');
        $plan = $this->row($c['plan']);
        $this->assertSame([$this->big(), 'yearly', '200.00', gmdate('Y-m-d', strtotime('+1 year', $c['end']))],
            [(int) $plan['tierID'], $plan['billingCycle'], $plan['amount'], $plan['currentPeriodEnd']]);
        $payments = $this->sql('SELECT paymentID, amount, description FROM tblPayments');
        $this->assertCount(1, $payments);
        $this->assertStringContainsString('Bravo', $payments[0]['description']);
        $change = $this->changes()[0];
        $this->assertSame(['applied', $payments[0]['paymentID']], [$change['status'], $change['paymentID']]);
        $this->job();
        $this->assertNull($this->there($c['id'])['schedule'], 'the finished schedule is let go');
        // A new 14 days to withdraw, although bought less than 30 days before
        $page = $this->billing();
        $this->assertStringContainsString('You can withdraw from your Bravo contract', $page);
        $this->assertStringContainsString('you do not go back',
            $this->http('GET', "/settings/withdraw?plan={$c['plan']}")['body']);
        $this->assertContains('cooling_off', array_column($this->sql('SELECT kind FROM tblPlanNotices'), 'kind'));
    }

    public function testTheOldPriceTakenAfterTheDateRenewsTheOldPlan(): void
    {
        $c = $this->customer();
        $this->change($c, $this->big(), 'yearly');
        $this->invoice($c, 'price_old', 1000, '+1 month');
        $plan = $this->row($c['plan']);
        $this->assertSame([$this->tier(), 'monthly', '10.00'], [(int) $plan['tierID'], $plan['billingCycle'], $plan['amount']]);
        $this->assertSame('failed', $this->changes()[0]['status']);
        $this->assertContains('Your change of plan was not made - SIGNula', $this->mails());
    }

    public function testANewPriceNobodyIsWaitingForIsRecordedAndShownForAPerson(): void
    {
        $c = $this->customer();
        $this->change($c, $this->big(), 'yearly');
        $this->press('keep', $c['plan']);
        $this->invoice($c, 'price_1', 20000, '+1 year');
        $this->assertSame([$this->tier(), '10.00'], [(int) $this->row($c['plan'])['tierID'], $this->row($c['plan'])['amount']]);
        $this->assertSame('200.00', $this->value('SELECT amount FROM tblPayments'));
        $this->assertNotNull($this->changes()[0]['problem']);
    }

    public function testTheReminderNamesTheNewPrice(): void
    {
        $c = $this->customer(5);
        $this->change($c, $this->big(), 'yearly');
        $this->job();
        $body = (string) $this->value("SELECT bodyText FROM tblEmailQueue WHERE subject LIKE '%renew%' ORDER BY emailID DESC LIMIT 1");
        $this->assertStringContainsString('Bravo', $body, implode(', ', $this->mails()));
        $this->assertStringContainsString('£200.00 every year', $body);
    }
}
