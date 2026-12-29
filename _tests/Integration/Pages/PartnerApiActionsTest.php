<?php
/**
 * 🧪 Partner admin API: discount, tier, usage, earnings and payment settings
 * actions run, record what was done, and stay inside the partner.
 *
 * @package SIGNula\Tests\Integration\Pages
 */

namespace SIGNula\Tests\Integration\Pages;

require_once __DIR__ . '/PageTestCase.php';

class PartnerApiActionsTest extends PageTestCase
{
    private int $partnerID;

    protected function setUp(): void
    {
        $this->truncateTables = array_merge($this->truncateTables, [
            'tblPartners', 'tblPartnerTeamMembers', 'tblPartnerSubscriptionTiers', 'tblUsageMetrics',
            'tblUsageRates', 'tblUsageBillingSummary', 'tblPartnerPaymentConfig', 'tblSubscriptions',
            'tblWebhookDeliveries', 'tblWebhookEndpoints',
        ]);
        parent::setUp();
        $this->partnerID = $this->partner('One');
        $userID = $this->user()['userID'];
        $this->insertRecord('tblPartnerTeamMembers', [
            'partnerID' => $this->partnerID, 'userID' => $userID, 'role' => 'root-admin', 'status' => 'active',
        ]);
        $this->login($userID);
    }

    private function partner(string $name): int
    {
        return $this->insertRecord('tblPartners', ['partnerName' => $name, 'partnerEmail' => strtolower($name) . '@example.com']);
    }

    private function get(string $file, string $query): array
    {
        return $this->http('GET', "/partners/api/{$file}?{$query}&partnerID={$this->partnerID}");
    }

    private function send(string $file, array $fields): array
    {
        $token = $this->http('GET', '/__csrf')['body'];
        return $this->http('POST', "/partners/api/{$file}", (string) json_encode(
            $fields + ['partnerID' => $this->partnerID, 'csrf_token' => $token]
        ), ['Content-Type: application/json']);
    }

    private function ok(array $answer): array
    {
        $this->assertSame(200, $answer['status'], $answer['body']);
        $data = json_decode($answer['body'], true);
        $this->assertTrue($data['success'] ?? false, $answer['body']);
        return $data;
    }

    private function recorded(string $type): int
    {
        return (int) $this->value("SELECT COUNT(*) FROM tblActivityLog WHERE activityType = ? AND activityCategory = 'organization'", [$type]);
    }

    public function testTiers(): void
    {
        foreach (['basic', 'pro'] as $slug) {
            $this->ok($this->send('tier-actions', ['action' => 'create_tier',
                'tierData' => ['tierName' => ucfirst($slug), 'tierSlug' => $slug, 'monthlyPrice' => 5]]));
        }
        $this->assertSame(2, $this->recorded('partner_tier_created'));
        $data = $this->ok($this->get('tier-actions', 'action=get_tiers'))['data'];
        $this->assertCount(2, $data, json_encode($data));
        $id = (int) $this->value("SELECT tierID FROM tblPartnerSubscriptionTiers WHERE tierSlug = 'pro'");
        $this->ok($this->get('tier-actions', "action=get_tier&tierID={$id}"));
        $this->ok($this->send('tier-actions', ['action' => 'update_tier', 'tierID' => $id, 'tierData' => ['tierName' => 'Plus']]));
        $this->ok($this->send('tier-actions', ['action' => 'delete_tier', 'tierID' => $id]));
        $this->ok($this->send('tier-actions', ['action' => 'activate_tier', 'tierID' => $id]));
        $this->ok($this->send('tier-actions', ['action' => 'set_default', 'tierID' => $id]));
    }

