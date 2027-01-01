<?php
/**
 * ============================================================================
 * 🧪 Refunds and credit notes (#220 step 8, #237)
 * ============================================================================
 * The real admin page, webhook and billing job.
 *
 * @package SIGNula\Tests\Integration\Pages
 */

namespace SIGNula\Tests\Integration\Pages;

require_once __DIR__ . DIRECTORY_SEPARATOR . 'ProviderStandInTestCase.php';

class RefundPagesTest extends ProviderStandInTestCase
{
    // ------------------------------------------------------------------ tests

    public function testAFullRefundReachesStripeMakesACreditNoteAndEndsThePlan(): void
    {
        $this->admin();
        $payment = $this->paid('in_first');
        $plan = $this->plan($payment);

        $numbered = fn () => $this->value("SELECT settingValue FROM tblSettings WHERE settingKey = 'payment.invoice.last_number'");
        $before = $numbered();

        $answer = $this->refund($payment, 10.00);
        $this->assertSame('done', $answer['status'], json_encode($answer));
        $sent = $this->sent('/v1/refunds');
        $this->assertCount(1, $sent);
        $this->assertSame(['pi_of_in_first', '1000'], [$sent[0][2]['payment_intent'], $sent[0][2]['amount']]);
        $this->assertStringStartsWith('signula-refund-', $sent[0][3]);

        $this->assertSame(['refunded', '10.00'], $this->state($payment));
        $this->assertSame([['10.00', '1.67']], $this->credits());
        $this->assertSame(['cancelled', 0], $this->planStatus($plan));
        $this->assertCount(1, $this->sent('/v1/subscriptions/sub_1'));
        $this->assertSame(1, (int) $this->value("SELECT COUNT(*) FROM tblEmailQueue WHERE subject LIKE 'Your refund%'"));

        // Invoice numbers are untouched, and the customer can open the note
        $this->assertSame($before, $numbered());
        $note = $this->sql("SELECT invoiceID, invoiceNumber, userID FROM tblInvoices WHERE invoiceType = 'credit_note'")[0];
        $this->assertStringContainsString('-CN-', $note['invoiceNumber']);
        $this->login((int) $note['userID'], 'owner');
        $page = $this->http('GET', "/invoices/view/?id={$note['invoiceID']}", browser: 'owner');
        $this->assertStringContainsString('CREDIT NOTE', $page['body']);
        $this->assertStringContainsString("SIG-TEST-{$payment}", $page['body']);
        $billing = $this->http('GET', '/settings/billing', browser: 'owner')['body'];
        $this->assertStringContainsString($note['invoiceNumber'], $billing);
        $this->assertStringContainsString('refunded', $billing);
        $this->login($this->user()['userID'], 'other');
        $this->assertStringNotContainsString('CREDIT NOTE',
            $this->http('GET', "/invoices/view/?id={$note['invoiceID']}", browser: 'other')['body']);
    }

    public function testPartRefundsCreditExactlyTheVatChargedAndLeaveThePlanOn(): void
    {
        $this->admin();
        $payment = $this->paid('pi_parts');
        $plan = $this->plan($payment);
        $this->setting('payment.tax_rate', '5.00');
        $this->setting('payment.tax_enabled', '0');

        $this->assertSame('done', $this->refund($payment, 3.33)['status']);
        $this->assertSame(['active', 1], $this->planStatus($plan));
        $this->assertSame('done', $this->refund($payment, 3.33)['status']);
        $this->assertSame('done', $this->refund($payment, 3.34, ['endPlan' => false])['status']);

        $this->assertSame(['refunded', '10.00'], $this->state($payment));
        $this->assertEqualsWithDelta(1.67, array_sum(array_column($this->credits(), 1)), 0.001);
        $this->assertEqualsWithDelta(10.00, array_sum(array_column($this->credits(), 0)), 0.001);
        // Unticked: the plan stays
        $this->assertSame(['active', 1], $this->planStatus($plan));
    }

