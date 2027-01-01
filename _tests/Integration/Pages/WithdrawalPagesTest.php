<?php
/**
 * ============================================================================
 * 🧪 Withdrawing from a purchase (#220 step 9)
 * ============================================================================
 * The real Billing and Withdraw pages, webhook, admin list and billing job.
 *
 * @package SIGNula\Tests\Integration\Pages
 */

namespace SIGNula\Tests\Integration\Pages;

require_once __DIR__ . DIRECTORY_SEPARATOR . 'ProviderStandInTestCase.php';

class WithdrawalPagesTest extends ProviderStandInTestCase
{
    /** A signed-in buyer with one paid monthly plan: [plan, payment, user] */
    private function bought(string $intent = 'pi_w', array $set = [], string $provider = 'stripe'): array
    {
        $payment = $this->paid($intent, $provider);
        $plan = $this->plan($payment, "sub_{$intent}");
        foreach ($set as $column => $value) {
            $this->sql("UPDATE tblSubscriptions SET {$column} = ? WHERE subscriptionID = ?", [$value, $plan]);
        }
        $user = (int) $this->value('SELECT userID FROM tblPayments WHERE paymentID = ?', [$payment]);
        $this->login($user);

        return [$plan, $payment, $user];
    }

    private function withdraw(int $plan, string $browser = 'one'): array
    {
        return $this->post('/settings/withdraw', ['plan' => $plan, 'name' => 'A Buyer', 'email' => 'receipt@example.com'], $browser);
    }

    private function ago(int $days): string
    {
        return (string) $this->value('SELECT NOW() - INTERVAL ? DAY', [$days]);
    }