    public function testUsage(): void
    {
        $tier = $this->insertRecord('tblPartnerSubscriptionTiers', [
            'partnerID' => $this->partnerID, 'tierName' => 'Basic', 'tierSlug' => 'basic', 'features' => '[]',
        ]);
        $this->ok($this->send('usage-actions', ['action' => 'create_metric', 'metricCode' => 'calls', 'metricName' => 'Calls']));
        $metric = (int) $this->value("SELECT metricID FROM tblUsageMetrics WHERE metricCode = 'calls'");
        $this->ok($this->send('usage-actions', ['action' => 'update_metric', 'metricID' => $metric, 'metricName' => 'API calls']));
        $this->ok($this->send('usage-actions', ['action' => 'create_rate', 'metricID' => $metric, 'tierID' => $tier,
            'ratePerUnit' => 0.01, 'effectiveFrom' => '2026-01-01']));
        $rate = (int) $this->value('SELECT rateID FROM tblUsageRates WHERE metricID = ?', [$metric]);
        $this->assertSame('2026-01-01', $this->value('SELECT effectiveFrom FROM tblUsageRates WHERE rateID = ?', [$rate]));
        $this->ok($this->send('usage-actions', ['action' => 'update_rate', 'rateID' => $rate, 'ratePerUnit' => 0.02]));
        foreach (['get_metrics', 'get_rates', 'get_customer_usage', 'get_customer_summaries', 'get_stats'] as $action) {
            $this->ok($this->get('usage-actions', "action={$action}"));
        }
        $this->ok($this->send('usage-actions', ['action' => 'delete_rate', 'rateID' => $rate]));
        $this->ok($this->send('usage-actions', ['action' => 'delete_metric', 'metricID' => $metric]));
        $this->assertSame(1, $this->recorded('partner_usage_metric_created'));
        $this->assertSame(1, $this->recorded('partner_usage_rate_deactivated'));
    }

    private function subscription(int $userID): int
    {
        return $this->insertRecord('tblSubscriptions', [
            'userID' => $userID, 'tierID' => 1, 'subscriptionStatus' => 'active', 'billingCycle' => 'monthly',
            'amount' => '10.00', 'currency' => 'GBP', 'startDate' => '2026-01-01',
            'currentPeriodStart' => '2026-01-01', 'currentPeriodEnd' => '2026-02-01',
        ]);
    }

    public function testWebhooks(): void
    {
        $this->sql("UPDATE tblSettings SET settingValue = '1' WHERE settingKey = 'webhook.enabled'");
        try {
            $made = $this->ok($this->send('webhook-actions', ['action' => 'create',
                'url' => 'https://hooks.partner.invalid/in', 'events' => ['payment.completed']]));
            $id = $made['endpointID'];
            $this->assertSame(0, $this->ok($this->send('webhook-actions', ['action' => 'test', 'endpointID' => $id]))['dispatched']);
            $this->assertCount(1, $this->ok($this->get('webhook-actions', "action=deliveries&endpointID={$id}"))['data']);
            foreach (['list', 'stats'] as $action) {
                $this->ok($this->get('webhook-actions', "action={$action}"));
            }
            $this->assertSame(405, $this->get('webhook-actions', "action=delete&endpointID={$id}")['status']);
            $page = $this->http('GET', "/partners/admin/webhooks/index.php?partner={$this->partnerID}");
            $this->assertSame(200, $page['status'], $page['body']);
        } finally {
            $this->sql("UPDATE tblSettings SET settingValue = '0' WHERE settingKey = 'webhook.enabled'");
        }
    }

    public function testSummariesOfOthersAreRefused(): void
    {
        $customer = $this->user()['userID'];
        foreach ([null, $this->partner('Two')] as $owner) {
            $summary = $this->insertRecord('tblUsageBillingSummary', [
                'subscriptionID' => $this->subscription($customer), 'userID' => $customer, 'partnerID' => $owner,
                'billingPeriodStart' => '2026-01-01', 'billingPeriodEnd' => '2026-01-31',
                'billingMode' => 'usage', 'lineItems' => '[]',
            ]);
            $this->assertSame(403, $this->get('usage-actions', "action=get_summary_detail&summaryID={$summary}")['status']);
        }
        $mine = $this->insertRecord('tblUsageBillingSummary', [
            'subscriptionID' => $this->subscription($customer), 'userID' => $customer, 'partnerID' => $this->partnerID,
            'billingPeriodStart' => '2026-02-01', 'billingPeriodEnd' => '2026-02-28',
                'billingMode' => 'usage', 'lineItems' => '[]',
        ]);
        $this->ok($this->get('usage-actions', "action=get_summary_detail&summaryID={$mine}"));
    }

    public function testChangesNeedAPost(): void
    {
        foreach (['discount-actions' => 'toggle_discount', 'tier-actions' => 'delete_tier', 'usage-actions' => 'delete_metric',
            'earnings-actions' => 'save_payout_preferences', 'payment-config-actions' => 'save_config'] as $file => $action) {
            $this->assertSame(405, $this->get($file, "action={$action}&metricID=1&tierID=1")['status'], $file);
        }
    }