    public function testNothingIsRecordedAsRefundedUnlessTheMoneyWent(): void
    {
        $this->admin();
        $payment = $this->paid('pi_no');

        $this->mode('refuse');
        $answer = $this->refund($payment, 10.00);
        $this->assertSame([false, 'failed'], [$answer['success'], $answer['status']]);
        $this->assertSame(['completed', '0.00'], $this->state($payment));
        $this->assertSame([], $this->credits());

        $this->mode('');
        foreach ([0.0, -1.0, 10.01] as $amount) {
            $this->assertSame('refused', $this->refund($payment, $amount)['status'], (string) $amount);
        }
        foreach (['coinbase_commerce', 'manual', 'ko-fi'] as $provider) {
            $other = $this->paid("x_{$provider}", 'stripe', ['paymentMethod' => 'manual', 'paymentProvider' => $provider]);
            $this->assertSame('refused', $this->refund($other, 10.00)['status'], $provider);
            $this->assertSame(['completed', '0.00'], $this->state($other));
        }
        $this->assertCount(1, $this->sent('/refund'));

        // Only a platform administrator may
        $this->login($this->user()['userID'], 'admin');
        $this->assertStringStartsWith('HTTP 403', $this->refund($payment, 1.00)['status'] ?? 'HTTP 403');
        $this->assertSame(['completed', '0.00'], $this->state($payment));
    }

    public function testOneRefundIsNeverSentTwice(): void
    {
        $this->admin();
        $payment = $this->paid('pi_twice');
        $window = ['requestKey' => bin2hex(random_bytes(16)), 'seenRefunded' => 0];

        $this->assertSame('done', $this->refund($payment, 4.00, $window)['status']);
        // Pressed again in the same window
        $this->assertSame('done', $this->refund($payment, 4.00, $window)['status']);
        // A second window opened before the first refund
        $this->assertSame('refused', $this->refund($payment, 4.00, ['seenRefunded' => 0])['status']);
        $this->assertCount(1, $this->sent('/v1/refunds'));

        // Stripe's own message about it adds nothing
        $this->assertSame(200, $this->charge('pi_twice', 400));
        $this->assertSame(['partially_refunded', '4.00'], $this->state($payment));
        $this->assertCount(1, $this->credits());
    }

    public function testAnAnswerThatNeverArrivesBlocksAnotherRefundUntilSettled(): void
    {
        $this->admin();
        $payment = $this->paid('pi_lost');

        $this->mode('lost');
        $this->assertSame('asked', $this->refund($payment, 10.00)['status']);
        $this->assertSame(['completed', '0.00'], $this->state($payment));
        $this->mode('');
        // The message arrives first: it is matched with ours, not added to it
        $this->assertSame(200, $this->charge('pi_lost', 1000));
        $this->assertSame(['refunded', '10.00'], $this->state($payment));
        $this->assertCount(1, $this->credits());
        $this->assertSame(1, (int) $this->value('SELECT COUNT(*) FROM tblPaymentRefunds'));
        $this->assertSame('refused', $this->refund($payment, 1.00)['status']);

        // One that never reached Stripe is given up after a while
        $second = $this->paid('pi_dropped');
        $this->mode('dropped');
        $this->assertSame('asked', $this->refund($second, 10.00)['status']);
        $this->mode('');
        $this->assertSame('refused', $this->refund($second, 10.00)['status']);
        $this->billingJob();
        $this->assertSame('asked', $this->value('SELECT status FROM tblPaymentRefunds WHERE paymentID = ?', [$second]));
        $this->sql('UPDATE tblPaymentRefunds SET triedAt = NOW() - INTERVAL 11 MINUTE WHERE paymentID = ?', [$second]);
        $this->billingJob();
        $this->assertSame('failed', $this->value('SELECT status FROM tblPaymentRefunds WHERE paymentID = ?', [$second]));
        $this->assertSame(['completed', '0.00'], $this->state($second));
        $this->assertSame('done', $this->refund($second, 10.00)['status']);
    }

