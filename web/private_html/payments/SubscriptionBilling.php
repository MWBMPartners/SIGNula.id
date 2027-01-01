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
        if ($running === null || (float) $running['monthlyPrice'] <= 0 && (float) $running['yearlyPrice'] <= 0) {
            $paused = Database::fetchOne(
                "SELECT subscriptionID FROM tblSubscriptions WHERE userID = ? AND subscriptionStatus = 'paused'
                    AND paymentProviderSubscriptionID IS NOT NULL AND providerStoppedAt IS NULL
                  ORDER BY subscriptionID DESC LIMIT 1",
                [$userID],
                'i'
            );
            if ($paused !== null) {
                return self::plan($userID, (int) $paused['subscriptionID']);
            }
        }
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

    /**
     * Whether it is certain that the provider will take nothing more. A plan
     * that has ended here is certain only once the provider has said so.
     */
    public static function stopConfirmed(array $plan): bool
    {
        return $plan['providerStoppedAt'] !== null || ((int) $plan['autoRenew'] === 0 && $plan['providerStopAsked'] === null
            && (int) $plan['providerStopAttempts'] === 0 && in_array($plan['subscriptionStatus'], self::LIVE, true)
            && self::isRunning($plan));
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
     * collecting Stripe is still trying to take a payment
     * behind     a renewal payment has failed and not yet succeeded
     *
     * @return array{renews: bool, behind: bool, collecting: bool, ended: bool, paused: bool, next: ?string, price: ?string, currency: ?string}|null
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
                    'behind' => (int) ($there['billing_info']['failed_payments_count'] ?? 0) > 0,
                    'collecting' => false,
                    'ended'  => in_array($status, ['CANCELLED', 'EXPIRED'], true),
                    'paused' => $status === 'SUSPENDED',
                    'next'   => $day($next === false ? null : $next),
                    'price'  => null,
                    'currency' => null,
                    'priceID' => null,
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
            $collecting = !$ended && self::collecting($there);
            $currency = strtoupper((string) ($item['price']['currency'] ?? $there['currency'] ?? ''));
            $amount = $item['price']['unit_amount'] ?? null;

            return [
                'renews' => !$ended && !$stopping,
                'behind' => in_array($there['status'] ?? '', ['past_due', 'unpaid'], true),
                'collecting' => $collecting,
                'ended'  => $ended,
                'paused' => !$ended && $stopping,
                'next'   => $day(($there['status'] ?? '') === 'trialing'
                    ? ($there['trial_end'] ?? null)
                    : ($item['current_period_end'] ?? $there['current_period_end'] ?? null)),
                'price'  => $amount === null ? null
                    : number_format(in_array($currency, ['JPY', 'KRW', 'VND'], true) ? $amount : $amount / 100, 2, '.', ''),
                'currency' => $currency === '' ? null : $currency,
                'priceID' => $item['price']['id'] ?? null,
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
        // A change of plan may already be in force at Stripe
        self::load('PlanChanges', '');
        $plan = PlanChanges::asBilled($plan, $view['priceID'] ?? null);
        $price = number_format((float) $plan['amount'], 2, '.', '');
        $currency = (string) $plan['currency'];
        if ($provider === 'stripe') {
            // What Stripe will really charge, which is not always what we hold
            if ($view['price'] === null || $view['currency'] === null) {
                return null;
            }
            [$price, $currency] = [$view['price'], $view['currency']];
        }
        // The VAT within each payment follows the settings now, not those at sign-up
        $vat = Vat::split((float) $price);
        $tax = ['taxAmount' => $vat['taxAmount'], 'taxRate' => $vat['taxRate']];

        $every = $plan['billingCycle'] === 'yearly' ? 'year' : 'month';
        $next = max($view['next'] ?? '', self::paidUntil($plan));
        // Never a date that has passed: the payment owed is then due at once
        $due = $next < gmdate('Y-m-d');
        $next = self::day($next);
        $amount = CheckoutTerms::money($price, $currency);
        $inVAT = (float) $tax['taxAmount'] > 0
            ? ', including ' . CheckoutTerms::money($tax['taxAmount'], $currency) . ' VAT' : '';
        $button = "Turn renewal on: pay {$amount} every {$every}" . ($due ? '' : ", next on {$next}");
        $lines = [
            "Automatic renewal pays {$amount} every {$every}{$inVAT} with " . self::providerName($provider) . '. '
                . ($due ? "The payment that is owed may be taken as soon as renewal is on, and then one every {$every}, until it is cancelled."
                    : "The next payment is about {$next}, and one every {$every} after that, until it is cancelled."),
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

    /**
     * Has Stripe a payment it is still trying to take? Setting a subscription
     * to stop at the period end does not stop that one; cancelling does.
     */
    public static function collecting(array $there): bool
    {
        return in_array($there['status'] ?? '', ['past_due', 'unpaid', 'incomplete'], true)
            || in_array($there['latest_invoice']['status'] ?? '', ['draft', 'open'], true);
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
        // The request is written and carried out under one lock, so another
        // change (turning renewal on, say) cannot wipe it half way
        return self::locked($userID, static function () use ($userID, $subscriptionID, $kind): array {
            $plan = self::plan($userID, $subscriptionID);
            $paused = ($plan['subscriptionStatus'] ?? '') === 'paused';
            if (!in_array($kind, ['off', 'cancel'], true) || $plan === null || self::providerOf($plan) === null
                || $plan['providerStoppedAt'] !== null || (!$paused && !self::isRunning($plan))) {
                return ['success' => false, 'message' => 'There is nothing to stop for this plan.'];
            }
            $provider = self::providerName((string) self::providerOf($plan));
            $overdue = !$paused && self::overdue($plan);
            $until = self::day(self::paidUntil($plan));
            // A paused plan, or one whose paid time is over, has nothing to turn back on
            $asked = $paused || $overdue ? 'cancel' : $kind;
            $words = ($kind === 'off' ? 'Turn automatic renewal off.' : 'Cancel the subscription.') . ' ' . match (true) {
                $paused => "The {$plan['tierName']} plan is paused and nothing more is to be taken.",
                $overdue => "The paid time ended on {$until}, so the {$plan['tierName']} plan ends now and nothing more is to be taken.",
                default => "The {$plan['tierName']} plan stays on until {$until} and nothing more is to be taken.",
            };

            // A planned change of plan goes with the renewal
            self::load('PlanChanges', '');
            $change = PlanChanges::open($subscriptionID);

            // Kept before PayPal or Stripe is asked, so a lost answer is not a lost request
            self::record($plan, false, self::stopTerms($plan, $words));
            self::ask($subscriptionID, $asked);
            ActivityLogger::log($userID, 'subscription_stop_requested', 'payment', 'info',
                'Asked to stop renewal of subscription #' . $subscriptionID . ' (' . $kind . ')',
                ['subscriptionID' => $subscriptionID, 'kind' => $kind]);

            require_once __DIR__ . DIRECTORY_SEPARATOR . 'PlanNotices.php';
            if (!self::stopLocked($subscriptionID)) {
                $unconfirmed = "You asked to stop renewal, but {$provider}" . self::NOT_CONFIRMED;
                PlanNotices::renewalStopped($subscriptionID, $asked === 'cancel', $unconfirmed);
                return ['success' => false, 'message' => $unconfirmed];
            }

            $now = self::plan($userID, $subscriptionID);
            $cancelled = $now['providerStoppedAt'] !== null;
            $message = ($cancelled ? 'Your subscription is cancelled.' : 'Automatic renewal is off.')
                . " {$provider} has confirmed it: nothing more will be taken.";
            if ($cancelled && $kind === 'off' && !$paused && !$overdue) {
                $message .= " {$provider} was still collecting a payment, so the subscription had to be cancelled "
                    . 'rather than paused: it cannot be turned on again.';
            }
            // Once its date has passed the new price is already in force
            if ($change !== null && $change['effectiveAt'] > gmdate('Y-m-d H:i:s')) {
                $message .= " The change to the {$change['toName']} plan, paid {$change['toCycle']}, has been dropped.";
            }
            if (!$paused) {
                $message .= self::isRunning($now) ? " Your plan stays on until {$until}."
                    : " Your paid time ended on {$until}, so the plan has ended. If a payment had already been taken "
                        . 'before this, the plan comes back on for the time it paid for once we are told of it.';
            }
            PlanNotices::renewalStopped($subscriptionID, $cancelled, $message);

            return ['success' => true, 'message' => $message];
        }) ?? ['success' => false, 'message' => 'Another change to your plan is being made, so nothing was stopped. '
            . 'Please try again in a moment.'];
    }

    /** Whether the paid time, or the trial, is already over */
    public static function overdue(array $plan): bool
    {
        return self::paidUntil($plan) < gmdate('Y-m-d');
    }

    private static function stopTerms(array $plan, string $words): array
    {
        return ['price' => number_format((float) $plan['amount'], 2, '.', ''), 'taxAmount' => '0.00', 'taxRate' => '0.00',
            'currency' => (string) $plan['currency'], 'wording' => $words];
    }

    /** Put a stop request on a plan. A cancellation already asked for stays one */
    private static function ask(int $subscriptionID, string $kind): void
    {
        self::dropChange($subscriptionID);
        Database::query(
            "UPDATE tblSubscriptions SET providerStopAsked = IF(providerStopAsked = 'cancel', 'cancel', ?),
                providerStopTriedAt = NULL, providerStopAttempts = 0 WHERE subscriptionID = ?",
            [$kind, $subscriptionID],
            'si'
        );
    }

    /**
     * A customer has asked for their account to be deleted: renewal stops now,
     * not when the account goes. It is paused where the provider allows, so
     * they can turn it on again themselves if they cancel the request. Paid
     * features are not touched.
     *
     * Each request is written and sent under the same lock as turning renewal
     * on, so neither can undo the other half way.
     *
     * @return array{had: bool, confirmed: bool, ended: bool, unfinished: bool}
     *         had: there was something to stop; ended: a plan ended at once;
     *         unfinished: a PayPal subscription never finished is still open
     */
    public static function stopForDeletionRequest(int $userID): array
    {
        // First, so that one found to have been paid is a plan by the time of the loop
        try {
            self::load('PayPal');
            // Asking for deletion stops renewal, one approved and not yet paid included
            PayPalProvider::settleEarlierSubscriptions($userID, true);
        } catch (\Throwable $e) {
            app_log('🚨 [SubscriptionBilling] unfinished PayPal subscriptions not settled: ' . $e->getMessage());
        }

        $stop = static function (bool $send) use ($userID): array {
            $result = ['had' => false, 'confirmed' => true, 'ended' => false];
            $rows = Database::fetchAll(
                "SELECT * FROM tblSubscriptions WHERE userID = ? AND providerStoppedAt IS NULL
                    AND paymentProviderSubscriptionID IS NOT NULL AND paymentMethod IN ('paypal', 'stripe')",
                [$userID],
                'i'
            );
            foreach ($rows as $plan) {
                $id = (int) $plan['subscriptionID'];
                $live = in_array($plan['subscriptionStatus'], [...self::LIVE, 'paused', 'pending'], true);
                try {
                    if ($live) {
                        $result['had'] = true;
                        self::record($plan, false, self::stopTerms($plan,
                            'Turn automatic renewal off, because the account is to be deleted.'));
                        // Written first: if the provider cannot be asked now, the billing job asks
                        self::ask($id, $plan['subscriptionStatus'] === 'pending' ? 'cancel' : 'off');
                    }
                    // An ended plan not confirmed could still be charged too
                    if (!$send || !self::stopLocked($id)) {
                        $result['had'] = true;
                        $result['confirmed'] = false;
                    }
                    if ($live && in_array($plan['subscriptionStatus'], self::LIVE, true) && !self::isRunning($plan)) {
                        $result['ended'] = true;
                    }
                } catch (\Throwable $e) {
                    app_log('🚨 [SubscriptionBilling] subscription ' . $id . ' not stopped at deletion request: ' . $e->getMessage());
                    $result = ['had' => true, 'confirmed' => false] + $result;
                }
            }

            return $result;
        };
        // Another change is still running: keep the requests for the billing job
        $result = self::locked($userID, static fn (): array => $stop(true)) ?? $stop(false);

        $result['unfinished'] = (bool) Database::fetchOne(
            "SELECT choiceID FROM tblRenewalChoices WHERE userID = ? AND provider = 'paypal' AND subscriptionID IS NULL
                AND closedAt IS NULL AND providerSubscriptionID IS NOT NULL LIMIT 1",
            [$userID],
            'i'
        );

        return $result;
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
            if (PaymentManager::deletionPending($userID)) {
                return $no('Your account is due to be deleted, so renewal cannot be turned on. Cancel the deletion '
                    . 'request in your privacy settings first.');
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
            // What is recorded as agreed names the same plan and period as the words
            self::load('PlanChanges', '');
            $plan = PlanChanges::asBilled($plan, $view['priceID'] ?? null);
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
                // The reply can be lost after the change was made, so look again
                $after = self::providerView($plan);
                if ($after !== null && !$after['renews']) {
                    return $no("{$name} would not turn renewal back on. {$again} If you think it should have worked, contact support.");
                }
                if ($after === null && !$answer['success']) {
                    // Unknown: nothing may be taken that the customer was not told of
                    self::record($plan, false, self::stopTerms($plan,
                        'Turn automatic renewal off again: turning it on could not be confirmed.'));
                    self::ask($subscriptionID, 'off');
                    return $no("{$name} did not answer, so we cannot tell whether renewal was turned on. So that nothing "
                        . "is taken without your knowing, we are turning it off again and keep trying until {$name} confirms."
                        . (self::overdue($plan) ? ' As your paid time has ended, that ends the plan.' : ''));
                }
            }
            Database::query(
                "UPDATE tblSubscriptions SET autoRenew = 1, nextBillingDate = ?, endDate = NULL, cancelledAt = NULL,
                    cancellationReason = NULL, providerStopAsked = NULL, providerStopTriedAt = NULL, providerStopAttempts = 0
                  WHERE subscriptionID = ?",
                [self::paidUntil($plan), $subscriptionID],
                'si'
            );
            require_once __DIR__ . DIRECTORY_SEPARATOR . 'PlanNotices.php';
            PlanNotices::renewalResumed($subscriptionID);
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
        self::dropChange($subscriptionID);
        // Paused, or the paid time is over: nothing to keep for turning on again
        if ($kind === 'off' && ($plan['subscriptionStatus'] === 'paused' || self::overdue($plan))) {
            $kind = 'cancel';
        }

        $name = self::providerName($key);
        $id = (string) $plan['paymentProviderSubscriptionID'];
        $reason = $plan['accountStatus'] === 'deleted' ? 'Account deleted' : ($ended ? 'Plan ended' : 'Asked by the customer');
        try {
            self::load($name);
            if ($key === 'stripe' && $kind === 'off') {
                $there = StripeProvider::readSubscription($id);
                if ($there === null) {
                    throw new RuntimeException('Stripe could not be asked');
                }
                // Or a planned plan change Stripe will not let go of after
                // three tries: cancelling does not depend on that
                if (self::collecting($there)
                    || ((int) $plan['providerStopAttempts'] >= 3 && StripeProvider::scheduleOf($there) !== null)) {
                    $kind = 'cancel';
                }
            }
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
            // The first failure, then at most once a day: not on every try
            if (!Database::fetchOne(
                "SELECT logID FROM tblActivityLog WHERE userID = ? AND activityType = 'subscription_stop_failed'
                    AND description LIKE ? AND createdAt > NOW() - INTERVAL 1 DAY LIMIT 1",
                [(int) $plan['userID'], '%subscription #' . $subscriptionID . ' is stopped%'],
                'is'
            )) {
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
        self::dropChange($id);
        if (in_array($plan['subscriptionStatus'], [...self::LIVE, 'paused'], true)) {
            // STOPPED_REASON lets a payment taken before the stop still give its period
            Database::query(
                "UPDATE tblSubscriptions SET autoRenew = 0, nextBillingDate = NULL, endDate = ?,
                    cancelledAt = IF(? = 'cancel', COALESCE(cancelledAt, UTC_TIMESTAMP()), cancelledAt),
                    cancellationReason = IF(COALESCE(cancellationReason, '') = '', ?, cancellationReason)
                  WHERE subscriptionID = ?",
                [self::paidUntil($plan), $kind, SubscriptionRenewals::STOPPED_REASON, $id],
                'sssi'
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
        // The provider has said so: written even if the lock cannot be had
        $write = static function () use ($subscriptionID): bool {
            self::markStopped(Database::fetchOne('SELECT * FROM tblSubscriptions WHERE subscriptionID = ?',
                [$subscriptionID], 'i'), 'cancel');
            return true;
        };
        self::locked((int) $plan['userID'], $write) ?? $write();
        ActivityLogger::log((int) $plan['userID'], 'subscription_stopped_at_provider', 'payment', 'info',
            'Subscription #' . $subscriptionID . ' was cancelled at the payment provider; paid time is kept',
            ['subscriptionID' => $subscriptionID]);

        return true;
    }

    /**
     * The daily check: bring one plan into line with what the provider says now.
     * Only what the provider confirms is written.
     *
     * @return string|null 'ended', 'behind', 'stopped', 'stopping again', 'same',
     *                     or null when the provider could not be asked
     */
    public static function reconcile(int $subscriptionID): ?string
    {
        $owner = Database::fetchOne('SELECT userID FROM tblSubscriptions WHERE subscriptionID = ?', [$subscriptionID], 'i');
        if ($owner === null) {
            return 'same';
        }

        return self::locked((int) $owner['userID'], static function () use ($subscriptionID): ?string {
            $plan = Database::fetchOne('SELECT * FROM tblSubscriptions WHERE subscriptionID = ?', [$subscriptionID], 'i');
            $view = self::providerView($plan);
            if ($view === null) {
                return null;
            }
            $key = (string) self::providerOf($plan);
            $status = (string) $plan['subscriptionStatus'];
            $live = in_array($status, self::LIVE, true);
            $seen = 'daily check:' . $subscriptionID . ':' . $plan['currentPeriodEnd'];

            if ($view['ended']) {
                if ($plan['providerStoppedAt'] !== null) {
                    return 'same';
                }
                self::providerStopped($subscriptionID);
                return 'ended';
            }
            if (!$live) {
                return 'same';
            }
            if ((int) $plan['autoRenew'] === 0) {
                // Shown as off, yet the provider would take money: stop it again
                if (!$view['renews'] || $plan['providerStopAsked'] !== null || $plan['providerStoppedAt'] !== null) {
                    return 'same';
                }
                ActivityLogger::log((int) $plan['userID'], 'subscription_renewing_after_stop', 'payment', 'critical',
                    self::providerName($key) . ' would still charge subscription #' . $subscriptionID
                        . ', which does not renew here. It is being stopped again.', ['subscriptionID' => $subscriptionID]);
                self::ask($subscriptionID, 'off');
                self::stopLocked($subscriptionID);
                return 'stopping again';
            }
            if ($view['behind']) {
                if ($status !== 'active') {
                    return 'same';
                }
                PaymentManager::applyWebhookTransition($subscriptionID, 'past_due', $key, 'webhook_past_due',
                    'The daily check found a failed payment', $seen);
                return 'behind';
            }
            // Stopped at the provider (its own website, say), with paid time left
            if ($view['paused'] && $plan['providerStopAsked'] === null && !self::overdue($plan)) {
                self::markStopped($plan, 'off');
                ActivityLogger::log((int) $plan['userID'], 'subscription_stopped_at_provider', 'payment', 'info',
                    'Automatic renewal of subscription #' . $subscriptionID . ' is off at the payment provider',
                    ['subscriptionID' => $subscriptionID]);
                return 'stopped';
            }

            return 'same';
        });
    }

    /**
     * The daily check, run by the billing job: what a provider has done that no
     * message told us of, and sign-ups started and never finished. Each is
     * looked at once a day; one past its paid-to date, hourly until it ends.
     *
     * @return array{checked: int, unread: int, payments: int, unfinished: int, checkouts: int}
     */
    public static function dailyCheck(int $limit = 50): array
    {
        $done = ['checked' => 0, 'unread' => 0, 'payments' => 0, 'unfinished' => 0, 'checkouts' => 0];
        $limit = max(1, $limit);
        // A day since the last look; a failed look is tried again in an hour
        $due = static fn (string $t): string => "({$t}providerCheckedAt IS NULL
            OR {$t}providerCheckedAt < UTC_TIMESTAMP() - INTERVAL 23 HOUR)";
        $stamp = static function (string $table, string $key, int $id, bool $read): void {
            Database::query("UPDATE {$table} SET providerCheckedAt = UTC_TIMESTAMP() - INTERVAL ? HOUR WHERE {$key} = ?",
                [$read ? 0 : 22, $id], 'ii');
        };

        // Money first: it can move a paid-to date before anything expires. A
        // stopped plan is looked at until its payments have been read once, a
        // day or more after the stop, so none taken just before it is missed
        $plans = Database::fetchAll(
            "SELECT * FROM tblSubscriptions
              WHERE paymentMethod IN ('paypal', 'stripe') AND COALESCE(paymentProviderSubscriptionID, '') <> ''
                AND ((providerStoppedAt IS NOT NULL AND providerFinalReadAt IS NULL)
                    OR (providerStoppedAt IS NULL AND (subscriptionStatus IN ('active', 'trial', 'past_due', 'grace')
                        OR (subscriptionStatus IN ('expired', 'cancelled') AND cancellationReason IN (?, ?, ?)))))
                AND (" . $due('') . "
                    OR providerStoppedAt > providerCheckedAt
                    OR (providerStoppedAt IS NULL AND currentPeriodEnd < CURDATE()
                        AND providerCheckedAt < UTC_TIMESTAMP() - INTERVAL 50 MINUTE))
              ORDER BY providerCheckedAt, currentPeriodEnd LIMIT {$limit}",
            [SubscriptionRenewals::ENDED_REASON, SubscriptionRenewals::UNPAID_REASON, SubscriptionRenewals::STOPPED_REASON],
            'sss'
        );
        foreach ($plans as $plan) {
            $id = (int) $plan['subscriptionID'];
            $money = $seen = null;
            try {
                $money = self::recordMissedPayments($plan);
                // Nothing is changed or cancelled on a plan whose money is unknown
                $seen = $money === null ? null : self::reconcile($id);
                $done['payments'] += (int) $money;
            } catch (\Throwable $e) {
                self::logCheckFailure('subscription #' . $id, $e);
            }
            $read = $money !== null && $seen !== null;
            $done[$read ? 'checked' : 'unread']++;
            Database::query(
                'UPDATE tblSubscriptions SET providerUnreadSince = IF(?, NULL, COALESCE(providerUnreadSince, UTC_TIMESTAMP())),
                    providerFinalReadAt = IF(? AND providerStoppedAt <= UTC_TIMESTAMP() - INTERVAL 1 DAY,
                        UTC_TIMESTAMP(), providerFinalReadAt) WHERE subscriptionID = ?',
                [(int) ($money !== null), (int) ($money !== null), $id],
                'iii'
            );
            // One long stopped and still unreadable (unknown there) is asked daily
            $old = $plan['providerStoppedAt'] !== null && $plan['providerStoppedAt'] < gmdate('Y-m-d H:i:s', time() - 30 * 86400);
            $stamp('tblSubscriptions', 'subscriptionID', $id, $read || $old);
        }

        // PayPal sign-ups a day old with no plan: switched on if paid for, else closed
        $choices = Database::fetchAll(
            "SELECT c.choiceID, c.userID, (u.accountStatus = 'deleted' OR " . PaymentManager::deletionPendingSql('u')
                . ") AS leaving FROM tblRenewalChoices c
               JOIN tblUsers u ON u.userID = c.userID
              WHERE c.provider = 'paypal' AND c.providerSubscriptionID IS NOT NULL
                AND c.subscriptionID IS NULL AND c.closedAt IS NULL
                AND c.agreedAt < UTC_TIMESTAMP() - INTERVAL 1 DAY AND " . $due('c.') . "
              ORDER BY c.providerCheckedAt IS NOT NULL, c.providerCheckedAt, c.choiceID LIMIT {$limit}"
        );
        foreach ($choices as $choice) {
            $id = (int) $choice['choiceID'];
            try {
                self::load('PayPal');
                $settled = PayPalProvider::tidyUnfinished((int) $choice['userID'], $id, (bool) $choice['leaving']);
            } catch (\Throwable $e) {
                $settled = false;
                self::logCheckFailure('an unfinished PayPal subscription', $e);
            }
            $done[$settled ? 'unfinished' : 'unread']++;
            $stamp('tblRenewalChoices', 'choiceID', $id, $settled);
        }

        // Card checkouts we never heard the end of. Stripe closes them within a day
        $pending = Database::fetchAll(
            "SELECT paymentID, transactionID FROM tblPayments
              WHERE paymentProvider = 'stripe' AND status = 'pending' AND transactionID LIKE 'cs\\_%'
                AND createdAt < NOW() - INTERVAL 25 HOUR AND createdAt > NOW() - INTERVAL 30 DAY
              ORDER BY createdAt DESC LIMIT {$limit}"
        );
        foreach ($pending as $payment) {
            try {
                self::load('Stripe');
                $outcome = StripeProvider::settleCheckout((string) $payment['transactionID']);
            } catch (\Throwable $e) {
                $outcome = 'unreadable';
                self::logCheckFailure('a card checkout', $e);
            }
            if ($outcome === 'paid' || $outcome === 'expired') {
                $done['checkouts']++;
            } elseif ($outcome === 'unreadable') {
                $done['unread']++;
            }
        }

        return $done;
    }

    /**
     * Payments the provider took that are not on record here.
     *
     * @return int|null How many were recorded; null when the provider could not be asked
     */
    private static function recordMissedPayments(array $plan): ?int
    {
        $known = static fn (string $id): bool => $id === ''
            || Database::fetchOne('SELECT paymentID FROM tblPayments WHERE transactionID = ?', [$id], 's') !== null;
        $there = (string) $plan['paymentProviderSubscriptionID'];
        $found = 0;
        if (self::providerOf($plan) === 'stripe') {
            self::load('Stripe');
            $invoices = StripeProvider::paidInvoices($there);
            if ($invoices === null) {
                return null;
            }
            foreach ($invoices as $invoice) {
                // The first invoice is the checkout's payment, not a renewal
                if ((int) ($invoice['amount_paid'] ?? 0) <= 0 || ($invoice['billing_reason'] ?? '') === 'subscription_create'
                    || $known((string) ($invoice['id'] ?? ''))) {
                    continue;
                }
                if (!(StripeProvider::recordPaidInvoice($invoice)['success'] ?? false)) {
                    return null;
                }
                $found++;
            }
            return $found;
        }

        self::load('PayPal');
        $sales = PayPalProvider::listPayments($there, (string) ($plan['currentPeriodStart'] ?? $plan['startDate']));
        if ($sales === null) {
            return null;
        }
        foreach ($sales as $sale) {
            $id = (string) ($sale['id'] ?? '');
            $gross = $sale['amount_with_breakdown']['gross_amount'] ?? [];
            if (($sale['status'] ?? '') !== 'COMPLETED' || (float) ($gross['value'] ?? 0) <= 0 || $known($id)) {
                continue;
            }
            $result = PayPalProvider::recordSale($there, $id, (float) $gross['value'],
                strtoupper((string) ($gross['currency_code'] ?? '')), $sale['time'] ?? null, 'check:' . $id);
            if (!($result['success'] ?? false)) {
                return null;
            }
            $found++;
        }

        return $found;
    }

    private static function logCheckFailure(string $what, \Throwable $e): void
    {
        ActivityLogger::log(null, 'billing_daily_check_error', 'payment', 'error',
            'The daily check failed on ' . $what . ': ' . $e->getMessage());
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
     * @return array{stopped: int, failed: int, waiting: int} waiting: every
     *         plan with a stop that has failed and is not yet confirmed
     */
    public static function retryStops(int $limit = 50): array
    {
        $done = ['stopped' => 0, 'failed' => 0];
        self::stopForPendingDeletions($limit);
        $rows = Database::fetchAll(
            "SELECT s.subscriptionID FROM tblSubscriptions s JOIN tblUsers u ON u.userID = s.userID
              WHERE s.providerStoppedAt IS NULL AND s.paymentProviderSubscriptionID IS NOT NULL
                AND s.paymentMethod IN ('paypal', 'stripe')
                AND (s.providerStopAsked IS NOT NULL OR s.subscriptionStatus IN ('cancelled', 'expired')
                     OR u.accountStatus = 'deleted')
                -- A plan ended for non-payment is not cancelled for up to 3 days while
                -- its payments cannot be read: one of them may have paid for it
                AND NOT (s.providerStopAsked IS NULL AND u.accountStatus <> 'deleted'
                     AND COALESCE(s.cancellationReason, '') IN (?, ?)
                     AND COALESCE(s.providerUnreadSince > UTC_TIMESTAMP() - INTERVAL 3 DAY, 0))
                AND (s.providerStopTriedAt IS NULL
                     OR s.providerStopTriedAt <= UTC_TIMESTAMP() - INTERVAL LEAST(s.providerStopAttempts, 24) HOUR)
              ORDER BY s.providerStopTriedAt, s.subscriptionID LIMIT " . max(1, $limit),
            [SubscriptionRenewals::ENDED_REASON, SubscriptionRenewals::UNPAID_REASON],
            'ss'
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
            if (PayPalProvider::settleEarlierSubscriptions((int) $row['userID'], true) !== null) {
                $done['failed']++;
            }
        }

        $done['waiting'] = (int) (Database::fetchOne(
            'SELECT COUNT(*) AS n FROM tblSubscriptions WHERE providerStoppedAt IS NULL AND providerStopAttempts > 0'
        )['n'] ?? 0);

        return $done;
    }

    /**
     * No account waiting to be deleted keeps renewing: one closed by the age
     * rule, one first paid for after the request, or one the request itself
     * could not write. Once per plan: it is then off, and cannot be turned on
     * or bought while the deletion is pending.
     */
    private static function stopForPendingDeletions(int $limit): void
    {
        $due = "u.accountStatus <> 'deleted' AND " . PaymentManager::deletionPendingSql('u') . "
            AND s.autoRenew = 1 AND s.subscriptionStatus IN ('active', 'trial', 'past_due', 'grace', 'paused')
            AND s.providerStopAsked IS NULL AND s.providerStoppedAt IS NULL
            AND s.paymentProviderSubscriptionID IS NOT NULL AND s.paymentMethod IN ('paypal', 'stripe')";
        $from = 'SELECT s.* FROM tblSubscriptions s JOIN tblUsers u ON u.userID = s.userID WHERE ';
        foreach (Database::fetchAll($from . $due . ' ORDER BY s.subscriptionID LIMIT ' . max(1, $limit)) as $row) {
            $id = (int) $row['subscriptionID'];
            self::locked((int) $row['userID'], static function () use ($from, $due, $id): bool {
                // Looked at again now that nothing else can be changing it
                $plan = Database::fetchOne($from . $due . ' AND s.subscriptionID = ?', [$id], 'i');
                if ($plan !== null) {
                    self::record($plan, false, self::stopTerms($plan,
                        'Turn automatic renewal off, because the account is due to be deleted.'));
                    self::ask($id, 'off');
                }
                return true;
            });
        }
    }

    private static function record(array $plan, bool $renews, array $terms): void
    {
        CheckoutTerms::record((int) $plan['userID'], (int) $plan['tierID'],
            $plan['billingCycle'] === 'yearly' ? 'yearly' : 'monthly', $renews, (string) self::providerOf($plan),
            $terms, (int) $plan['subscriptionID']);
    }

    private static function load(string $name, string $suffix = 'Provider'): void
    {
        require_once __DIR__ . DIRECTORY_SEPARATOR . $name . $suffix . '.php';
    }

    /** A plan that is stopped or ended has no change of plan waiting */
    public static function dropChange(int $subscriptionID): void
    {
        self::load('PlanChanges', '');
        PlanChanges::drop($subscriptionID);
    }

    /** One change at a time per person. Null when the lock could not be had */
    public static function locked(int $userID, callable $work): mixed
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
