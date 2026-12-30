<?php
/**
 * ============================================================================
 * ✋ SIGNula - Turning automatic renewal off and on, and cancelling (#220 step 6)
 * ============================================================================
 *
 * The one place that stops or restarts a plan's payments at PayPal or Stripe.
 * The billing page, account deletion, the administrator's cancel, the billing
 * job and the providers' "cancelled" messages all come here.
 *
 * Two rules:
 *   - A plan is shown as not renewing only once the provider has confirmed it.
 *   - A request the provider did not confirm stays on the plan
 *     (providerStopAsked, or a plan that has ended with providerStoppedAt
 *     empty) and the billing job tries again until it does.
 *
 * Stopping is never refused (no test-mode or "enabled" check): only turning
 * renewal on is.
 *
 * Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
 *
 * @package    SIGNula
 * @subpackage Payments
 * ============================================================================
 */

require_once __DIR__ . DIRECTORY_SEPARATOR . 'CheckoutTerms.php';

class SubscriptionBilling
{
    private const PROVIDERS = ['paypal' => 'PayPal', 'stripe' => 'Stripe'];
    private const LIVE = ['active', 'trial', 'past_due', 'grace'];

    private const NOT_CONFIRMED = ' has not confirmed it, so a payment may still be taken. We will keep trying. '
        . 'Please contact support.';

    /** 'paypal', 'stripe', or null when no provider takes money for this plan */
    public static function providerOf(array $plan): ?string
    {
        $provider = strtolower((string) ($plan['paymentMethod'] ?? ''));

        return isset(self::PROVIDERS[$provider]) && (string) ($plan['paymentProviderSubscriptionID'] ?? '') !== ''
            ? $provider : null;
    }

    public static function providerName(string $provider): string
    {
        return self::PROVIDERS[$provider] ?? ucfirst($provider);
    }

    /** This person's plan, or null when it is not theirs */
    public static function plan(int $userID, int $subscriptionID): ?array
    {
        return Database::fetchOne(
            'SELECT s.*, t.tierName FROM tblSubscriptions s JOIN tblSubscriptionTiers t ON t.tierID = s.tierID
              WHERE s.subscriptionID = ? AND s.userID = ?',
            [$subscriptionID, $userID],
            'ii'
        );
    }

    /** The running plan, or else the last one that was ever paid for */
    public static function current(int $userID): ?array
    {
        $running = PaymentManager::getUserSubscription($userID);
        if ($running !== null) {
            return self::plan($userID, (int) $running['subscriptionID']);
        }
        $last = Database::fetchOne(
            "SELECT subscriptionID FROM tblSubscriptions WHERE userID = ? AND subscriptionStatus <> 'pending'
              ORDER BY subscriptionID DESC LIMIT 1",
            [$userID],
            'i'
        );

        return $last === null ? null : self::plan($userID, (int) $last['subscriptionID']);
    }

    public static function isRunning(array $plan): bool
    {
        return SubscriptionRenewals::state((int) $plan['subscriptionID']) !== 'over';
    }

    /** The day (Y-m-d) the paid period, or the trial, ends */
    public static function paidUntil(array $plan): string
    {
        $trial = (string) ($plan['trialEndsAt'] ?? '');
        if ($trial !== '' && ($plan['subscriptionStatus'] === 'trial' || $plan['currentPeriodStart'] === $plan['startDate'])
            && $plan['subscriptionStatus'] !== 'active') {
            return substr($trial, 0, 10);
        }

        return (string) $plan['currentPeriodEnd'];
    }