    public function testARefundMadeAtStripeIsRecordedAndEndsThePlan(): void
    {
        $payment = $this->paid('pi_there');
        $plan = $this->plan($payment, 'sub_there');

        $this->assertSame(200, $this->charge('pi_there', 1000));
        $this->assertSame(200, $this->charge('pi_there', 1000));

        $this->assertSame(['refunded', '10.00'], $this->state($payment));
        $this->assertSame([['10.00', '1.67']], $this->credits());
        $this->assertSame(['cancelled', 0], $this->planStatus($plan));
    }

    public function testAnOlderPeriodOrADoubleChargeLeavesThePlanOn(): void
    {
        $this->admin();
        $first = $this->paid('pi_one');
        $plan = $this->plan($first);
        $user = (int) $this->value('SELECT userID FROM tblPayments WHERE paymentID = ?', [$first]);

        // Charged twice for the first period
        $again = $this->paid('pi_again', 'stripe', ['subscriptionID' => $plan], $user);
        $this->assertSame('done', $this->refund($again, 10.00)['status']);
        $this->assertSame(['active', 1], $this->planStatus($plan));

        // Renewed since: the first payment is an older period's
        $renewal = $this->paid('pi_next', 'stripe', ['subscriptionID' => $plan], $user);
        $this->insertRecord('tblBillingAttempts', ['provider' => 'stripe', 'action' => 'webhook_renewal', 'mode' => 'test',
            'subscriptionID' => $plan, 'userID' => $user, 'idempotencyKey' => 'k1', 'status' => 'succeeded',
            'detail' => json_encode(['paymentID' => $renewal, 'newPeriodEnd' => '2097-02-10'])]);
        $this->assertSame('done', $this->refund($first, 10.00)['status']);
        $this->assertSame(['active', 1], $this->planStatus($plan));

        // The renewal that bought the current period: ends it, and the stop is retried
        $this->mode('nostop');
        $this->assertSame('done', $this->refund($renewal, 10.00)['status']);
        $this->assertSame('cancelled', $this->planStatus($plan)[0]);
        $this->assertNull($this->value('SELECT providerStoppedAt FROM tblSubscriptions WHERE subscriptionID = ?', [$plan]));
        $this->mode('');
        $this->sql('UPDATE tblSubscriptions SET providerStopTriedAt = UTC_TIMESTAMP() - INTERVAL 2 DAY WHERE subscriptionID = ?', [$plan]);
        $this->billingJob();
        $this->assertNotNull($this->value('SELECT providerStoppedAt FROM tblSubscriptions WHERE subscriptionID = ?', [$plan]));
    }

    public function testAPendingRefundCountsOnlyWhenStripeFinishesItAndAFailureIsUndone(): void
    {
        $this->admin();
        $payment = $this->paid('pi_slow');

        $this->mode('pending');
        $this->assertSame('pending', $this->refund($payment, 10.00)['status']);
        $this->assertSame(['completed', '0.00'], $this->state($payment));
        $this->assertSame([], $this->credits());

        $about = fn (string $status): int => $this->stripe('refund.updated', ['id' => 're_0', 'object' => 'refund',
            'payment_intent' => 'pi_slow', 'amount' => 1000, 'currency' => 'gbp', 'status' => $status]);
        $this->assertSame(200, $about('succeeded'));
        $this->assertSame(['refunded', '10.00'], $this->state($payment));
        $this->assertCount(1, $this->credits());

        $this->assertSame(200, $about('failed'));
        $this->assertSame(['completed', '0.00'], $this->state($payment));
        $this->assertSame([], $this->credits());
        // An older message arriving late does not bring it back
        $this->assertSame(200, $about('succeeded'));
        $this->assertSame(['completed', '0.00'], $this->state($payment));
    }