    private function queued(string $template): array
    {
        return $this->sql('SELECT q.recipientEmail, q.bodyText FROM tblEmailQueue q
            JOIN tblEmailTemplates t ON t.templateID = q.templateID WHERE t.templateKey = ? ORDER BY q.emailID', [$template]);
    }

    private function withdrawals(): array
    {
        return $this->sql('SELECT * FROM tblWithdrawals ORDER BY withdrawalID');
    }

    public function testTwoStepsEndThePlanAcknowledgeAndRefundOnce(): void
    {
        [$plan, $payment] = $this->bought();
        $this->assertStringContainsString('Withdraw from contract here', $this->http('GET', '/settings/billing')['body']);
        $step2 = $this->http('GET', "/settings/withdraw?plan={$plan}")['body'];
        foreach (['Confirm withdrawal', 'receipt@', 'Bought on', '£10.00'] as $i => $words) {
            $i === 1 || $this->assertStringContainsString($words, $step2);
        }

        $this->http('POST', '/settings/withdraw', ['plan' => $plan, 'name' => 'A Buyer', 'email' => 'receipt@example.com',
            'csrf_token' => 'wrong']);
        $this->assertSame([], $this->withdrawals());

        $this->withdraw($plan);
        $this->withdraw($plan);
        $this->billingJob();
        $this->billingJob();

        $this->assertCount(1, $this->withdrawals());
        $this->assertSame('done', $this->withdrawals()[0]['refundState']);
        $this->assertSame(['cancelled', 0], $this->planStatus($plan));
        $this->assertSame(['refunded', '10.00'], $this->state($payment));
        $this->assertCount(1, $this->sent('/v1/refunds'));
        $this->assertCount(1, $this->sent('/v1/subscriptions/sub_pi_w'));
        $this->assertSame([['10.00', '1.67']], $this->credits());

        $receipt = $this->queued('withdrawal_received');
        $this->assertCount(1, $receipt);
        $this->assertSame('receipt@example.com', $receipt[0]['recipientEmail']);
        foreach ([$this->withdrawals()[0]['reference'], 'A Buyer', 'I withdraw from my contract', ' at ', 'UTC', '£10.00'] as $words) {
            $this->assertStringContainsString($words, $receipt[0]['bodyText']);
        }
        $refunded = $this->queued('refund_issued');
        $this->assertCount(1, $refunded);
        $this->assertStringContainsString('Your plan has ended', $refunded[0]['bodyText']);
        $this->assertCount(0, $this->queued('plan_ended'));
        $this->assertStringNotContainsString('Withdraw from contract here', $this->http('GET', '/settings/billing')['body']);
    }

    public function testNobodyCanWithdrawSomeoneElsesPlan(): void
    {
        [$plan] = $this->bought();
        $this->login((int) $this->user()['userID'], 'other');
        $this->withdraw($plan, 'other');
        $this->assertSame([], $this->withdrawals());
        $this->assertSame(['active', 1], $this->planStatus($plan));
    }

    public function testAProviderThatIsDownDoesNotStopTheWithdrawalAndOneRefundIsMade(): void
    {
        [$plan, $payment] = $this->bought();
        $this->mode('refuse');
        $this->withdraw($plan);
        $this->assertCount(1, $this->withdrawals());
        $this->assertSame(['cancelled', 0], $this->planStatus($plan));
        $this->assertCount(1, $this->queued('withdrawal_received'));
        $this->assertSame(['completed', '0.00'], $this->state($payment));

        $this->mode('');
        $this->billingJob(); // asked again only after a while
        $this->assertSame(['completed', '0.00'], $this->state($payment));
        $this->sql('UPDATE tblPaymentRefunds SET createdAt = NOW() - INTERVAL 2 HOUR');
        $this->billingJob();
        $this->billingJob();
        $this->assertSame(['refunded', '10.00'], $this->state($payment));
        $this->assertSame('done', $this->withdrawals()[0]['refundState']);
        $this->assertSame(1, (int) $this->value("SELECT COUNT(*) FROM tblPaymentRefunds WHERE status = 'done'"));
        $this->assertCount(1, $this->queued('withdrawal_received'));
    }

    public function testARefundStillOnItsWayIsNeverAskedForAgain(): void
    {
        [$plan] = $this->bought();
        $this->mode('pending');
        $this->withdraw($plan);
        $this->billingJob();
        $this->billingJob();
        $this->assertCount(1, $this->sent('/v1/refunds'));
        $this->assertSame('pending', $this->withdrawals()[0]['refundState']);
    }

    public function testARefundThatKeepsFailingOrCannotBeMadeGoesToTheAdminList(): void
    {
        [$plan, $payment] = $this->bought();
        $this->mode('refuse');
        $this->withdraw($plan);
        for ($i = 0; $i < 4; $i++) {
            $this->sql('UPDATE tblPaymentRefunds SET createdAt = NOW() - INTERVAL 2 HOUR');
            $this->billingJob();
        }
        $this->assertSame('manual', $this->withdrawals()[0]['refundState']);
        $this->assertSame(3, (int) $this->value('SELECT COUNT(*) FROM tblPaymentRefunds'));

        [$crypto] = $this->bought('tx_1', [], 'crypto');
        $this->withdraw($crypto);
        $this->assertSame('manual', $this->withdrawals()[1]['refundState']);

        $this->admin();
        $list = $this->http('GET', '/admin/payments/withdrawals', browser: 'admin')['body'];
        $this->assertStringContainsString($this->withdrawals()[1]['reference'], $list);
        $this->assertStringContainsString('Refund by', $list);
        $this->assertSame(403, $this->http('GET', '/admin/payments/withdrawals')['status']);
    }

    public function testThePartAlreadyRefundedIsNotRefundedAgain(): void
    {
        [$plan, $payment] = $this->bought();
        $this->sql("UPDATE tblPayments SET status = 'partially_refunded', refundAmount = 4 WHERE paymentID = ?", [$payment]);
        $this->withdraw($plan);
        $this->assertSame(600, (int) $this->sent('/v1/refunds')[0][2]['amount']);
        $this->assertSame(['refunded', '10.00'], $this->state($payment));
    }

    public function testTheLastDayCountsAndTheDayAfterDoesNot(): void
    {
        [$late] = $this->bought('pi_late', ['createdAt' => $this->ago(18)]);
        $this->withdraw($late);
        $this->assertSame([], $this->withdrawals());

        [$intime] = $this->bought('pi_intime', ['createdAt' => $this->ago(17)]);
        $this->withdraw($intime);
        $this->assertCount(1, $this->withdrawals());
    }

    public function testAYearlyRenewalRefundsOnlyThatPaymentAndAMonthlyOneIsNotOffered(): void
    {
        [$monthly] = $this->bought('pi_m1', ['createdAt' => $this->ago(40)]);
        $this->sql('UPDATE tblPayments SET createdAt = NOW() - INTERVAL 40 DAY WHERE subscriptionID = ?', [$monthly]);
        $this->paid('pi_m2', 'stripe', ['subscriptionID' => $monthly], (int) $this->value('SELECT userID FROM tblSubscriptions WHERE subscriptionID = ?', [$monthly]));
        $this->assertStringNotContainsString('Withdraw from contract here', $this->http('GET', '/settings/billing')['body']);

        [$yearly, $first, $user] = $this->bought('pi_y1', ['createdAt' => $this->ago(366), 'billingCycle' => 'yearly']);
        $this->sql('UPDATE tblPayments SET createdAt = NOW() - INTERVAL 366 DAY WHERE paymentID = ?', [$first]);
        $second = $this->paid('pi_y2', 'stripe', ['subscriptionID' => $yearly], $user);
        $this->billingJob();
        $this->assertCount(1, $this->queued('cooling_off'));
        $this->billingJob();
        $this->assertCount(1, $this->queued('cooling_off'));

        $this->withdraw($yearly);
        $this->assertSame(['refunded', '10.00'], $this->state($second));
        $this->assertSame(['completed', '0.00'], $this->state($first));
        $this->assertSame('renewal', $this->withdrawals()[0]['windowKind']);
    }

    public function testATrialEndsWithNothingToRefund(): void
    {
        $user = (int) $this->user()['userID'];
        $this->login($user);
        $plan = $this->insertRecord('tblSubscriptions', ['userID' => $user, 'tierID' => 2, 'subscriptionStatus' => 'trial',
            'billingCycle' => 'monthly', 'amount' => '10.00', 'currency' => 'GBP', 'paymentMethod' => 'stripe',
            'paymentProviderSubscriptionID' => 'sub_t', 'startDate' => '2097-01-01', 'trialEndsAt' => '2097-01-08 00:00:00',
            'currentPeriodStart' => '2097-01-01', 'currentPeriodEnd' => '2097-01-08']);
        $this->withdraw($plan);
        $this->assertSame('nothing', $this->withdrawals()[0]['refundState']);
        $this->assertSame(['cancelled', 0], $this->planStatus($plan));
        $this->assertSame([], $this->sent('/v1/refunds'));
    }

    public function testMoneyThatArrivesAfterWithdrawalDoesNotBringThePlanBack(): void
    {
        [$plan] = $this->bought();
        $this->withdraw($plan);
        $this->stripe('invoice.paid', ['id' => 'in_late', 'subscription' => 'sub_pi_w', 'billing_reason' => 'subscription_cycle',
            'amount_paid' => 1000, 'currency' => 'gbp', 'lines' => ['data' => [['type' => 'subscription',
                'period' => ['start' => strtotime('2097-02-10'), 'end' => strtotime('2097-03-10')]]]]]);
        $this->billingJob();

        $this->assertSame(['cancelled', 0], $this->planStatus($plan));
        $row = $this->withdrawals()[0];
        $this->assertSame('manual', $row['refundState']);
        $this->assertStringContainsString('in_late', $row['note']);
    }

    public function testDeletingTheAccountTakesTheNameOffAndTheDownloadHasIt(): void
    {
        [$plan, , $user] = $this->bought('pi_gone');
        $this->withdraw($plan);
        file_put_contents(self::$web . '/public_html/data_driver.php', <<<'PHP'
<?php
require_once dirname(__DIR__) . '/_config/config.php';
require_once SIGNULA_ROOT . '/private_html/auth/AccountManager.php';
$id = (int) $_GET['uid'];
$method = new ReflectionMethod(AccountManager::class, 'collectUserData');
$user = Database::fetchOne('SELECT * FROM tblUsers WHERE userID = ?', [$id], 'i');
echo json_encode(['data' => $method->invoke(null, $id, $user)['withdrawals'], 'deleted' => AccountManager::permanentlyDeleteAccount($id)]);
PHP);
        $answer = json_decode($this->http('GET', "/data_driver?uid={$user}", browser: 'job')['body'], true);
        $this->assertSame('receipt@example.com', $answer['data'][0]['email']);
        $this->assertTrue($answer['deleted']);
        $this->assertSame(['', ''], [$this->withdrawals()[0]['email'], $this->withdrawals()[0]['statement']]);
    }

    /** A PayPal plan switched on before any message about its payment */
    private function unpaidPayPal(): array
    {
        $this->setting('payment.paypal.enabled', '1');
        $user = (int) $this->user()['userID'];
        $this->login($user);
        $plan = $this->insertRecord('tblSubscriptions', ['userID' => $user, 'tierID' => 2, 'subscriptionStatus' => 'active',
            'billingCycle' => 'monthly', 'amount' => '10.00', 'currency' => 'GBP', 'paymentMethod' => 'paypal',
            'paymentProviderSubscriptionID' => 'I-1', 'startDate' => '2097-01-10',
            'currentPeriodStart' => '2097-01-10', 'currentPeriodEnd' => '2097-02-10']);

        return [$plan, $user];
    }

    public function testAPaymentNotYetToldIsAwaitedAndThenRefunded(): void
    {
        [$plan, $user] = $this->unpaidPayPal();
        $this->assertStringContainsString('Any payment taken', $this->http('GET', "/settings/withdraw?plan={$plan}")['body']);
        $this->withdraw($plan);
        $this->billingJob();
        $this->assertSame('pending', $this->withdrawals()[0]['refundState']);
        $receipt = $this->queued('withdrawal_received')[0]['bodyText'];
        $this->assertStringNotContainsString('Nothing is owed back', $receipt);
        $this->assertStringContainsString('will be refunded in full', $receipt);

        $answer = $this->http('POST', '/webhooks/paypal', (string) json_encode(['id' => 'WH-1',
            'event_type' => 'PAYMENT.SALE.COMPLETED', 'resource' => ['id' => 'SALE1', 'billing_agreement_id' => 'I-1',
                'create_time' => gmdate('Y-m-d\TH:i:s\Z', time() - 60), 'amount' => ['total' => '10.00', 'currency' => 'GBP']]]),
            ['Content-Type: application/json', 'PAYPAL-AUTH-ALGO: SHA256withRSA', 'PAYPAL-CERT-URL: https://example.com/c',
                'PAYPAL-TRANSMISSION-ID: t1', 'PAYPAL-TRANSMISSION-SIG: good', 'PAYPAL-TRANSMISSION-TIME: 2030-01-01T00:00:00Z']);
        $this->assertSame(200, $answer['status'], $answer['body']);
        $this->billingJob();

        $this->assertSame(['refunded'], array_column($this->sql('SELECT status FROM tblPayments WHERE userID = ?', [$user]), 'status'));
        $row = $this->withdrawals()[0];
        $this->assertSame(['done', null], [$row['refundState'], $row['note']]);
    }

    public function testAPaymentThatNeverShowsGoesToAPersonAndOneShowingLaterIsNotLost(): void
    {
        [$plan, $user] = $this->unpaidPayPal();
        $this->withdraw($plan);
        $this->sql('UPDATE tblWithdrawals SET receivedAt = UTC_TIMESTAMP() - INTERVAL 15 DAY');
        $this->billingJob();
        $this->assertSame('manual', $this->withdrawals()[0]['refundState']);

        // One closed as owing nothing is reopened by money, whatever its time
        $this->sql("UPDATE tblWithdrawals SET refundState = 'nothing', note = NULL, finishedAt = NOW()");
        $this->paid('SALE2', 'paypal', ['subscriptionID' => $plan, 'paidAt' => $this->ago(1)], $user);
        $this->billingJob();
        $this->assertSame('manual', $this->withdrawals()[0]['refundState']);
    }

    public function testACardPlanWithNothingTakenIsNotLeftWaiting(): void
    {
        [$plan, $user] = $this->unpaidPayPal();
        $this->sql("UPDATE tblSubscriptions SET paymentMethod = 'stripe', paymentProviderSubscriptionID = 'sub_free'
            WHERE subscriptionID = ?", [$plan]);
        $this->assertStringContainsString('Nothing has been paid', $this->http('GET', "/settings/withdraw?plan={$plan}")['body']);
        $this->withdraw($plan);
        $this->assertSame('nothing', $this->withdrawals()[0]['refundState']);
        $this->assertStringContainsString('Nothing is owed back', $this->queued('withdrawal_received')[0]['bodyText']);
    }

    public function testAYearlyPlanAfterATrialIsNotToldItPaidForAnotherYear(): void
    {
        $this->sql("UPDATE tblSettings SET settingValue = '2020-01-01 00:00:00' WHERE settingKey = 'payment.notices_since'");
        $this->bought('pi_ty', ['createdAt' => $this->ago(15), 'trialEndsAt' => $this->ago(1), 'billingCycle' => 'yearly']);
        $this->billingJob();
        $body = $this->queued('cooling_off')[0]['bodyText'];
        $this->assertStringContainsString('free trial', $body);
        $this->assertStringNotContainsString('another year', $body);
    }

    public function testAFirstYearFreeByCodeStillLeavesTheRenewalRight(): void
    {
        [$plan, $payment] = $this->bought('pi_free', ['createdAt' => $this->ago(366), 'billingCycle' => 'yearly']);
        $this->assertStringContainsString('Withdraw from contract here', $this->http('GET', '/settings/billing')['body']);
        $this->withdraw($plan);
        $this->assertSame('renewal', $this->withdrawals()[0]['windowKind']);
        $this->assertSame(['refunded', '10.00'], $this->state($payment));
    }

    public function testManyOlderPlansDoNotCrowdOutTheNew14DaysEmail(): void
    {
        $this->sql("UPDATE tblSettings SET settingValue = '2020-01-01 00:00:00' WHERE settingKey = 'payment.notices_since'");
        // Monthly plans that began with a trial long ago, paid again this month
        for ($i = 0; $i < 26; $i++) {
            [$plan, $first, $user] = $this->bought("pi_o{$i}", ['createdAt' => $this->ago(47), 'trialEndsAt' => $this->ago(40)]);
            $this->sql('UPDATE tblPayments SET createdAt = NOW() - INTERVAL 40 DAY WHERE paymentID = ?', [$first]);
            $this->paid("pi_o{$i}b", 'stripe', ['subscriptionID' => $plan], $user);
        }
        [, $newest] = $this->bought('pi_new', ['createdAt' => $this->ago(8), 'trialEndsAt' => $this->ago(1)]);
        $this->billingJob();
        $this->assertSame([$this->value('SELECT u.email FROM tblPayments p JOIN tblUsers u ON u.userID = p.userID
            WHERE p.paymentID = ?', [$newest])], array_column($this->queued('cooling_off'), 'recipientEmail'));
    }

    public function testNoConfirmationFollowsAWithdrawal(): void
    {
        $this->sql("UPDATE tblSettings SET settingValue = '2020-01-01 00:00:00' WHERE settingKey = 'payment.notices_since'");
        [$plan] = $this->bought('pi_nc', ['createdAt' => $this->ago(1)]);
        $this->withdraw($plan);
        $this->billingJob();
        $this->assertSame([], $this->queued('plan_confirmed'));
    }

    public function testTheAdminListRefusesABadFormToken(): void
    {
        [$plan] = $this->bought();
        $this->mode('refuse');
        $this->withdraw($plan);
        $this->sql("UPDATE tblWithdrawals SET refundState = 'manual'");
        $this->admin();
        $this->http('POST', '/admin/payments/withdrawals', ['action' => 'dealt', 'csrf_token' => 'wrong',
            'withdrawalID' => $this->withdrawals()[0]['withdrawalID']], browser: 'admin');
        $this->assertSame('manual', $this->withdrawals()[0]['refundState']);
    }

    public function testAnAdministratorRecordsOneSentByPost(): void
    {
        [$plan, , $user] = $this->bought('pi_post', ['createdAt' => $this->ago(30)]);
        $this->admin();
        $this->post('/admin/payments/withdrawals', ['action' => 'record', 'customer' => $user, 'plan' => $plan,
            'name' => 'A Buyer', 'email' => 'receipt@example.com', 'received' => substr($this->ago(20), 0, 10)], 'admin');
        $this->assertCount(1, $this->withdrawals());
        $this->assertSame(['cancelled', 0], $this->planStatus($plan));
    }
}