    /**
     * What the provider says now. Null when it cannot be asked.
     *
     * renews    it will take another payment
     * ended     cancelled for good
     * paused    stopped, and can be started again
     * next      next payment date (Y-m-d), if it says
     * price     each payment, with currency (Stripe only)
     *
     * @return array{renews: bool, ended: bool, paused: bool, next: ?string, price: ?string, currency: ?string}|null
     */
    public static function providerView(array $plan): ?array
    {
        $provider = self::providerOf($plan);
        if ($provider === null) {
            return null;
        }
        $id = (string) $plan['paymentProviderSubscriptionID'];
        $day = static fn (mixed $time): ?string => $time ? gmdate('Y-m-d', (int) $time) : null;
        try {
            if ($provider === 'paypal') {
                self::load('PayPal');
                $there = PayPalProvider::readSubscription($id);
                $status = (string) ($there['status'] ?? '');
                if (isset($there['error']) || $status === '') {
                    return null;
                }
                $next = strtotime((string) ($there['billing_info']['next_billing_time'] ?? ''));

                return [
                    'renews' => in_array($status, ['ACTIVE', 'APPROVED'], true),
                    'ended'  => in_array($status, ['CANCELLED', 'EXPIRED'], true),
                    'paused' => $status === 'SUSPENDED',
                    'next'   => $day($next === false ? null : $next),
                    'price'  => null,
                    'currency' => null,
                ];
            }
            self::load('Stripe');
            $there = StripeProvider::readSubscription($id);
            if ($there === null) {
                return null;
            }
            $ended = in_array($there['status'] ?? '', ['canceled', 'incomplete_expired'], true);
            $stopping = !empty($there['cancel_at_period_end']) || !empty($there['cancel_at']);
            $item = $there['items']['data'][0] ?? [];
            $currency = strtoupper((string) ($item['price']['currency'] ?? $there['currency'] ?? ''));
            $amount = $item['price']['unit_amount'] ?? null;

            return [
                'renews' => !$ended && !$stopping,
                'ended'  => $ended,
                'paused' => !$ended && $stopping,
                'next'   => $day(($there['status'] ?? '') === 'trialing'
                    ? ($there['trial_end'] ?? null)
                    : ($item['current_period_end'] ?? $there['current_period_end'] ?? null)),
                'price'  => $amount === null ? null
                    : number_format(in_array($currency, ['JPY', 'KRW', 'VND'], true) ? $amount : $amount / 100, 2, '.', ''),
                'currency' => $currency === '' ? null : $currency,
            ];
        } catch (\Throwable $e) {
            app_log('🚨 [SubscriptionBilling] provider could not be read: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * What turning renewal on again will cost and say. It is a new agreement,
     * so the same words are shown and stored.
     *
     * @return array{button: string, lines: list<string>, wording: string, token: string,
     *               price: string, taxAmount: string, taxRate: string, currency: string}|null
     */
    public static function resumeTerms(array $plan, array $view): ?array
    {
        $provider = self::providerOf($plan);
        if ($provider === null) {
            return null;
        }
        $price = number_format((float) $plan['amount'], 2, '.', '');
        $currency = (string) $plan['currency'];
        $tax = ['taxAmount' => '0.00', 'taxRate' => '0.00'];
        if ($provider === 'stripe') {
            // What Stripe will really charge, which is not always what we hold
            if ($view['price'] === null || $view['currency'] === null) {
                return null;
            }
            [$price, $currency] = [$view['price'], $view['currency']];
        } else {
            $agreed = Database::fetchOne(
                "SELECT taxAmount, taxRate FROM tblRenewalChoices WHERE subscriptionID = ? AND userID = ? AND autoRenew = 1
                  ORDER BY choiceID DESC LIMIT 1",
                [(int) $plan['subscriptionID'], (int) $plan['userID']],
                'ii'
            );
            $tax = $agreed ?? $tax;
        }

        $every = $plan['billingCycle'] === 'yearly' ? 'year' : 'month';
        $next = self::day(max($view['next'] ?? '', self::paidUntil($plan)));
        $amount = CheckoutTerms::money($price, $currency);
        $inVAT = (float) $tax['taxAmount'] > 0
            ? ', including ' . CheckoutTerms::money($tax['taxAmount'], $currency) . ' VAT' : '';
        $button = "Turn renewal on: pay {$amount} every {$every}, next on {$next}";
        $lines = [
            "Automatic renewal pays {$amount} every {$every}{$inVAT} with " . self::providerName($provider)
                . ". The next payment is about {$next}, and one every {$every} after that, until it is cancelled.",
            'If a renewal payment fails, your plan stays on for ' . SubscriptionRenewals::GRACE_DAYS . ' days and then ends.',
            'You can turn it off again on this page before any payment date.',
        ];
        $wording = implode("\n", array_merge([$button], $lines));

        return $tax + [
            'button'   => $button,
            'lines'    => $lines,
            'wording'  => $wording,
            'token'    => substr(hash('sha256', $wording), 0, 32),
            'price'    => $price,
            'currency' => $currency,
        ];
    }

    public static function day(string $date): string
    {
        return gmdate('j F Y', (int) strtotime($date . ' UTC'));
    }

    /**
     * The customer asks for renewal to stop. 'off' can be turned on again;
     * 'cancel' cannot. Either way the plan runs to the end of what was paid for.
     *
     * @return array{success: bool, message: string}
     */
    public static function stopRenewal(int $userID, int $subscriptionID, string $kind): array
    {
        $plan = self::plan($userID, $subscriptionID);
        if (!in_array($kind, ['off', 'cancel'], true) || $plan === null || self::providerOf($plan) === null
            || $plan['providerStoppedAt'] !== null || !self::isRunning($plan)) {
            return ['success' => false, 'message' => 'There is nothing to stop for this plan.'];
        }
        $provider = self::providerName((string) self::providerOf($plan));
        $until = self::day(self::paidUntil($plan));
        $words = ($kind === 'off' ? 'Turn automatic renewal off.' : 'Cancel the subscription.')
            . " The {$plan['tierName']} plan stays on until {$until} and nothing more is to be taken.";

        // Kept before PayPal or Stripe is asked, so a lost answer is not a lost request
        self::record($plan, false, [
            'price' => number_format((float) $plan['amount'], 2, '.', ''), 'taxAmount' => '0.00', 'taxRate' => '0.00',
            'currency' => (string) $plan['currency'], 'wording' => $words,
        ]);
        Database::query(
            "UPDATE tblSubscriptions SET providerStopAsked = IF(providerStopAsked = 'cancel', 'cancel', ?),
                providerStopTriedAt = NULL, providerStopAttempts = 0 WHERE subscriptionID = ?",
            [$kind, $subscriptionID],
            'si'
        );
        ActivityLogger::log($userID, 'subscription_stop_requested', 'payment', 'info',
            'Asked to stop renewal of subscription #' . $subscriptionID . ' (' . $kind . ')',
            ['subscriptionID' => $subscriptionID, 'kind' => $kind]);

        if (!self::stopAtProvider($subscriptionID)) {
            return ['success' => false, 'message' => "You asked to stop renewal, but {$provider}" . self::NOT_CONFIRMED];
        }

        return ['success' => true, 'message' => ($kind === 'off' ? 'Automatic renewal is off.' : 'Your subscription is cancelled.')
            . " {$provider} has confirmed it: nothing more will be taken. Your plan stays on until {$until}."];
    }

    /**
     * The customer agrees to renewal again. Nothing changes here unless the
     * provider confirms.
     *
     * @return array{success: bool, message: string}
     */
    public static function resumeRenewal(int $userID, int $subscriptionID, string $agreed): array
    {
        $no = static fn (string $message): array => ['success' => false, 'message' => $message];

        return self::locked($userID, static function () use ($userID, $subscriptionID, $agreed, $no): array {
            $plan = self::plan($userID, $subscriptionID);
            $account = Database::fetchOne('SELECT accountStatus FROM tblUsers WHERE userID = ?', [$userID], 'i');
            if ($plan === null || self::providerOf($plan) === null || ($account['accountStatus'] ?? '') !== 'active'
                || !self::isRunning($plan)) {
                return $no('Automatic renewal cannot be turned on for this plan.');
            }
            $key = (string) self::providerOf($plan);
            $name = self::providerName($key);
            $again = 'You can buy again when this plan ends, on ' . self::day(self::paidUntil($plan)) . '.';
            $view = self::providerView($plan);
            if ($view === null) {
                return $no("{$name} could not be asked just now, so nothing has changed. Please try again later.");
            }
            if ($view['ended']) {
                self::providerStopped($subscriptionID);
                return $no("{$name} cannot start this subscription again. {$again}");
            }
            $terms = self::resumeTerms($plan, $view);
            if ($terms === null || !hash_equals($terms['token'], $agreed)) {
                return $no('The price or the terms did not match what you were shown. Please check them and try again.');
            }

            self::load($name);
            try {
                BillingMode::assertTestMode($key);
                $enabled = $key === 'paypal' ? PayPalProvider::isEnabled() : StripeProvider::isEnabled();
            } catch (BillingModeException $e) {
                $enabled = false;
            }
            if (!$enabled) {
                return $no("Payments by {$name} are switched off at present, so renewal cannot be turned on. {$again}");
            }
            self::record($plan, true, $terms);

            $id = (string) $plan['paymentProviderSubscriptionID'];
            if (!$view['renews']) {
                $answer = $key === 'paypal'
                    ? PayPalProvider::resumeSubscription($id, 'Turned on by the customer')
                    : StripeProvider::setCancelAtPeriodEnd($id, false);
                if (!$answer['success']) {
                    return $no("{$name} would not turn renewal back on. {$again} If you think it should have worked, contact support.");
                }
            }
            Database::query(
                "UPDATE tblSubscriptions SET autoRenew = 1, nextBillingDate = ?, endDate = NULL, cancelledAt = NULL,
                    cancellationReason = NULL, providerStopAsked = NULL, providerStopTriedAt = NULL, providerStopAttempts = 0
                  WHERE subscriptionID = ?",
                [self::paidUntil($plan), $subscriptionID],
                'si'
            );
            ActivityLogger::log($userID, 'subscription_renewal_resumed', 'payment', 'info',
                'Automatic renewal turned on again for subscription #' . $subscriptionID, ['subscriptionID' => $subscriptionID]);

            return ['success' => true, 'message' => "Automatic renewal is on again. {$name} has confirmed it."];
        }) ?? $no('Another change to your plan is being made. Please try again in a moment.');
    }

    /**
     * Ask the provider to stop what this plan needs stopped: for good when the
     * plan has ended, the account is deleted or a cancellation was asked for;
     * a pause when the customer turned renewal off.
     *
     * @return bool False only when something needed stopping and was not confirmed
     */
    public static function stopAtProvider(int $subscriptionID): bool
    {
        $owner = Database::fetchOne('SELECT userID FROM tblSubscriptions WHERE subscriptionID = ?', [$subscriptionID], 'i');
        if ($owner === null) {
            return true;
        }
        try {
            return self::locked((int) $owner['userID'], static fn (): bool => self::stopLocked($subscriptionID)) ?? false;
        } catch (\Throwable $e) {
            app_log('🚨 [SubscriptionBilling] subscription ' . $subscriptionID . ' not stopped: ' . $e->getMessage());
            return false;
        }
    }

    private static function stopLocked(int $subscriptionID): bool
    {
        $plan = Database::fetchOne(
            'SELECT s.*, u.accountStatus FROM tblSubscriptions s JOIN tblUsers u ON u.userID = s.userID
              WHERE s.subscriptionID = ?',
            [$subscriptionID],
            'i'
        );
        $key = $plan === null ? null : self::providerOf($plan);
        if ($key === null || $plan['providerStoppedAt'] !== null) {
            return true;
        }
        $ended = in_array($plan['subscriptionStatus'], ['cancelled', 'expired'], true) || $plan['accountStatus'] === 'deleted';
        $kind = $ended ? 'cancel' : $plan['providerStopAsked'];
        if ($kind === null) {
            return true;
        }

        $name = self::providerName($key);
        $id = (string) $plan['paymentProviderSubscriptionID'];
        $reason = $plan['accountStatus'] === 'deleted' ? 'Account deleted' : ($ended ? 'Plan ended' : 'Asked by the customer');
        try {
            self::load($name);
            $answer = match (true) {
                $key === 'paypal' && $kind === 'off' => PayPalProvider::suspendSubscription($id, $reason),
                $key === 'paypal' => PayPalProvider::cancelSubscription($id, $reason),
                $kind === 'off' => StripeProvider::setCancelAtPeriodEnd($id, true),
                default => StripeProvider::cancelSubscription($id),
            };
        } catch (\Throwable $e) {
            $answer = ['success' => false, 'message' => $e->getMessage()];
        }

        if (!$answer['success']) {
            Database::query(
                'UPDATE tblSubscriptions SET providerStopAttempts = providerStopAttempts + 1,
                    providerStopTriedAt = UTC_TIMESTAMP() WHERE subscriptionID = ?',
                [$subscriptionID],
                'i'
            );
            // The first failure, then once a day or so: not on every try
            if ((int) $plan['providerStopAttempts'] % 24 === 0) {
                ActivityLogger::log((int) $plan['userID'], 'subscription_stop_failed', 'payment', 'critical',
                    $name . ' has not confirmed that subscription #' . $subscriptionID . ' is stopped. It may still take money.',
                    ['subscriptionID' => $subscriptionID, 'kind' => $kind]);
            }
            return false;
        }

        self::markStopped($plan, $kind);
        ActivityLogger::log((int) $plan['userID'], 'subscription_stop_confirmed', 'payment', 'info',
            $name . ' confirmed stopping subscription #' . $subscriptionID . ' (' . $kind . ')',
            ['subscriptionID' => $subscriptionID, 'kind' => $kind]);

        return true;
    }

    /**
     * Write down what the provider confirmed. An ended plan keeps its autoRenew:
     * it is what lets a payment the provider had already taken bring it back.
     */
    private static function markStopped(array $plan, string $kind): void
    {
        $id = (int) $plan['subscriptionID'];
        if (in_array($plan['subscriptionStatus'], self::LIVE, true)) {
            Database::query(
                "UPDATE tblSubscriptions SET autoRenew = 0, nextBillingDate = NULL, endDate = ?,
                    cancelledAt = IF(? = 'cancel', COALESCE(cancelledAt, UTC_TIMESTAMP()), cancelledAt)
                  WHERE subscriptionID = ?",
                [self::paidUntil($plan), $kind, $id],
                'ssi'
            );
        }
        Database::query(
            "UPDATE tblSubscriptions SET providerStopAsked = NULL, providerStopTriedAt = NULL, providerStopAttempts = 0,
                providerStoppedAt = IF(? = 'cancel', UTC_TIMESTAMP(), NULL) WHERE subscriptionID = ?",
            [$kind, $id],
            'si'
        );
        SubscriptionRenewals::expireOverdue((int) $plan['userID']);
    }

    /**
     * The provider says a subscription is cancelled for good. What was paid for
     * is kept; nothing renews.
     *
     * @return bool False when the plan is not one that can be running (the
     *              caller then records the status in the ordinary way)
     */
    public static function providerStopped(int $subscriptionID): bool
    {
        $plan = Database::fetchOne('SELECT * FROM tblSubscriptions WHERE subscriptionID = ?', [$subscriptionID], 'i');
        if ($plan === null || in_array($plan['subscriptionStatus'], ['pending', 'paused'], true)) {
            return false;
        }
        self::markStopped($plan, 'cancel');
        ActivityLogger::log((int) $plan['userID'], 'subscription_stopped_at_provider', 'payment', 'info',
            'Subscription #' . $subscriptionID . ' was cancelled at the payment provider; paid time is kept',
            ['subscriptionID' => $subscriptionID]);

        return true;
    }

    /** At once, for every plan of a person that needs it (account deletion) */
    public static function stopForUser(int $userID): void
    {
        foreach (Database::fetchAll(
            'SELECT subscriptionID FROM tblSubscriptions WHERE userID = ? AND providerStoppedAt IS NULL
                AND paymentProviderSubscriptionID IS NOT NULL',
            [$userID],
            'i'
        ) as $row) {
            self::stopAtProvider((int) $row['subscriptionID']);
        }
    }

    /**
     * The billing job's step: everything not yet confirmed stopped. Waits an
     * hour longer after each failure, up to a day, and never gives up.
     *
     * @return array{stopped: int, failed: int}
     */
    public static function retryStops(int $limit = 50): array
    {
        $done = ['stopped' => 0, 'failed' => 0];
        $rows = Database::fetchAll(
            "SELECT s.subscriptionID FROM tblSubscriptions s JOIN tblUsers u ON u.userID = s.userID
              WHERE s.providerStoppedAt IS NULL AND s.paymentProviderSubscriptionID IS NOT NULL
                AND s.paymentMethod IN ('paypal', 'stripe')
                AND (s.providerStopAsked IS NOT NULL OR s.subscriptionStatus IN ('cancelled', 'expired')
                     OR u.accountStatus = 'deleted')
                AND (s.providerStopTriedAt IS NULL
                     OR s.providerStopTriedAt <= UTC_TIMESTAMP() - INTERVAL LEAST(s.providerStopAttempts, 24) HOUR)
              ORDER BY s.providerStopTriedAt, s.subscriptionID LIMIT " . max(1, $limit)
        );
        foreach ($rows as $row) {
            $done[self::stopAtProvider((int) $row['subscriptionID']) ? 'stopped' : 'failed']++;
        }

        // PayPal subscriptions a deleted account started and never finished
        foreach (Database::fetchAll(
            "SELECT DISTINCT c.userID FROM tblRenewalChoices c JOIN tblUsers u ON u.userID = c.userID
              WHERE u.accountStatus = 'deleted' AND c.provider = 'paypal' AND c.subscriptionID IS NULL
                AND c.closedAt IS NULL AND c.providerSubscriptionID IS NOT NULL LIMIT " . max(1, $limit)
        ) as $row) {
            self::load('PayPal');
            if (PayPalProvider::settleEarlierSubscriptions((int) $row['userID']) !== null) {
                $done['failed']++;
            }
        }

        return $done;
    }

    private static function record(array $plan, bool $renews, array $terms): void
    {
        CheckoutTerms::record((int) $plan['userID'], (int) $plan['tierID'],
            $plan['billingCycle'] === 'yearly' ? 'yearly' : 'monthly', $renews, (string) self::providerOf($plan),
            $terms, (int) $plan['subscriptionID']);
    }

    private static function load(string $name): void
    {
        require_once __DIR__ . DIRECTORY_SEPARATOR . $name . 'Provider.php';
    }

    /** One change at a time per person. Null when the lock could not be had */
    private static function locked(int $userID, callable $work): mixed
    {
        $name = 'signula_billing_' . $userID;
        if ((int) (Database::fetchOne('SELECT GET_LOCK(?, 20) AS got', [$name], 's')['got'] ?? 0) !== 1) {
            return null;
        }
        try {
            return $work();
        } finally {
            Database::fetchOne('SELECT RELEASE_LOCK(?) AS done', [$name], 's');
        }
    }
}
