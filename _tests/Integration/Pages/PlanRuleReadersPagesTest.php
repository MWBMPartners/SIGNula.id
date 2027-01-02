<?php
/**
 * 🧪 The pages and classes that ask SubscriptionRenewals whether a plan still
 * stands (#220): admin APIs, usage, the user's own cancel.
 *
 * @package SIGNula\Tests\Integration\Pages
 */

namespace SIGNula\Tests\Integration\Pages;

require_once __DIR__ . DIRECTORY_SEPARATOR . 'PageTestCase.php';

requireSource('private_html/utils/ActivityLogger.php');
requireSource('private_html/utils/ErrorLogger.php');
requireSource('private_html/payments/InvalidSubscriptionTransitionException.php');
requireSource('private_html/payments/SubscriptionStateMachine.php');
requireSource('private_html/payments/SubscriptionRenewals.php');
requireSource('private_html/payments/PaymentManager.php');
requireSource('private_html/payments/UsageTracker.php');

class PlanRuleReadersPagesTest extends PageTestCase
{
    protected array $truncateTables = ['tblUsers', 'tblUserSessions', 'tblSubscriptions', 'tblActivityLog', 'tblRateLimits'];

    private array $tiers = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->db->query("SET time_zone = '+00:00'");
    }

    protected function tearDown(): void
    {
        $this->sql('DELETE FROM tblSubscriptions');
        foreach ($this->tiers as $tier) {
            $this->sql('DELETE FROM tblSubscriptionTiers WHERE tierID = ?', [$tier]);
        }
        $this->tiers = [];
        parent::tearDown();
    }

    private function tier(string $name): int
    {
        return $this->tiers[] = $this->insertRecord('tblSubscriptionTiers', [
            'tierName' => $name, 'tierSlug' => 'rr-' . bin2hex(random_bytes(4)),
            'monthlyPrice' => 10.00, 'yearlyPrice' => 100.00, 'currency' => 'GBP', 'features' => '[]', 'isActive' => 1,
        ]);
    }

    /** A non-renewing plan whose period ends $end days from today */
    private function plan(int $end, ?int $userID = null, ?int $tier = null, string $status = 'active'): array
    {
        $userID ??= $this->user()['userID'];
        $day = static fn (int $d): string => gmdate('Y-m-d', time() + $d * 86400);
        $id = $this->insertRecord('tblSubscriptions', [
            'userID' => $userID, 'tierID' => $tier ?? $this->tier('Reader plan'), 'subscriptionStatus' => $status,
            'billingCycle' => 'monthly', 'amount' => 10.00, 'currency' => 'GBP', 'paymentMethod' => 'manual',
            'startDate' => $day($end - 30), 'currentPeriodStart' => $day($end - 30), 'currentPeriodEnd' => $day($end),
            'nextBillingDate' => $day($end), 'autoRenew' => 0,
        ]);
        return ['userID' => $userID, 'subscriptionID' => $id];
    }

    private function statusOf(int $id): string
    {
        return $this->value('SELECT subscriptionStatus FROM tblSubscriptions WHERE subscriptionID = ?', [$id]);
    }

    private function admin(string $path, array $body): array
    {
        $this->login((int) $this->user(['isSuperAdmin' => 1])['userID'], 'admin');
        $token = $this->http('GET', '/__csrf', browser: 'admin')['body'];
        $response = $this->http('POST', $path, (string) json_encode($body + ['csrf_token' => $token]),
            ['Content-Type: application/json'], 'admin');
        return [$response['status'], json_decode($response['body'], true) ?? ['raw' => $response['body']]];
    }

    public function testAnAdministratorCannotSetAnOverPlanActive(): void
    {
        $over = $this->plan(-3, status: 'cancelled');
        $path = '/admin/api/payment-actions.php';
        [$status, $answer] = $this->admin($path, ['action' => 'update_subscription_status',
            'subscriptionID' => $over['subscriptionID'], 'status' => 'active']);
        $this->assertSame(400, $status, json_encode($answer));
        $this->assertStringContainsString('paid time is over', $answer['message']);
        $this->assertSame('cancelled', $this->statusOf($over['subscriptionID']));

        $running = $this->plan(5, status: 'cancelled');
        $this->sql('UPDATE tblSubscriptions SET cancellationReason = ? WHERE subscriptionID = ?',
            [\SubscriptionRenewals::ENDED_REASON, $running['subscriptionID']]);
        [$status, $answer] = $this->admin($path, ['action' => 'update_subscription_status',
            'subscriptionID' => $running['subscriptionID'], 'status' => 'active']);
        $this->assertSame(200, $status, json_encode($answer));
        $this->assertSame('active', $this->statusOf($running['subscriptionID']));
        $this->assertNull($this->value('SELECT cancellationReason FROM tblSubscriptions WHERE subscriptionID = ?',
            [$running['subscriptionID']]));
    }

    public function testARefusedActivationKeepsTheMarkForALatePayment(): void
    {
        $over = $this->plan(-20, status: 'expired');
        $this->sql('UPDATE tblSubscriptions SET cancellationReason = ? WHERE subscriptionID = ?',
            [\SubscriptionRenewals::ENDED_REASON, $over['subscriptionID']]);
        [$status] = $this->admin('/admin/api/payment-actions.php', ['action' => 'update_subscription_status',
            'subscriptionID' => $over['subscriptionID'], 'status' => 'active']);
        $this->assertSame(400, $status);
        $this->assertSame(\SubscriptionRenewals::ENDED_REASON,
            $this->value('SELECT cancellationReason FROM tblSubscriptions WHERE subscriptionID = ?', [$over['subscriptionID']]));
    }

    public function testEndingAPlanByHandDatesItToday(): void
    {
        $path = '/admin/api/payment-actions.php';
        $end = fn (int $id): ?string => $this->value('SELECT endDate FROM tblSubscriptions WHERE subscriptionID = ?', [$id]);
        $set = function (int $id, string $status) use ($path): void {
            [$code, $answer] = $this->admin($path, ['action' => 'update_subscription_status', 'subscriptionID' => $id, 'status' => $status]);
            $this->assertSame(200, $code, json_encode($answer));
        };
        foreach (['cancelled', 'expired'] as $status) {
            $plan = $this->plan(5);
            // Cancelled at the period end: a later date is already there
            $this->sql('UPDATE tblSubscriptions SET endDate = currentPeriodEnd WHERE subscriptionID = ?', [$plan['subscriptionID']]);
            $set($plan['subscriptionID'], $status);
            $this->assertSame(gmdate('Y-m-d'), $end($plan['subscriptionID']), $status);
        }
        // Already ended: its date stays
        $old = $this->plan(-50, status: 'expired');
        $this->sql("UPDATE tblSubscriptions SET endDate = '2020-01-01' WHERE subscriptionID = ?", [$old['subscriptionID']]);
        $set($old['subscriptionID'], 'cancelled');
        $this->assertSame('2020-01-01', $end($old['subscriptionID']));

        $back = $this->plan(5, status: 'cancelled');
        $this->sql("UPDATE tblSubscriptions SET endDate = CURDATE() WHERE subscriptionID = ?", [$back['subscriptionID']]);
        $set($back['subscriptionID'], 'active');
        $this->assertNull($end($back['subscriptionID']));
    }

    public function testTheAdminPaymentApiEndsOverduePlansFirst(): void
    {
        $over = $this->plan(-3);
        $this->login((int) $this->user(['isSuperAdmin' => 1])['userID']);
        $this->http('GET', '/admin/api/payment-actions.php?action=subscriptions');
        $this->assertSame('expired', $this->statusOf($over['subscriptionID']));
    }

    public function testUpcomingRenewalsCountOnlyRunningRenewingPlans(): void
    {
        foreach ([[5, 1], [5, 0], [-20, 1]] as [$end, $renews]) {
            $plan = $this->plan($end);
            $this->sql('UPDATE tblSubscriptions SET autoRenew = ?, nextBillingDate = CURDATE() + INTERVAL 3 DAY
                WHERE subscriptionID = ?', [$renews, $plan['subscriptionID']]);
        }
        $this->login((int) $this->user(['isSuperAdmin' => 1])['userID']);
        $body = $this->http('GET', '/admin/api/billing-schedule-actions.php?action=get_billing_stats')['body'];
        $this->assertSame(1, json_decode($body, true)['data']['upcomingRenewals'] ?? null, $body);
    }

    public function testATierWithOnlyOverPlansCanBeDeleted(): void
    {
        $held = $this->tier('Held');
        $this->plan(5, tier: $held);
        $left = $this->tier('Left behind');
        $this->plan(-3, tier: $left);
        $path = '/admin/api/tier-actions.php';

        // and says why it refused
        [$status, $answer] = $this->admin($path, ['action' => 'delete_tier', 'tierID' => $held]);
        $this->assertSame(422, $status, json_encode($answer));
        $this->assertStringContainsString('running subscription', (string) ($answer['message'] ?? ''));
        [$status, $answer] = $this->admin($path, ['action' => 'delete_tier', 'tierID' => $left]);
        $this->assertSame(200, $status, json_encode($answer));
        $this->assertSame(0, (int) $this->value('SELECT isActive FROM tblSubscriptionTiers WHERE tierID = ?', [$left]));
        $this->assertSame(1, (int) $this->value('SELECT isActive FROM tblSubscriptionTiers WHERE tierID = ?', [$held]));
    }

    public function testTheUsagePageShowsOnlyARunningPlan(): void
    {
        foreach ([[5, true], [-3, false]] as [$end, $shown]) {
            $plan = $this->plan($end, tier: $this->tier("UsagePlanName{$end}"));
            $this->login($plan['userID'], "u{$end}");
            $body = $this->http('GET', '/settings/usage.php', browser: "u{$end}")['body'];
            $this->assertStringContainsString('</html>', $body);
            $this->assertSame($shown, !str_contains($body, 'No Active Subscription</h4>'), "ends in {$end} days");
        }
    }

    public function testTheUsageBillingPeriodFollowsOnlyARunningPlan(): void
    {
        $running = $this->plan(5);
        $this->assertStringStartsWith(gmdate('Y-m-d', time() + 5 * 86400 - 86400),
            (string) \UsageTracker::getBillingPeriod($running['userID'])['end']);

        $over = $this->plan(-3);
        $this->assertStringStartsWith(date('Y-m-t'), (string) \UsageTracker::getBillingPeriod($over['userID'])['end']);
    }

    public function testTheUsageApiFindsOnlyARunningPlan(): void
    {
        requireSource('private_html/api/BaseController.php');
        requireSource('private_html/api/controllers/UsageController.php');
        $class = new \ReflectionClass(\UsageController::class);
        $find = $class->getMethod('getActiveSubscription');
        $controller = $class->newInstanceWithoutConstructor();

        $running = $this->plan(5);
        $this->assertSame($running['subscriptionID'], (int) $find->invoke($controller, $running['userID'])['subscriptionID']);
        $this->assertNull($find->invoke($controller, $this->plan(-3)['userID']));
    }

    public function testAPersonCanCancelOnlyARunningPlan(): void
    {
        $running = $this->plan(5);
        $this->assertTrue(\PaymentManager::cancelSubscription($running['subscriptionID'], $running['userID'])['success']);
        $over = $this->plan(-3);
        $this->assertFalse(\PaymentManager::cancelSubscription($over['subscriptionID'], $over['userID'])['success']);
        $this->assertSame('active', $this->statusOf($over['subscriptionID']));
    }
}