    public function testPayPalRefundsKeepOneRequestIdAndCoverSubscriptionPayments(): void
    {
        $this->admin();
        $payment = $this->paid('CAP-1', 'paypal');

        $this->mode('lost');
        $this->assertSame('asked', $this->refund($payment, 10.00)['status']);
        $this->mode('');
        $this->billingJob();
        $sent = $this->sent('/v2/payments/captures/CAP-1/refund');
        $this->assertCount(2, $sent);
        $this->assertSame($sent[0][3], $sent[1][3]);
        $this->assertSame(['refunded', '10.00'], $this->state($payment));
        $this->assertCount(1, $this->credits());

        $sale = $this->paid('SALE-9', 'paypal');
        $this->assertSame('done', $this->refund($sale, 2.00)['status']);
        $this->assertSame(['partially_refunded', '2.00'], $this->state($sale));
    }

    public function testARepeatThatBringsNoPayPalReferenceStaysNotConfirmed(): void
    {
        $this->admin();
        foreach (['nosignin', 'forbid'] as $trouble) {
            $payment = $this->paid("CAP-{$trouble}", 'paypal');
            $this->mode('lost');
            $this->assertSame('asked', $this->refund($payment, 4.00)['status']);
            $this->mode($trouble);
            $this->billingJob();
            $this->assertSame('asked', $this->value('SELECT status FROM tblPaymentRefunds WHERE paymentID = ?', [$payment]), $trouble);
            $this->assertSame('refused', $this->refund($payment, 4.00)['status'], $trouble);
            $this->mode('');
            $this->billingJob();
            $this->assertSame(['partially_refunded', '4.00'], $this->state($payment), $trouble);
        }
    }

    public function testAStripeMessageWaitsWhileOurOwnRefundIsNotConfirmed(): void
    {
        $this->admin();
        $payment = $this->paid('pi_wait');
        $this->mode('lost');
        $this->assertSame('asked', $this->refund($payment, 4.00)['status']);
        $this->mode('dark');
        $this->assertNotSame(200, $this->charge('pi_wait', 400));
        $this->assertSame(['completed', '0.00'], $this->state($payment));
        $this->assertSame(1, (int) $this->value('SELECT COUNT(*) FROM tblPaymentRefunds'));
    }

    public function testARefundStillPendingIsNotCountedAgainInStripesTotal(): void
    {
        $this->admin();
        $payment = $this->paid('pi_both');
        $this->mode('pending');
        $this->assertSame('pending', $this->refund($payment, 4.00)['status']);
        // Stripe's running total holds ours and 3.00 made on its own site
        $this->assertSame(200, $this->charge('pi_both', 700));
        $this->assertSame(['partially_refunded', '3.00'], $this->state($payment));
    }

    public function testAFailureToldBeforeTheChargeMessageLeavesThePaymentPaid(): void
    {
        $payment = $this->paid('pi_early');
        $plan = $this->plan($payment);

        $this->assertSame(200, $this->stripe('refund.failed', ['id' => 're_dash', 'object' => 'refund',
            'payment_intent' => 'pi_early', 'amount' => 1000, 'currency' => 'gbp', 'status' => 'failed']));
        // An older message, still showing the money as returned
        $this->assertSame(200, $this->charge('pi_early', 1000));

        $this->assertSame(['completed', '0.00'], $this->state($payment));
        $this->assertSame([], $this->credits());
        $this->assertSame(['active', 1], $this->planStatus($plan));
    }

    public function testAFailureToldAgainUndoesARefundCountedFromAnOlderChargeMessage(): void
    {
        $payment = $this->paid('pi_stale');
        $failed = fn (string $type): int => $this->stripe($type, ['id' => 're_stale', 'object' => 'refund',
            'charge' => 'ch_1', 'payment_intent' => 'pi_stale', 'amount' => 1000, 'currency' => 'gbp', 'status' => 'failed']);

        $this->assertSame(200, $failed('refund.failed'));
        $this->mode('stale');
        $this->assertSame(200, $this->charge('pi_stale', 1000));
        $this->assertSame(['refunded', '10.00'], $this->state($payment));
        // While Stripe still counts it, so do we
        $this->assertSame(200, $failed('refund.updated'));
        $this->assertSame(['refunded', '10.00'], $this->state($payment));

        $this->mode('');
        $this->assertSame(200, $failed('charge.refund.updated'));
        $this->assertSame(['completed', '0.00'], $this->state($payment));
        $this->assertSame([], $this->credits());
    }