    public function testDiscountAssignEarningsAndPaymentSettings(): void
    {
        // These reach the database; several still name columns it does not have
        $this->assertNotSame(500, $this->get('discount-actions', 'action=get_discounts')['status']);
        $this->ok($this->get('earnings-actions', 'action=get_monthly_revenue'));
        $this->ok($this->get('earnings-actions', 'action=get_earnings_summary'));
        $this->ok($this->send('payment-config-actions', ['action' => 'save_config', 'provider' => 'stripe',
            'usesOwnKeys' => true, 'apiSecret' => 'sk_test_not_real', 'mode' => 'sandbox']));
        $this->assertSame(1, $this->recorded('partner_payment_config_saved'));
        $this->assertStringNotContainsString('sk_test_not_real', $this->get('payment-config-actions', 'action=get_configs')['body']);
        $this->assertStringNotContainsString('sk_test_not_real', (string) $this->value('SELECT apiSecret FROM tblPartnerPaymentConfig'));
    }

    public function testAnotherPartnersDataCannotBeReached(): void
    {
        $mine = $this->partnerID;
        $other = $this->partner('Other');
        $tier = $this->insertRecord('tblPartnerSubscriptionTiers', [
            'partnerID' => $other, 'tierName' => 'Theirs', 'tierSlug' => 'theirs', 'features' => '[]',
        ]);
        $endpoint = $this->insertRecord('tblWebhookEndpoints', [
            'partnerID' => $other, 'url' => 'https://theirs.partner.invalid/in', 'secret' => 'x',
            'events' => '["payment.completed"]',
        ]);
        $snapshot = fn (): array => [
            $this->sql('SELECT * FROM tblPartnerSubscriptionTiers'), $this->sql('SELECT * FROM tblUsageMetrics'),
            $this->sql('SELECT * FROM tblWebhookEndpoints'), $this->sql('SELECT * FROM tblWebhookDeliveries'),
        ];
        $before = $snapshot();
        $this->partnerID = $other;
        $this->sql("UPDATE tblSettings SET settingValue = '1' WHERE settingKey = 'webhook.enabled'");

        try {
            $refused = function (string $file, string $action, array $fields = [], bool $post = true): void {
                $answer = $post
                    ? $this->send($file, ['action' => $action] + $fields)
                    : $this->get($file, http_build_query(['action' => $action] + $fields));
                $this->assertContains($answer['status'], [400, 403], "{$file} {$action}: {$answer['body']}");
                $this->assertMatchesRegularExpression('/admin access|access denied/i', $answer['body'], "{$file} {$action}");
            };

            $refused('tier-actions', 'get_tiers', [], false);
            $refused('tier-actions', 'get_tier', ['tierID' => $tier], false);
            $refused('tier-actions', 'create_tier', ['tierData' => ['tierName' => 'New', 'tierSlug' => 'new', 'monthlyPrice' => 1]]);
            $refused('tier-actions', 'update_tier', ['tierID' => $tier, 'tierData' => ['tierName' => 'Taken']]);
            $refused('tier-actions', 'delete_tier', ['tierID' => $tier]);
            $refused('tier-actions', 'activate_tier', ['tierID' => $tier]);
            $refused('tier-actions', 'set_default', ['tierID' => $tier]);
            $refused('usage-actions', 'get_metrics', [], false);
            $refused('usage-actions', 'create_metric', ['metricCode' => 'theirs', 'metricName' => 'Theirs']);
            $refused('webhook-actions', 'list', [], false);
            $refused('webhook-actions', 'create', ['url' => 'https://mine.partner.invalid/in', 'events' => ['payment.completed']]);
            $refused('webhook-actions', 'update', ['endpointID' => $endpoint, 'url' => 'https://mine.partner.invalid/in']);
            $refused('webhook-actions', 'delete', ['endpointID' => $endpoint]);
            $refused('webhook-actions', 'regenerate_secret', ['endpointID' => $endpoint]);
            $refused('webhook-actions', 'test', ['endpointID' => $endpoint]);
            $refused('webhook-actions', 'deliveries', ['endpointID' => $endpoint], false);
            $refused('webhook-actions', 'stats', [], false);
            $this->assertSame($before, $snapshot());
        } finally {
            $this->sql("UPDATE tblSettings SET settingValue = '0' WHERE settingKey = 'webhook.enabled'");
            $this->partnerID = $mine;
        }
    }
}
