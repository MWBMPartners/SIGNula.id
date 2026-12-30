<?php
/**
 * 🧪 The two scheduled jobs that end plans (#220): cron/billing.php over the web
 * with its token, and cron/maintenance.php from the command line.
 *
 * @package SIGNula\Tests\Integration\Pages
 */

namespace SIGNula\Tests\Integration\Pages;

require_once __DIR__ . DIRECTORY_SEPARATOR . 'PageTestCase.php';

class PlanExpiryPagesTest extends PageTestCase
{
    protected array $truncateTables = [
        'tblUsers', 'tblSubscriptions', 'tblSubscriptionTiers', 'tblBillingSchedule', 'tblActivityLog',
    ];

    private function plan(float $price, int $endedDaysAgo, string $status = 'active', int $autoRenew = 0): int
    {
        $tier = $this->insertRecord('tblSubscriptionTiers', [
            'tierName' => 'T' . bin2hex(random_bytes(3)), 'tierSlug' => 't-' . bin2hex(random_bytes(4)),
            'monthlyPrice' => $price, 'yearlyPrice' => $price * 10, 'currency' => 'GBP', 'features' => '[]', 'isActive' => 1,
        ]);
        $end = gmdate('Y-m-d', time() - $endedDaysAgo * 86400);
        return $this->insertRecord('tblSubscriptions', [
            'userID' => $this->user()['userID'], 'tierID' => $tier, 'subscriptionStatus' => $status,
            'billingCycle' => 'monthly', 'amount' => $price, 'currency' => 'GBP', 'paymentMethod' => 'manual',
            'startDate' => $end, 'currentPeriodStart' => $end, 'currentPeriodEnd' => $end,
            'nextBillingDate' => $end, 'autoRenew' => $autoRenew,
        ]);
    }

    private function statusOf(int $id): string
    {
        return $this->value('SELECT subscriptionStatus FROM tblSubscriptions WHERE subscriptionID = ?', [$id]);
    }

    public function testTheWebJobEndsPlansOnlyWithTheToken(): void
    {
        $this->setting('payment.cron.secret_token', 'cron-token-for-the-test');
        $id = $this->plan(10.00, 2);

        $this->assertSame(401, $this->http('GET', '/cron/billing.php?token=wrong')['status']);
        $this->assertSame('active', $this->statusOf($id));

        $response = $this->http('GET', '/cron/billing.php?token=cron-token-for-the-test');
        $this->assertSame(200, $response['status'], $response['body']);
        $this->assertSame(1, json_decode($response['body'], true)['expired'] ?? null);
        $this->assertSame('expired', $this->statusOf($id));
    }

    public function testTheCommandLineJobEndsPlansAndLeavesFreeOnesAlone(): void
    {
        $over = $this->plan(10.00, 2);
        $stuck = $this->plan(10.00, 30, 'past_due', 1);
        $late = $this->plan(10.00, 2, 'active', 1);
        $free = $this->plan(0.00, 30, 'active', 1);

        $env = getenv();
        $env['DB_PORT'] = getenv('DB_PORT') ?: (ini_get('mysqli.default_port') ?: '3306');
        $env['ENCRYPTION_KEY'] = ENCRYPTION_KEY;
        $env['ENVIRONMENT'] = 'development';
        $job = proc_open(
            [PHP_BINARY, self::$web . '/public_html/cron/maintenance.php'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, self::$web . '/public_html', $env
        );
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        proc_close($job);

        $this->assertStringContainsString('plans ended: 2', $output);
        $this->assertSame('expired', $this->statusOf($over));
        $this->assertSame('expired', $this->statusOf($stuck));
        $this->assertSame('past_due', $this->statusOf($late), 'late but within the seven days');
        $this->assertSame('active', $this->statusOf($free), 'a free plan is not even marked late');
    }
}
