<?php
/**
 * 🧪 Paid plans end: the one rule (SubscriptionRenewals) and everything that
 * asks it (#220). Dates are UTC, as in the application.
 *
 * @package SIGNula\Tests\Integration\Payments
 */

namespace SIGNula\Tests\Integration\Payments;

use SIGNula\Tests\DatabaseTestCase;
use SubscriptionRenewals;
use PaymentManager;

requireSource('_config/database.php');
requireSource('private_html/utils/ActivityLogger.php');
requireSource('private_html/payments/InvalidSubscriptionTransitionException.php');
requireSource('private_html/payments/SubscriptionStateMachine.php');
requireSource('private_html/payments/InvoiceManager.php');
requireSource('private_html/payments/SubscriptionRenewals.php');
requireSource('private_html/payments/PaymentManager.php');

class SubscriptionRenewalsTest extends DatabaseTestCase
{
    // Another process takes part in one test, so rows must really be committed
    protected bool $useTransactions = false;

    protected array $truncateTables = [
        'tblBillingAttempts', 'tblBillingSchedule', 'tblInvoices', 'tblPayments',
        'tblActivityLog', 'tblSubscriptions', 'tblUsers',
    ];

    private int $paid;
    private int $free;

    protected function setUp(): void
    {
        parent::setUp();
        // The application's connection is UTC; so is this one
        $this->db->query("SET time_zone = '+00:00'");
        $this->paid = $this->tier(10.00);
        $this->free = $this->tier(0.00);
    }

    private function tier(float $price): int
    {
        return $this->insertRecord('tblSubscriptionTiers', [
            'tierName' => 'Tier ' . bin2hex(random_bytes(3)), 'tierSlug' => 'tier-' . bin2hex(random_bytes(4)),
            'monthlyPrice' => $price, 'yearlyPrice' => $price * 10, 'currency' => 'GBP',
            'features' => '[]', 'isActive' => 1,
        ]);
    }

    private static function day(int $offset): string
    {
        return gmdate('Y-m-d', time() + $offset * 86400);
    }

    private static function moment(int $seconds): string
    {
        return gmdate('Y-m-d H:i:s', time() + $seconds);
    }

    /** A subscription row; the period ends $end days from today */
    private function plan(string $status, int $autoRenew, int $end, array $extra = []): array
    {
        $userID = $extra['userID'] ?? $this->createTestUser()['userID'];
        $row = array_merge([
            'userID' => $userID, 'tierID' => $this->paid, 'subscriptionStatus' => $status,
            'billingCycle' => 'monthly', 'amount' => 10.00, 'currency' => 'GBP', 'paymentMethod' => 'paypal',
            'paymentProviderSubscriptionID' => 'PROV-' . bin2hex(random_bytes(4)),
            'startDate' => self::day($end - 60), 'currentPeriodStart' => self::day($end - 30),
            'currentPeriodEnd' => self::day($end), 'autoRenew' => $autoRenew,
        ], $extra);
        $row['subscriptionID'] = $this->insertRecord('tblSubscriptions', $row);
        return $row;
    }

    private function statusOf(array $plan): string
    {
        return $this->getRecord('tblSubscriptions', ['subscriptionID' => $plan['subscriptionID']])['subscriptionStatus'];
    }

    private function assertState(string $expected, array $plan, string $why = ''): void
    {
        $this->assertSame($expected, SubscriptionRenewals::state($plan['subscriptionID']), $why);
    }

    public function testAFreePlanNeverEnds(): void
    {
        $plans = [
            $this->plan('active', 0, -400, ['tierID' => $this->free]),
            $this->plan('active', 1, -400, ['tierID' => $this->free]),
            $this->plan('past_due', 1, -400, ['tierID' => $this->free]),
        ];
        foreach ($plans as $plan) {
            $this->assertState('running', $plan);
        }
        $this->assertSame(0, SubscriptionRenewals::expireOverdue());
    }

    public function testAPlanThatWillNotRenewEndsWithItsPaidPeriod(): void
    {
        foreach (['active', 'past_due', 'grace'] as $status) {
            $this->assertState('running', $this->plan($status, 0, 0), "{$status}: the last paid day");
            $this->assertState('over', $this->plan($status, 0, -1), "{$status}: the day after");
        }
        $this->assertSame(3, SubscriptionRenewals::expireOverdue());
    }

    public function testARenewingPlanHasSevenDaysAfterItsPeriodEnd(): void
    {
        // active with no notice yet, a failed payment, and the provider's suspension alike
        foreach (['active', 'past_due', 'grace'] as $status) {
            $this->assertState('running', $this->plan($status, 1, 0), $status);
            $this->assertState('grace', $this->plan($status, 1, -1), $status);
            $this->assertState('grace', $this->plan($status, 1, -7), "{$status}: the seventh day");
            $this->assertState('over', $this->plan($status, 1, -8), "{$status}: the eighth day");
        }
        $this->assertSame(3, SubscriptionRenewals::expireOverdue());
    }