    public function testAPayPalSaleRefundMessageIsRecordedOnce(): void
    {
        $payment = $this->paid('SALE-7', 'paypal');
        $body = (string) json_encode(['id' => 'WH-SR', 'event_type' => 'PAYMENT.SALE.REFUNDED',
            'resource' => ['id' => 'RF1', 'sale_id' => 'SALE-7', 'amount' => ['total' => '-4.00', 'currency' => 'GBP']]]);
        $headers = ['Content-Type: application/json', 'PayPal-Auth-Algo: SHA256withRSA', 'PayPal-Cert-Url: https://example.com/c',
            'PayPal-Transmission-Id: id-1', 'PayPal-Transmission-Sig: good', 'PayPal-Transmission-Time: 2026-01-01T00:00:00Z'];

        $this->assertSame(200, $this->http('POST', '/webhooks/paypal', $body, $headers)['status']);
        $this->assertSame(200, $this->http('POST', '/webhooks/paypal', $body, $headers)['status']);
        $this->assertSame(['partially_refunded', '4.00'], $this->state($payment));
        $this->assertCount(1, $this->credits());
    }

    public function testARefundWithoutTheFormTokenIsNotSent(): void
    {
        $this->admin();
        $payment = $this->paid('pi_token');
        $this->http('POST', '/admin/api/payment-actions', (string) json_encode(['action' => 'refund', 'paymentID' => $payment,
            'amount' => 10.00, 'requestKey' => bin2hex(random_bytes(16)), 'seenRefunded' => 0]),
            ['Content-Type: application/json'], 'admin');

        $this->assertSame([], $this->sent('/refund'));
        $this->assertSame(['completed', '0.00'], $this->state($payment));
        // The window says who can read the reason
        $this->assertStringContainsString('data download', $this->http('GET', '/admin/payments/', browser: 'admin')['body']);
    }

    public function testTheLatestPaymentIsCurrentWhenThePlanRunsPastItsDate(): void
    {
        $this->admin();
        $first = $this->paid('pi_start');
        $plan = $this->plan($first);
        $user = (int) $this->value('SELECT userID FROM tblPayments WHERE paymentID = ?', [$first]);
        $renewal = $this->paid('pi_next', 'stripe', ['subscriptionID' => $plan], $user);
        $this->insertRecord('tblBillingAttempts', ['provider' => 'stripe', 'action' => 'webhook_renewal', 'mode' => 'test',
            'subscriptionID' => $plan, 'userID' => $user, 'idempotencyKey' => 'k1', 'status' => 'succeeded',
            'detail' => json_encode(['paymentID' => $renewal, 'paidTo' => '2097-02-10'])]);
        $this->sql("UPDATE tblSubscriptions SET currentPeriodEnd = '2097-03-10' WHERE subscriptionID = ?", [$plan]);

        $this->assertSame('done', $this->refund($renewal, 10.00)['status']);
        $this->assertSame(['cancelled', 0], $this->planStatus($plan));
    }

    public function testRenewalsRecordedNewestFirstStillShowWhichOneIsCurrent(): void
    {
        $this->admin();
        $first = $this->paid('pi_start');
        $plan = $this->plan($first);
        $this->sql("UPDATE tblSubscriptions SET currentPeriodStart = '2097-01-10', currentPeriodEnd = '2097-02-10' WHERE subscriptionID = ?", [$plan]);

        file_put_contents(self::$web . '/public_html/renew_driver.php', <<<'PHP'
<?php
require_once dirname(__DIR__) . '/_config/config.php';
require_once SIGNULA_ROOT . '/private_html/payments/PaymentManager.php';
$r = PaymentManager::recordSubscriptionRenewal((int) $_GET['plan'], 'stripe', 10.00, 'GBP', $_GET['ref'], 'k:' . $_GET['ref'],
    'test', ['start' => $_GET['from'], 'end' => $_GET['to']]);
echo $r['success'] ? 'ok' : $r['message'];
PHP);
        foreach (['in_march' => '&from=2097-03-10&to=2097-04-10', 'in_feb' => '&from=2097-02-10&to=2097-03-10'] as $ref => $period) {
            $this->assertStringContainsString('ok',
                $this->http('GET', "/renew_driver?plan={$plan}&ref={$ref}{$period}", browser: 'job')['body']);
        }
        $id = fn (string $ref): int => (int) $this->value('SELECT paymentID FROM tblPayments WHERE transactionID = ?', [$ref]);

        // The current period first: the older payment must not look like a second charge for it
        $this->assertSame('done', $this->refund($id('in_march'), 10.00)['status']);
        $this->assertSame(['cancelled', 0], $this->planStatus($plan));
    }

