<?php
/**
 * ============================================================================
 * 🧪 Confirmations, renewal reminders and plan e-mails (#220 step 9)
 * ============================================================================
 * The real billing job and billing page.
 *
 * @package SIGNula\Tests\Integration\Pages
 */

namespace SIGNula\Tests\Integration\Pages;

require_once __DIR__ . DIRECTORY_SEPARATOR . 'ProviderStandInTestCase.php';

class BillingNoticePagesTest extends ProviderStandInTestCase
{
    /** A Stripe plan whose paid time ends $days from today */
    private function renewing(int $days, string $cycle = 'monthly', array $set = []): array
    {
        $user = $this->user();
        $id = $this->insertRecord('tblSubscriptions', $set + ['userID' => $user['userID'], 'tierID' => 2,
            'subscriptionStatus' => 'active', 'billingCycle' => $cycle, 'amount' => '10.00', 'currency' => 'GBP',
            'paymentMethod' => 'stripe', 'paymentProviderSubscriptionID' => 'sub_' . bin2hex(random_bytes(4)),
            'startDate' => '2026-01-01', 'currentPeriodStart' => '2026-01-01', 'currentPeriodEnd' => '2097-01-01']);
        $this->sql('UPDATE tblSubscriptions SET currentPeriodEnd = CURDATE() + INTERVAL ? DAY WHERE subscriptionID = ?',
            [$days, $id]);

        return [$id, $user];
    }

    /** @return list<array<string, string>> queued e-mails of one template */
    private function mails(string $template): array
    {
        return $this->sql('SELECT q.subject, q.bodyText, q.recipientEmail FROM tblEmailQueue q
            JOIN tblEmailTemplates t ON t.templateID = q.templateID WHERE t.templateKey = ? ORDER BY q.emailID', [$template]);
    }

    private function noneUnfilled(): void
    {
        foreach ($this->sql('SELECT subject, bodyText, bodyHTML FROM tblEmailQueue') as $row) {
            $this->assertStringNotContainsString('{{', implode(' ', $row));
        }
    }

    public function testConfirmationCarriesTheAgreedWordsAndGoesOnce(): void
    {
        $this->setting('payment.invoice.contact_email', '');
        [$plan, $user] = $this->renewing(40);
        $this->insertRecord('tblRenewalChoices', ['userID' => $user['userID'], 'tierID' => 2, 'billingCycle' => 'monthly',
            'autoRenew' => 1, 'price' => '10.00', 'currency' => 'GBP', 'wording' => 'THE AGREED WORDS',
            'agreedAt' => '2026-12-01 10:00:00', 'provider' => 'stripe', 'subscriptionID' => $plan]);
        $this->renewing(40, set: ['createdAt' => '2020-01-01 00:00:00']); // before the migration

        $this->billingJob();
        $this->billingJob();

        $mails = $this->mails('plan_confirmed');
        $this->assertCount(1, $mails);
        $this->assertSame($user['email'], $mails[0]['recipientEmail']);
        foreach (['THE AGREED WORDS', '[postal address not yet set]', '[contact e-mail address not yet set]',
                  'Withdraw from contract here', 'I/We (*) withdraw'] as $words) {
            $this->assertStringContainsString($words, $mails[0]['bodyText']);
        }
        $this->noneUnfilled();
    }

    public function testRemindersGoOncePerRenewalAndStillGoLate(): void
    {
        $this->renewing(8);                          // not yet
        [, $seven] = $this->renewing(7);
        [, $late] = $this->renewing(2);              // the job was down
        $this->renewing(3, set: ['autoRenew' => 0]);
        $this->renewing(3, set: ['providerStopAsked' => 'off']);
        [$trial, $onTrial] = $this->renewing(40, set: ['subscriptionStatus' => 'trial']);
        $this->sql('UPDATE tblSubscriptions SET trialEndsAt = NOW() + INTERVAL 6 DAY WHERE subscriptionID = ?', [$trial]);

        $this->billingJob();
        $this->billingJob();

        $mails = $this->mails('renewal_reminder');
        $this->assertEqualsCanonicalizing([$seven['email'], $late['email'], $onTrial['email']], array_column($mails, 'recipientEmail'));
        $this->assertStringContainsString('£10.00', $mails[0]['bodyText']);
        $this->assertStringContainsString('turn automatic renewal off', $mails[0]['bodyText']);
        $this->noneUnfilled();
    }

    public function testAYearlyPlanGetsAnEarlierReminderAsWellAndZeroDoesNotSwitchThemOff(): void
    {
        [$plan] = $this->renewing(29, 'yearly');
        $this->billingJob();
        $this->billingJob();
        $this->assertCount(1, $this->mails('renewal_reminder'));

        $this->sql('UPDATE tblSubscriptions SET currentPeriodEnd = CURDATE() + INTERVAL 7 DAY WHERE subscriptionID = ?', [$plan]);
        $this->billingJob();
        $this->billingJob();
        $this->assertCount(2, $this->mails('renewal_reminder'));

        $this->setting('payment.reminder_days', '0');
        $this->setting('payment.reminder_days_yearly', '0');
        [, $tomorrow] = $this->renewing(1);
        $this->billingJob();
        $this->assertContains($tomorrow['email'], array_column($this->mails('renewal_reminder'), 'recipientEmail'));
    }

    public function testTurningRenewalOffSaysSoAtOnceAndAnEndedPlanIsSaidOnce(): void
    {
        [$plan, $user] = $this->renewing(20);
        $this->login((int) $user['userID']);
        $this->post('/settings/billing', ['action' => 'cancel', 'subscriptionID' => $plan]);

        $mails = $this->mails('renewal_off');
        $this->assertCount(1, $mails);
        $this->assertStringContainsString('has confirmed it', $mails[0]['bodyText']);

        [$ended] = $this->renewing(-1, set: ['autoRenew' => 0]);
        $this->insertRecord('tblPayments', ['userID' => $this->value('SELECT userID FROM tblSubscriptions WHERE subscriptionID = ?', [$ended]),
            'subscriptionID' => $ended, 'transactionID' => 'pi_end', 'paymentMethod' => 'stripe', 'paymentProvider' => 'stripe',
            'amount' => '10.00', 'netAmount' => '10.00', 'currency' => 'GBP', 'status' => 'completed', 'ipAddress' => '127.0.0.1']);
        $this->sql('UPDATE tblSubscriptions SET endDate = currentPeriodEnd WHERE subscriptionID = ?', [$ended]);
        $this->sql("UPDATE tblSettings SET settingValue = '2020-01-01 00:00:00' WHERE settingKey = 'payment.notices_since'");
        $this->billingJob();
        $this->billingJob();

        $this->assertCount(1, $this->mails('plan_ended'));
        $this->noneUnfilled();
    }
}