    public function testATrialEndsByItsOwnEndTime(): void
    {
        $trial = fn (int $renew, int $seconds, string $status = 'trial') => $this->plan($status, $renew, 20, [
            'trialEndsAt' => self::moment($seconds), 'startDate' => self::day(-10), 'currentPeriodStart' => self::day(-10),
        ]);
        $this->assertState('running', $trial(0, 3600));
        $this->assertState('over', $trial(0, -60));
        $this->assertState('grace', $trial(1, -60));
        $this->assertState('grace', $trial(1, -7 * 86400 + 3600));
        $this->assertState('over', $trial(1, -7 * 86400 - 60));
        // The first payment after the trial failed: still counted from the trial end
        $this->assertState('over', $trial(1, -8 * 86400, 'past_due'));
    }

    public function testALifetimePlanAndOtherStatusesAreLeftAlone(): void
    {
        $lifetime = $this->plan('active', 0, 0, ['currentPeriodEnd' => '9999-12-31', 'billingCycle' => 'lifetime']);
        $this->assertState('running', $lifetime);
        $others = [];
        foreach (['pending', 'paused', 'cancelled', 'expired'] as $status) {
            $others[$status] = $this->plan($status, 1, -100);
        }
        $this->assertSame(0, SubscriptionRenewals::expireOverdue());
        foreach ($others as $status => $plan) {
            $this->assertSame($status, $this->statusOf($plan));
            $this->assertState('over', $plan, $status);
        }
    }

    public function testEndingAPlanKeepsTheRecordAndIsDoneOnce(): void
    {
        $plan = $this->plan('past_due', 1, -30);
        $this->assertSame(1, SubscriptionRenewals::expireOverdue());
        $this->assertSame(0, SubscriptionRenewals::expireOverdue());
        $row = $this->getRecord('tblSubscriptions', ['subscriptionID' => $plan['subscriptionID']]);
        $this->assertSame('expired', $row['subscriptionStatus']);
        $this->assertSame(self::day(0), $row['endDate']);
        $this->assertSame(1, (int) $row['autoRenew']);
        $this->assertSame(1, $this->countRecords('tblActivityLog', ['activityType' => 'subscription_expired']));
    }

    public function testOnePersonsPlansCanBeEndedAlone(): void
    {
        $mine = $this->plan('active', 0, -3);
        $theirs = $this->plan('active', 0, -3);
        $this->assertSame(1, SubscriptionRenewals::expireOverdue($mine['userID']));
        $this->assertSame('expired', $this->statusOf($mine));
        $this->assertSame('active', $this->statusOf($theirs));
    }