    public function testACreditNoteIsNotMoneyOwedOnThePartnerInvoicePage(): void
    {
        $user = (int) $this->user()['userID'];
        $partner = $this->insertRecord('tblPartners', ['partnerName' => 'Refund Partner',
            'partnerEmail' => bin2hex(random_bytes(6)) . '@example.test', 'status' => 'active']);
        $this->insertRecord('tblPartnerTeamMembers', ['partnerID' => $partner, 'userID' => $user, 'role' => 'root-admin',
            'isRootAdmin' => 1, 'status' => 'active']);
        $this->insertRecord('tblInvoices', ['invoiceNumber' => 'SIG-CN-TEST', 'invoiceType' => 'credit_note', 'partnerID' => $partner,
            'userID' => $user, 'billedToName' => 'A Buyer', 'billedToEmail' => 'buyer@example.com', 'billedByName' => 'Seller',
            'subtotal' => '5.00', 'total' => '5.00', 'lineItems' => '[]', 'status' => 'issued', 'issuedAt' => '2026-01-05 10:00:00']);
        $this->login($user, 'partner');

        $page = $this->http('GET', "/partners/admin/invoices?partner={$partner}", browser: 'partner');
        $this->assertSame(200, $page['status']);
        $this->assertStringContainsString('id="statOutstanding">0<', $page['body']);
        $this->assertStringContainsString('<small class="text-warning">&pound;0.00</small>', $page['body']);
        $this->sql('DELETE FROM tblPartnerTeamMembers WHERE partnerID = ?', [$partner]);
        $this->sql('DELETE FROM tblPartners WHERE partnerID = ?', [$partner]);
    }

    public function testDeletingAnAccountKeepsTheMoneyRecordsAndDropsTheReason(): void
    {
        $this->admin();
        $payment = $this->paid('pi_gone');
        $this->assertSame('done', $this->refund($payment, 10.00, ['reason' => 'told us something private'])['status']);
        $user = (int) $this->value('SELECT userID FROM tblPayments WHERE paymentID = ?', [$payment]);

        file_put_contents(self::$web . '/public_html/delete_driver.php', <<<'PHP'
<?php
require_once dirname(__DIR__) . '/_config/config.php';
require_once SIGNULA_ROOT . '/private_html/auth/AccountManager.php';
Database::query('UPDATE tblUsers SET deletionRequestedAt = NOW() - INTERVAL 60 DAY, deletionScheduledFor = NOW() - INTERVAL 1 DAY WHERE userID = ?', [(int) $_GET['id']], 'i');
echo AccountManager::permanentlyDeleteAccount((int) $_GET['id']) ? 'ok' : 'no';
PHP);
        $this->assertStringContainsString('ok', $this->http('GET', "/delete_driver?id={$user}", browser: 'job')['body']);

        $this->assertSame(1, (int) $this->value('SELECT COUNT(*) FROM tblPaymentRefunds WHERE reason IS NULL'));
        $this->assertNull($this->value('SELECT refundReason FROM tblPayments WHERE paymentID = ?', [$payment]));
        $this->assertCount(1, $this->credits());
        $this->assertSame(0, (int) $this->value("SELECT COUNT(*) FROM tblActivityLog WHERE CONCAT_WS(' ', description, metadata) LIKE '%something private%'"));
    }
}