    /** A renewal being recorded while the job runs keeps the plan */
    public function testARenewalArrivingWhileTheJobRunsKeepsThePlan(): void
    {
        $plan = $this->plan('active', 1, -30);
        $this->db->begin_transaction();
        $this->db->query("UPDATE tblSubscriptions SET currentPeriodEnd = '" . self::day(30)
            . "' WHERE subscriptionID = " . $plan['subscriptionID']);

        $script = tempnam(sys_get_temp_dir(), 'job') . '.php';
        $autoload = dirname((new \ReflectionClass(\PHPUnit\Framework\TestCase::class))->getFileName(), 5) . '/autoload.php';
        file_put_contents($script, '<?php require ' . var_export($autoload, true) . ';'
            . 'require ' . var_export(PROJECT_ROOT . '/_tests/bootstrap.php', true) . ';'
            . 'requireSource("_config/database.php"); requireSource("private_html/utils/ActivityLogger.php");'
            . 'requireSource("private_html/payments/SubscriptionRenewals.php");'
            . 'fwrite(STDOUT, "ended:" . SubscriptionRenewals::expireOverdue());');
        $job = proc_open([PHP_BINARY, $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        sleep(2);
        $this->assertTrue(proc_get_status($job)['running'], 'the job should be waiting for the renewal: ' . (proc_get_status($job)['running'] ? '' : stream_get_contents($pipes[1]) . stream_get_contents($pipes[2])));
        $this->db->commit();
        $output = stream_get_contents($pipes[1]);
        proc_close($job);
        unlink($script);

        $this->assertStringContainsString('ended:0', $output);
        $this->assertSame('active', $this->statusOf($plan));
    }

    public function testCheckoutAndReadersUseTheRuleWithoutTheJob(): void
    {
        foreach ([[1, -1, true], [1, -7, true], [1, -8, false], [0, 0, true], [0, -1, false]] as [$renew, $end, $running]) {
            $plan = $this->plan('past_due', $renew, $end);
            $why = "autoRenew {$renew}, ended {$end}";
            $this->assertSame($running, PaymentManager::runningPlanBlocker($plan['userID'], 'PayPal') !== null, $why);
            $this->assertSame($running, PaymentManager::getUserSubscription($plan['userID']) !== null, $why);
            $this->assertSame('past_due', $this->statusOf($plan), 'reading changes nothing');
        }
        // The provider's suspension counts as a plan too
        $grace = $this->plan('grace', 1, -2);
        $this->assertNotNull(PaymentManager::runningPlanBlocker($grace['userID'], 'PayPal'));
        // A free plan never stops a purchase
        $free = $this->plan('active', 1, -2, ['tierID' => $this->free]);
        $this->assertNull(PaymentManager::runningPlanBlocker($free['userID'], 'PayPal'));
    }

    public function testEntitlementsStopWhenThePlanIsOver(): void
    {
        requireSource('private_html/billing/Entitlements.php');
        $resolve = new \ReflectionMethod(\Entitlements::class, 'resolveActiveSubscription');
        $live = $this->plan('active', 1, -7);
        $over = $this->plan('active', 1, -8);
        $this->assertSame($live['subscriptionID'], $resolve->invoke(null, 'user', $live['userID'])['subscriptionID']);
        $this->assertNotSame($over['subscriptionID'], $resolve->invoke(null, 'user', $over['userID'])['subscriptionID'] ?? null);
    }

    public function testAnEndedPlanMakesWayForANewOne(): void
    {
        $old = $this->plan('past_due', 1, -8, ['paymentMethod' => 'manual']);
        $result = PaymentManager::createSubscription($old['userID'], $this->paid, 'monthly', 'manual', ['trialDays' => 0]);
        $this->assertTrue($result['success'], $result['message'] ?? '');
        $this->assertSame('expired', $this->statusOf($old));

        $inGrace = $this->plan('active', 1, -3, ['paymentMethod' => 'manual']);
        $refused = PaymentManager::createSubscription($inGrace['userID'], $this->paid, 'monthly', 'manual', ['trialDays' => 0]);
        $this->assertFalse($refused['success']);
    }

    private function renew(array $plan, string $event): array
    {
        return PaymentManager::recordSubscriptionRenewal(
            $plan['subscriptionID'], 'paypal', 10.00, 'GBP', 'TXN-' . $event, 'paypal:' . $event
        );
    }

    public function testMoneyArrivingLateBringsARenewingPlanBack(): void
    {
        $plan = $this->plan('past_due', 1, -10);
        SubscriptionRenewals::expireOverdue();
        $result = $this->renew($plan, 'late');
        $this->assertTrue($result['success'], $result['message'] ?? '');
        $row = $this->getRecord('tblSubscriptions', ['subscriptionID' => $plan['subscriptionID']]);
        $this->assertSame('active', $row['subscriptionStatus']);
        $this->assertNull($row['endDate']);
        $this->assertState('running', $plan);
    }

    public function testMoneyDoesNotBringBackAPlanThatWasNotRenewingOrWasReplaced(): void
    {
        // Ended some other way (an administrator, or the provider): stays ended
        $other = $this->plan('expired', 1, -10);
        $this->assertFalse($this->renew($other, 'other')['success']);
        $this->assertSame('expired', $this->statusOf($other));

        $marked = ['cancellationReason' => SubscriptionRenewals::ENDED_REASON];
        $off = $this->plan('expired', 0, -10, $marked);
        $this->assertFalse($this->renew($off, 'off')['success']);
        $this->assertSame('expired', $this->statusOf($off));

        // Without a provider subscription there is no renewal to wait for
        $manual = $this->plan('expired', 1, -10, $marked + ['paymentProviderSubscriptionID' => null]);
        $this->assertFalse($this->renew($manual, 'manual')['success']);
        $this->assertSame('expired', $this->statusOf($manual));

        $replaced = $this->plan('expired', 1, -10, $marked);
        $this->plan('active', 1, 20, ['userID' => $replaced['userID']]);
        $this->assertFalse($this->renew($replaced, 'replaced')['success']);
        $this->assertSame('expired', $this->statusOf($replaced));
    }

    public function testTheSchedulerNeitherMovesOnNorEndsWhatItShouldNot(): void
    {
        requireSource('private_html/payments/BillingScheduler.php');
        $off = $this->plan('active', 0, 0, ['amount' => 0.00]);
        $this->assertTrue(\BillingScheduler::processSubscriptionCharge($off['subscriptionID'])['success']);
        $row = $this->getRecord('tblSubscriptions', ['subscriptionID' => $off['subscriptionID']]);
        $this->assertSame(self::day(0), $row['currentPeriodEnd']);

        // A trial the provider renews is not ended by the old trial task
        $trial = $this->plan('trial', 1, 20, ['trialEndsAt' => self::moment(-60)]);
        $task = new \ReflectionMethod(\BillingScheduler::class, 'processTrialExpiry');
        $this->assertTrue($task->invoke(null, $trial['subscriptionID'])['success']);
        $this->assertSame('trial', $this->statusOf($trial));
    }

    public function testTheStateTableLetsATrialOrAnUnpaidPlanExpire(): void
    {
        $this->assertTrue(\SubscriptionStateMachine::canTransition('trial', 'expired'));
        $this->assertTrue(\SubscriptionStateMachine::canTransition('past_due', 'expired'));
    }

    public function testTheFinalCancelIsNeverMoreThanSevenDaysAway(): void
    {
        requireSource('private_html/utils/ErrorLogger.php');
        requireSource('private_html/email/EmailService.php');
        requireSource('private_html/payments/BillingScheduler.php');
        // Recorded as paid for a year ahead, yet the retries are used up
        $plan = $this->plan('past_due', 1, 350);
        $exhaust = new \ReflectionMethod(\BillingScheduler::class, 'exhaustDunningLadder');
        $exhaust->invoke(null, $this->getRecord('tblSubscriptions', ['subscriptionID' => $plan['subscriptionID']]));
        $task = $this->getRecord('tblBillingSchedule', [
            'targetID' => $plan['subscriptionID'], 'taskType' => 'dunning_final_cancel',
        ]);
        $this->assertEqualsWithDelta(time() + 7 * 86400, strtotime($task['scheduledFor'] . ' UTC'), 120);
    }

    /** The query the setup guide gives for "what will end at once", against the rule */
    public function testTheDeployQueryListsExactlyThePlansThatWillEnd(): void
    {
        $guide = file_get_contents(PROJECT_ROOT . '/_docs/setup/SECURITY_SETUP.md');
        $this->assertSame(1, preg_match('/## Paid plans ending.*?```sql\n(.*?)```/s', $guide, $found));

        $trial = fn (string $status, int $renew, int $seconds, array $more = []) => $this->plan($status, $renew, 20, $more + [
            'trialEndsAt' => self::moment($seconds), 'startDate' => self::day(-10), 'currentPeriodStart' => self::day(-10),
        ]);
        foreach (['active', 'trial', 'past_due', 'grace', 'paused', 'cancelled'] as $status) {
            foreach ([0, 1] as $renew) {
                foreach ([0, -1, -7, -8] as $end) {
                    $this->plan($status, $renew, $end);
                }
                foreach ([3600, -60, -6 * 86400, -8 * 86400] as $seconds) {
                    $trial($status, $renew, $seconds);
                }
            }
        }
        $trial('past_due', 1, -30 * 86400, ['currentPeriodStart' => self::day(-5)]); // renewed since its trial
        $this->plan('active', 0, -30, ['tierID' => $this->free]);

        $listed = array_map('intval', array_column($this->db->query($found[1])->fetch_all(MYSQLI_ASSOC), 'subscriptionID'));
        $expected = array_map('intval', array_column($this->db->query(
            'SELECT s.subscriptionID FROM tblSubscriptions s WHERE ' . SubscriptionRenewals::overSql('s')
        )->fetch_all(MYSQLI_ASSOC), 'subscriptionID'));
        sort($listed);
        sort($expected);
        $this->assertGreaterThan(20, count($expected));
        $this->assertSame($expected, $listed);
    }

    public function testTheFinalCancelIsSetForTheDayThePlanEnds(): void
    {
        requireSource('private_html/utils/ErrorLogger.php');
        requireSource('private_html/email/EmailService.php');
        requireSource('private_html/payments/BillingScheduler.php');
        // Ladder used up five days after the period ended: two days of grace are left
        $plan = $this->plan('past_due', 1, -5);
        $this->assertSame(self::day(3), SubscriptionRenewals::overFrom($plan['subscriptionID']));
        $exhaust = new \ReflectionMethod(\BillingScheduler::class, 'exhaustDunningLadder');
        $exhaust->invoke(null, $this->getRecord('tblSubscriptions', ['subscriptionID' => $plan['subscriptionID']]));
        $task = $this->getRecord('tblBillingSchedule', [
            'targetID' => $plan['subscriptionID'], 'taskType' => 'dunning_final_cancel',
        ]);
        $this->assertSame(self::day(3) . ' 00:00:00', $task['scheduledFor']);
    }
}
