<?php
/**
 * ============================================================================
 * 🔀 SIGNula - Changing plan from the next payment date (#220 step 11)
 * ============================================================================
 *
 * A customer may change plan, or between monthly and yearly, when the time
 * already paid for ends. Nothing is charged, refunded or worked out pro rata on
 * the day they ask. Card (Stripe) plans only.
 *
 * At Stripe each change is a subscription schedule: the current price up to the
 * paid-to date, then the new one. Until then the subscription keeps its old
 * price, so releasing the schedule undoes the change.
 *
 * Our plan stays as it was until the first payment at the new price is recorded
 * (applyAtRenewal()). A change is shown as booked only once Stripe, read back,
 * shows it; one with no clear answer stays "asked" and the billing job decides
 * it. Nothing is ever sent again by the job.
 *
 * Stopping a plan drops its change (drop()), and StripeProvider takes the
 * schedule off before it stops anything.
 *
 * Between the date and the first recorded payment Stripe bills the new terms
 * while our plan still says the old ones. The Billing page, the failed-payment
 * e-mails and the renewal reminder ask asBilled(), billedNow() or nextTerms()
 * before stating a price, so it is not put beside the wrong period or plan.
 *
 * Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
 *
 * @package    SIGNula
 * @subpackage Payments
 * ============================================================================
 */

if (!defined('SIGNULA_INIT')) {
    die('Direct access not permitted');
}

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'billing' . DIRECTORY_SEPARATOR . 'Entitlements.php';

require_once __DIR__ . DIRECTORY_SEPARATOR . 'SubscriptionBilling.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'StripeProvider.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'BillingMode.php';

class PlanChanges
{
    /** No change is started this close to the next payment */
    private const TOO_CLOSE = 2 * 86400;

    private const SELECT = 'SELECT c.*, f.tierName AS fromName, t.tierName AS toName FROM tblPlanChanges c
        LEFT JOIN tblSubscriptionTiers f ON f.tierID = c.fromTierID
        LEFT JOIN tblSubscriptionTiers t ON t.tierID = c.toTierID WHERE ';

    private const OPEN = "c.status IN ('asked', 'agreed')";

    // ------------------------------------------------------------------ reading

    /** The plan's change that is still to happen, or null */
    public static function open(int $subscriptionID): ?array
    {
        return Database::fetchOne(self::SELECT . 'c.subscriptionID = ? AND ' . self::OPEN, [$subscriptionID], 'i');
    }

    /** The plan's last change, whatever became of it */
    public static function latest(int $subscriptionID): ?array
    {
        return Database::fetchOne(self::SELECT . 'c.subscriptionID = ? ORDER BY c.changeID DESC LIMIT 1',
            [$subscriptionID], 'i');
    }

    /** "£9.99 a month" */
    public static function priceWords(string|float $price, string $currency, string $cycle): string
    {
        return CheckoutTerms::money($price, $currency) . ($cycle === 'yearly' ? ' a year' : ' a month');
    }

    /** The day the new price starts */
    public static function day(array $change): string
    {
        return SubscriptionBilling::day(substr((string) $change['effectiveAt'], 0, 10));
    }

    /**
     * The plan as Stripe is billing it: with the new plan, period, price and
     * currency when Stripe charges a change's price that our record does not
     * show yet. Otherwise the plan as it is.
     *
     * @param string|null $priceID The price on the subscription at Stripe now
     */
    public static function asBilled(array $plan, ?string $priceID): array
    {
        if ($priceID === null) {
            return $plan;
        }
        $change = Database::fetchOne(self::SELECT . 'c.subscriptionID = ? AND c.providerPlanID = ? ORDER BY c.changeID DESC LIMIT 1',
            [(int) $plan['subscriptionID'], $priceID], 'is');

        return $change === null || ((int) $change['toTierID'] === (int) $plan['tierID']
            && $change['toCycle'] === $plan['billingCycle']) ? $plan : self::withTerms($plan, $change);
    }

    /**
     * asBilled() for an e-mail: asks Stripe, once a change's date has passed.
     * When Stripe cannot be read, a booked change is taken to have happened.
     */
    public static function billedNow(array $plan): array
    {
        // A plan stopped after the new price started still owes that price
        $change = self::open((int) $plan['subscriptionID']) ?? Database::fetchOne(self::SELECT
            . "c.subscriptionID = ? AND c.status = 'undone' AND c.settledAt >= c.effectiveAt ORDER BY c.changeID DESC LIMIT 1",
            [(int) $plan['subscriptionID']], 'i');
        if ($change === null || $change['effectiveAt'] > gmdate('Y-m-d H:i:s')) {
            return $plan;
        }
        $there = StripeProvider::readSubscription((string) $plan['paymentProviderSubscriptionID']);
        if ($there !== null) {
            return self::asBilled($plan, $there['items']['data'][0]['price']['id'] ?? null);
        }

        // Only one Stripe once showed as booked
        return $change['confirmedAt'] !== null ? self::withTerms($plan, $change) : $plan;
    }

    private static function withTerms(array $plan, array $change): array
    {
        return ['tierID' => (int) $change['toTierID'], 'tierName' => $change['toName'], 'billingCycle' => $change['toCycle'],
            'amount' => $change['price'], 'currency' => $change['currency']] + $plan;
    }

    // ------------------------------------------------------------------ what may be changed

    /**
     * Why this plan cannot be changed, from what we hold alone, or null. Needs
     * no call to Stripe, so a page can ask it on every load.
     */
    public static function whyNotHere(array $plan): ?string
    {
        $provider = SubscriptionBilling::providerOf($plan);
        if ($provider === 'paypal') {
            return 'A PayPal plan cannot be changed online.';
        }
        if ($provider !== 'stripe' || $plan['subscriptionStatus'] !== 'active' || (int) $plan['autoRenew'] !== 1
            || $plan['providerStopAsked'] !== null || $plan['providerStoppedAt'] !== null
            || SubscriptionBilling::overdue($plan) || !SubscriptionBilling::isRunning($plan)
            || Database::fetchOne('SELECT tierID FROM tblSubscriptionTiers WHERE tierID = ? AND tierID IN ('
                . SubscriptionRenewals::FREE_TIERS_SQL . ')', [(int) $plan['tierID']], 'i') !== null) {
            return 'Only a paid-up plan that is paid by card and renews automatically can be changed online. '
                . 'A free trial has to end first.';
        }
        if (PaymentManager::deletionPending((int) $plan['userID'])) {
            return 'Your account is due to be deleted, so the plan cannot be changed.';
        }
        try {
            BillingMode::assertTestMode('stripe');
            $on = StripeProvider::isEnabled();
        } catch (BillingModeException $e) {
            $on = false;
        }

        return $on ? null : 'Card payments are switched off at present, so the plan cannot be changed.';
    }

    /**
     * The same, once Stripe has been asked what it holds.
     *
     * @param array|null $there The subscription as Stripe gives it; null when unreadable
     */
    public static function whyNot(array $plan, ?array $there): ?string
    {
        if (($why = self::whyNotHere($plan)) !== null) {
            return $why;
        }
        if ($there === null) {
            return 'Stripe could not be asked just now, so the plan cannot be changed. Please try again later.';
        }
        if (($there['status'] ?? '') !== 'active' || !empty($there['cancel_at_period_end']) || !empty($there['cancel_at'])
            || SubscriptionBilling::collecting($there)) {
            return 'Stripe shows a payment being collected, or renewal stopping, so the plan cannot be changed just now.';
        }
        $items = $there['items']['data'] ?? [];
        $end = self::periodEnd($there);
        if (count($items) !== 1 || empty($items[0]['price']['id']) || !isset($items[0]['price']['unit_amount'])
            || $end === null || gmdate('Y-m-d', $end) !== (string) $plan['currentPeriodEnd']) {
            return 'What Stripe holds for this plan does not match our record of it, so it cannot be changed online.';
        }
        if ($end - time() < self::TOO_CLOSE) {
            return 'Your next payment is less than 2 days away. Please change plan after it has been taken.';
        }

        return null;
    }

    private static function periodEnd(array $there): ?int
    {
        $end = $there['items']['data'][0]['current_period_end'] ?? $there['current_period_end'] ?? null;

        return $end ? (int) $end : null;
    }

    /** @return array{0: string, 1: string} The price and currency Stripe charges now */
    private static function current(array $there): array
    {
        $price = $there['items']['data'][0]['price'] ?? [];
        $currency = strtoupper((string) ($price['currency'] ?? ''));

        return [number_format(StripeProvider::fromSmallestUnit((int) ($price['unit_amount'] ?? 0), $currency), 2, '.', ''),
            $currency];
    }

    /**
     * Every plan and period this one may become: a plan on public sale, in the
     * same currency. A plan off sale may still change between monthly and yearly.
     *
     * @return list<array{tier: array, cycle: string, price: string}>
     */
    public static function options(array $plan, array $there): array
    {
        [$price, $currency] = self::current($there);
        $options = [];
        $tiers = PaymentManager::getTiers();
        if (!in_array((int) $plan['tierID'], array_map('intval', array_column($tiers, 'tierID')), true)) {
            $own = PaymentManager::getTier((int) $plan['tierID']);
            if ($own !== null) {
                $tiers[] = ['offSale' => true] + $own;
            }
        }
        foreach ($tiers as $tier) {
            if (!empty($tier['isCustom']) || !empty($tier['createdByPartnerID'])) {
                continue;
            }
            foreach (['monthly', 'yearly'] as $cycle) {
                $quote = PaymentManager::quote($tier, $cycle);
                if ((float) $quote['price'] <= 0 || $quote['currency'] !== $currency
                    || (!empty($tier['offSale']) && $cycle === $plan['billingCycle'])
                    || ($cycle === $plan['billingCycle']
                        && ((int) $tier['tierID'] === (int) $plan['tierID'] || $quote['price'] === $price))
                    || CheckoutTerms::tooSmallToTake($quote['price'], $currency)) {
                    continue;
                }
                $options[] = ['tier' => $tier, 'cycle' => $cycle, 'price' => $quote['price']];
            }
        }

        return $options;
    }

    /**
     * The words the customer agrees to, and what is to be charged. Shown, then
     * built again when they agree: a fingerprint of the words ties the two.
     *
     * @return array{button: string, lines: list<string>, wording: string, token: string, price: string,
     *               taxAmount: string, taxRate: string, currency: string, fromPrice: string, effective: int}|null
     */
    public static function terms(array $plan, array $there, int $tierID, string $cycle): ?array
    {
        $tier = null;
        foreach (self::options($plan, $there) as $option) {
            if ((int) $option['tier']['tierID'] === $tierID && $option['cycle'] === $cycle) {
                $tier = $option['tier'];
            }
        }
        if ($tier === null) {
            return null;
        }
        $quote = PaymentManager::quote($tier, $cycle);
        [$fromPrice, $currency] = self::current($there);
        $effective = (int) self::periodEnd($there);
        $date = SubscriptionBilling::day(gmdate('Y-m-d', $effective));
        $every = $cycle === 'yearly' ? 'year' : 'month';
        $amount = CheckoutTerms::money($quote['price'], $currency);
        $from = $plan['tierName'];
        $to = $tier['tierName'];
        $vat = (float) $quote['taxAmount'] > 0
            ? ', including ' . CheckoutTerms::money($quote['taxAmount'], $currency) . ' VAT ('
                . rtrim(rtrim($quote['taxRate'], '0'), '.') . '%)'
            : '. No VAT is added';

        $button = "Change to {$to}, {$cycle}: pay {$amount} on {$date}, then every {$every}";
        $lines = array_merge([
            "Nothing is taken today and nothing is refunded. Your {$from} plan ("
                . self::priceWords($fromPrice, $currency, (string) $plan['billingCycle']) . ") stays on until {$date}.",
            "On {$date} {$amount} is taken for the {$to} plan{$vat}. It then renews automatically every {$every} until "
                . 'it is cancelled.',
        ], $cycle === 'yearly' && $plan['billingCycle'] !== 'yearly'
            ? ['This starts a one-year term paid in one payment.'] : [], [
            "We e-mail you now to confirm the change, and remind you before {$date}. From then on: "
                . CheckoutTerms::reminderWords($cycle === 'yearly', false),
            "If the payment on {$date} fails, your {$from} plan stays on for " . SubscriptionRenewals::GRACE_DAYS
                . ' days and then ends.',
            "You can undo this change on the Billing page before {$date}, at no cost. Turning renewal off or "
                . 'cancelling also drops it.',
            'You can withdraw within 14 days of the first payment for the changed plan and get that payment back in '
                . "full. Withdrawing ends the whole plan: you do not go back to the {$from} plan.",
            'Sold by ' . CheckoutTerms::sellerLine(),
        ], Entitlements::afterwards((int) $plan['userID'], (int) $plan['tierID'], $tierID));
        $wording = implode("\n", array_merge([$button], $lines));

        return $quote + [
            'button'    => $button,
            'lines'     => $lines,
            'wording'   => $wording,
            'token'     => substr(hash('sha256', $wording), 0, 32),
            'fromPrice' => $fromPrice,
            'effective' => $effective,
        ];
    }

    // ------------------------------------------------------------------ asking and undoing

    /**
     * The customer agrees to a change.
     *
     * @return array{success: bool, message: string}
     */
    public static function ask(int $userID, int $subscriptionID, int $tierID, string $cycle, string $agreed): array
    {
        $no = static fn (string $message): array => ['success' => false, 'message' => $message];

        return SubscriptionBilling::locked($userID, static function () use ($userID, $subscriptionID, $tierID, $cycle, $agreed, $no): array {
            $plan = SubscriptionBilling::plan($userID, $subscriptionID);
            if ($plan === null) {
                return $no('There is no such plan.');
            }
            if (self::open($subscriptionID) !== null) {
                return $no('A change of plan is already waiting. Undo it first to make another.');
            }
            if (($why = self::whyNotHere($plan)) !== null) {
                return $no($why);
            }
            // An earlier change's schedule may not have been let go yet
            self::releaseLeftovers($subscriptionID);
            $there = StripeProvider::readSubscription((string) $plan['paymentProviderSubscriptionID']);
            if (($why = self::whyNot($plan, $there)) !== null) {
                return $no($why);
            }
            if (StripeProvider::scheduleOf($there) !== null) {
                return $no('Stripe already has a change planned for this subscription, so it cannot be changed online. '
                    . 'Please contact support.');
            }
            $terms = self::terms($plan, $there, $tierID, $cycle);
            if ($terms === null || !hash_equals($terms['token'], $agreed)) {
                return $no('The price or the terms did not match what you were shown. Please check them and try again.');
            }

            $choiceID = CheckoutTerms::record($userID, $tierID, $cycle, true, 'stripe', $terms, $subscriptionID);
            Database::query(
                'INSERT INTO tblPlanChanges (subscriptionID, userID, fromTierID, toTierID, fromCycle, toCycle,
                    fromPrice, price, currency, choiceID, effectiveAt, askedAt)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())',
                [$subscriptionID, $userID, (int) $plan['tierID'], $tierID, $plan['billingCycle'], $cycle,
                    $terms['fromPrice'], $terms['price'], $terms['currency'], $choiceID,
                    gmdate('Y-m-d H:i:s', $terms['effective'])],
                'iiiisssssis'
            );
            $changeID = (int) Database::getLastInsertId();
            ActivityLogger::log($userID, 'plan_change_asked', 'payment', 'info',
                'Asked to change subscription #' . $subscriptionID . ' at its next payment date',
                ['subscriptionID' => $subscriptionID, 'changeID' => $changeID]);

            $result = self::send($changeID, $plan, $there, $terms, $tierID, $cycle);
            if ($result === true) {
                self::agreed($changeID);
                return ['success' => true, 'message' => 'Your change of plan is booked. Nothing is taken today, and your '
                    . "{$plan['tierName']} plan stays on until " . SubscriptionBilling::day((string) $plan['currentPeriodEnd']) . '.'];
            }
            if ($result === false && self::fail($changeID)) {
                return $no('Stripe would not make the change, so nothing has changed.');
            }
            return $no('Stripe has not confirmed the change, so we cannot tell yet whether it was made. Nothing is taken '
                . 'today. We will check, and e-mail you either way.');
        }) ?? $no('Another change to your plan is being made. Please try again in a moment.');
    }

    /**
     * Make the change at Stripe and read it back.
     *
     * @return bool|null true: Stripe shows it; false: it will not be made
     *                   (refused, or not what was asked); null: no clear answer
     */
    private static function send(int $changeID, array $plan, array $there, array $terms, int $tierID, string $cycle): ?bool
    {
        $refused = static function (array $answer): bool {
            $code = (int) ($answer['httpCode'] ?? 0);
            return !empty($answer['unsent']) || ($code >= 400 && $code < 500 && $code !== 409);
        };
        $set = static function (string $column, string $value) use ($changeID): void {
            Database::query("UPDATE tblPlanChanges SET {$column} = ? WHERE changeID = ?", [$value, $changeID], 'si');
        };
        $subscription = (string) $plan['paymentProviderSubscriptionID'];
        $key = 'signula-plan-change-' . $changeID;

        // One Stripe price for each set of terms, kept with the other provider plans
        $plans = [BillingMode::providerMode('stripe') === 'live' ? 'live' : 'test', StripeProvider::accountFingerprint(),
            $tierID, $cycle, $terms['currency'], $terms['price'], $terms['taxRate']];
        $price = Database::fetchOne(
            "SELECT providerPlanID FROM tblProviderPlans WHERE provider = 'stripe' AND providerMode = ? AND providerAccount = ?
                AND tierID = ? AND billingCycle = ? AND currency = ? AND price = ? AND taxRate = ?",
            $plans, 'ssissss')['providerPlanID'] ?? null;
        if ($price === null) {
            $tier = PaymentManager::getTier($tierID);
            $made = StripeProvider::createPrice('SIGNula ' . $tier['tierName'], (float) $terms['price'], $terms['currency'],
                $cycle, $key . '-price');
            if (empty($made['id'])) {
                return $refused($made) ? false : null;
            }
            $price = (string) $made['id'];
            $product = $made['product'] ?? '';
            Database::query(
                "INSERT IGNORE INTO tblProviderPlans (provider, providerMode, providerAccount, tierID, billingCycle, currency,
                    price, taxRate, providerProductID, providerPlanID) VALUES ('stripe', ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                array_merge($plans, [(string) (is_array($product) ? ($product['id'] ?? '') : $product), $price]),
                'ssissssss');
        }
        $set('providerPlanID', $price);

        $schedule = StripeProvider::createSchedule($subscription, $key . '-schedule');
        if (empty($schedule['id'])) {
            return $refused($schedule) ? false : null;
        }
        $set('providerScheduleID', (string) $schedule['id']);

        // What the schedule copied from the subscription must be one item, ending on the paid-to date
        $phase = $schedule['phases'][0] ?? [];
        $old = $phase['items'][0]['price'] ?? null;
        $old = is_array($old) ? ($old['id'] ?? null) : $old;
        if (count($schedule['phases'] ?? []) !== 1 || count($phase['items'] ?? []) !== 1 || !is_string($old)
            || (int) ($phase['end_date'] ?? 0) !== $terms['effective']) {
            return false;
        }

        $card = $there['default_payment_method'] ?? null;
        $card = is_array($card) ? ($card['id'] ?? null) : $card;
        $first = [
            'items'              => [['price' => $old, 'quantity' => (int) ($phase['items'][0]['quantity'] ?? 1)]],
            'start_date'         => (int) $phase['start_date'],
            'end_date'           => (int) $phase['end_date'],
            'proration_behavior' => 'none',
        ];
        $second = [
            'items'              => [['price' => $price, 'quantity' => 1]],
            'iterations'         => 1,
            'proration_behavior' => 'none',
            // No discount carries on into the new plan
            'discounts'          => '',
        ];
        // Only when the period changes, so a plan billed on the 31st does not drift
        if ($cycle !== $plan['billingCycle']) {
            $second['billing_cycle_anchor'] = 'phase_start';
        }
        // A new phase otherwise looks for a card on the customer, not the subscription
        if (is_string($card) && $card !== '') {
            $first['default_payment_method'] = $second['default_payment_method'] = $card;
        }
        $updated = StripeProvider::updateSchedule((string) $schedule['id'], [
            'end_behavior'       => 'release',
            'proration_behavior' => 'none',
            'phases'             => [$first, $second],
        ], $key . '-phases');
        if (empty($updated['id']) && $refused($updated)) {
            return false;
        }

        // Only what Stripe shows now is believed, whatever the answer above said
        return self::held(Database::fetchOne(self::SELECT . 'c.changeID = ?', [$changeID], 'i'),
            StripeProvider::readSubscription($subscription));
    }

    /**
     * Does Stripe show this change as asked: the old price still charged, the
     * paid-to date unmoved, and the new price to start on it?
     *
     * @return bool|null Null when it cannot be read
     */
    private static function held(array $change, ?array $there): ?bool
    {
        if ($there === null) {
            return null;
        }
        $id = StripeProvider::scheduleOf($there);
        if ($id === null) {
            return false;
        }
        $schedule = StripeProvider::readSchedule($id);
        if ($schedule === null) {
            return null;
        }

        return self::current($there)[0] === number_format((float) $change['fromPrice'], 2, '.', '')
            && self::periodEnd($there) === self::effective($change)
            && self::scheduleHolds($schedule, $change);
    }

    private static function effective(array $change): int
    {
        return (int) strtotime($change['effectiveAt'] . ' UTC');
    }

    private static function scheduleHolds(array $schedule, array $change): bool
    {
        if (!in_array($schedule['status'] ?? '', ['active', 'not_started'], true)) {
            return false;
        }
        foreach ($schedule['phases'] ?? [] as $phase) {
            $price = $phase['items'][0]['price'] ?? null;
            if ((is_array($price) ? ($price['id'] ?? null) : $price) === $change['providerPlanID']
                && (int) ($phase['start_date'] ?? 0) === self::effective($change)) {
                return true;
            }
        }

        return false;
    }

    /** Stripe shows the change: say so, once */
    private static function agreed(int $changeID): void
    {
        Database::query(
            "UPDATE tblPlanChanges c SET status = 'agreed', confirmedAt = UTC_TIMESTAMP(), checkedAt = UTC_TIMESTAMP(),
                providerScheduleID = COALESCE(providerScheduleID, ?) WHERE changeID = ? AND status = 'asked'",
            [self::scheduleAt($changeID), $changeID], 'si');
        if (Database::getAffectedRows() !== 1) {
            return;
        }
        $change = Database::fetchOne(self::SELECT . 'c.changeID = ?', [$changeID], 'i');
        $words = Database::fetchOne('SELECT wording FROM tblRenewalChoices WHERE choiceID = ?',
            [(int) $change['choiceID']], 'i')['wording'] ?? '';
        self::tell($change, 'agreed', 'Your change of plan is booked', "You have agreed to this change:\n\n" . $words);
    }

    /** The schedule on the change's subscription, when we never had its id */
    private static function scheduleAt(int $changeID): ?string
    {
        $row = Database::fetchOne('SELECT c.providerScheduleID, s.paymentProviderSubscriptionID AS sub FROM tblPlanChanges c
            JOIN tblSubscriptions s ON s.subscriptionID = c.subscriptionID WHERE c.changeID = ?', [$changeID], 'i');

        return $row['providerScheduleID'] ?? StripeProvider::scheduleOf(StripeProvider::readSubscription((string) $row['sub']));
    }

    /**
     * Record that a change was not made. Only once nothing of it is left at
     * Stripe: false when that could not be made sure, and it stays "asked".
     */
    private static function fail(int $changeID): bool
    {
        $schedule = Database::fetchOne('SELECT providerScheduleID FROM tblPlanChanges WHERE changeID = ?', [$changeID], 'i')
            ['providerScheduleID'] ?? null;
        if ($schedule !== null && !StripeProvider::releaseSchedule($schedule)) {
            return false;
        }
        Database::query(
            "UPDATE tblPlanChanges SET status = 'failed', settledAt = UTC_TIMESTAMP(), releasedAt = UTC_TIMESTAMP()
              WHERE changeID = ? AND status IN ('asked', 'agreed')",
            [$changeID], 'i');

        return true;
    }

    /**
     * The customer keeps their plan as it is.
     *
     * @return array{success: bool, message: string}
     */
    public static function undo(int $userID, int $subscriptionID): array
    {
        $no = static fn (string $message): array => ['success' => false, 'message' => $message];

        return SubscriptionBilling::locked($userID, static function () use ($userID, $subscriptionID, $no): array {
            $plan = SubscriptionBilling::plan($userID, $subscriptionID);
            $change = $plan === null ? null : self::open($subscriptionID);
            if ($change === null) {
                return $no('There is no change of plan to undo.');
            }
            $id = (string) $plan['paymentProviderSubscriptionID'];
            $late = 'The new price is already in force, so the change can no longer be undone. You can cancel the '
                . 'subscription, or withdraw if the Billing page still offers that.';
            $inForce = static fn (?array $there): bool => $change['providerPlanID'] !== null
                && ($there['items']['data'][0]['price']['id'] ?? null) === $change['providerPlanID'];

            $there = StripeProvider::readSubscription($id);
            if ($there === null) {
                return $no('Stripe could not be asked just now, so nothing has changed. Please try again.');
            }
            if ($inForce($there)) {
                return $no($late);
            }
            $schedule = StripeProvider::scheduleOf($there);
            if ($schedule !== null && !StripeProvider::releaseSchedule($schedule)) {
                return $no('Stripe has not confirmed it, so the change may still happen. Please try again.');
            }
            // The date may have passed between the two calls
            $after = StripeProvider::readSubscription($id);
            if ($inForce($after)) {
                return $no($late);
            }
            Database::query(
                "UPDATE tblPlanChanges SET status = 'undone', settledAt = UTC_TIMESTAMP(), releasedAt = UTC_TIMESTAMP()
                  WHERE changeID = ? AND status IN ('asked', 'agreed')",
                [(int) $change['changeID']], 'i');
            ActivityLogger::log($userID, 'plan_change_undone', 'payment', 'info',
                'Undid the change of plan on subscription #' . $subscriptionID, ['changeID' => (int) $change['changeID']]);
            self::tell($change, 'undone', 'Your change of plan was undone',
                "The change to the {$change['toName']} plan will not happen. Your {$change['fromName']} plan and what you "
                . 'pay for it stay as they are.');

            return ['success' => true, 'message' => "Done. You keep the {$change['fromName']} plan, paid {$change['fromCycle']}."];
        }) ?? $no('Another change to your plan is being made. Please try again in a moment.');
    }

    /** A stopped or ended plan has no change waiting. Stripe is not asked here */
    public static function drop(int $subscriptionID): void
    {
        Database::query(
            "UPDATE tblPlanChanges SET status = 'undone', settledAt = UTC_TIMESTAMP()
              WHERE subscriptionID = ? AND status IN ('asked', 'agreed')",
            [$subscriptionID], 'i');
    }

    // ------------------------------------------------------------------ the billing job

    /**
     * Decide changes with no clear answer, look once a day that booked ones are
     * still booked, and let go of finished schedules. Nothing is sent again.
     *
     * @return array{agreed: int, failed: int, released: int}
     */
    public static function settle(int $limit = 50): array
    {
        $limit = max(1, $limit);
        $done = ['agreed' => 0, 'failed' => 0, 'released' => 0];

        $rows = Database::fetchAll('SELECT changeID, userID FROM tblPlanChanges
             WHERE (status = \'asked\' AND askedAt < UTC_TIMESTAMP() - INTERVAL 10 MINUTE)
                OR (status = \'agreed\' AND checkedAt < UTC_TIMESTAMP() - INTERVAL 23 HOUR)
             ORDER BY COALESCE(checkedAt, askedAt), changeID LIMIT ' . $limit);
        foreach ($rows as $row) {
            $outcome = SubscriptionBilling::locked((int) $row['userID'],
                static fn (): ?string => self::decide((int) $row['changeID']));
            if ($outcome !== null) {
                $done[$outcome]++;
            }
        }

        $rows = Database::fetchAll("SELECT DISTINCT subscriptionID, userID FROM tblPlanChanges
             WHERE releasedAt IS NULL AND status IN ('applied', 'undone', 'failed') ORDER BY subscriptionID LIMIT " . $limit);
        foreach ($rows as $row) {
            $done['released'] += (int) SubscriptionBilling::locked((int) $row['userID'],
                static fn (): int => self::releaseLeftovers((int) $row['subscriptionID']));
        }

        return $done;
    }

    /** @return string|null 'agreed', 'failed', or null when nothing was decided */
    private static function decide(int $changeID): ?string
    {
        $change = Database::fetchOne(self::SELECT . 'c.changeID = ? AND ' . self::OPEN, [$changeID], 'i');
        if ($change === null) {
            return null;
        }
        Database::query('UPDATE tblPlanChanges SET checkedAt = UTC_TIMESTAMP() WHERE changeID = ?', [$changeID], 'i');
        $sub = Database::fetchOne('SELECT paymentProviderSubscriptionID AS id FROM tblSubscriptions WHERE subscriptionID = ?',
            [(int) $change['subscriptionID']], 'i')['id'] ?? '';
        $there = StripeProvider::readSubscription((string) $sub);
        // A cancelled subscription is dealt with by the stop and daily checks. One
        // already on the new price is waiting for its payment to be recorded
        if ($there === null || ($there['status'] ?? '') === 'canceled' || ($change['providerPlanID'] !== null
            && ($there['items']['data'][0]['price']['id'] ?? null) === $change['providerPlanID'])) {
            return null;
        }
        if ($change['status'] === 'asked') {
            $held = $change['providerPlanID'] === null ? false : self::held($change, $there);
            if ($held === null) {
                return null;
            }
            if ($held) {
                self::agreed($changeID);
                return 'agreed';
            }
        } else {
            $schedule = StripeProvider::scheduleOf($there);
            $read = $schedule === null ? null : StripeProvider::readSchedule($schedule);
            if ($schedule !== null && ($read === null || self::scheduleHolds($read, $change))) {
                return null;
            }
        }
        // Whatever schedule is on the subscription is what is left of this change
        $schedule = StripeProvider::scheduleOf($there);
        if ($schedule !== null) {
            Database::query('UPDATE tblPlanChanges SET providerScheduleID = ? WHERE changeID = ?', [$schedule, $changeID], 'si');
        }
        if (!self::fail($changeID)) {
            return null;
        }
        self::tell($change, 'failed', 'Your change of plan was not made', "The change to the {$change['toName']} plan "
            . "was not made. Your {$change['fromName']} plan and what you pay for it stay as they are.");

        return 'failed';
    }

    /**
     * Release the schedules of changes that are over.
     *
     * @return int Changes now known to hold nothing at Stripe
     */
    private static function releaseLeftovers(int $subscriptionID): int
    {
        $rows = Database::fetchAll("SELECT c.changeID, c.providerScheduleID, s.paymentProviderSubscriptionID AS sub
               FROM tblPlanChanges c JOIN tblSubscriptions s ON s.subscriptionID = c.subscriptionID
              WHERE c.subscriptionID = ? AND c.releasedAt IS NULL AND c.status IN ('applied', 'undone', 'failed')",
            [$subscriptionID], 'i');
        $done = 0;
        foreach ($rows as $row) {
            $schedule = $row['providerScheduleID'];
            // Its id was never received: any on the subscription is it, unless
            // a newer change is waiting
            if ($schedule === null && self::open($subscriptionID) === null) {
                $there = StripeProvider::readSubscription((string) $row['sub']);
                if ($there === null) {
                    continue;
                }
                $schedule = StripeProvider::scheduleOf($there);
            }
            if ($schedule !== null && !StripeProvider::releaseSchedule($schedule)) {
                continue;
            }
            Database::query('UPDATE tblPlanChanges SET releasedAt = UTC_TIMESTAMP() WHERE changeID = ?',
                [(int) $row['changeID']], 'i');
            $done++;
        }

        return $done;
    }

    /**
     * The terms the next payment will be on, when a change is waiting, for the
     * reminder. Null when the plan's own terms still apply.
     *
     * @return array{tierName: string, cycle: string, price: string, currency: string}|null
     */
    public static function nextTerms(array $plan): ?array
    {
        $change = self::open((int) $plan['subscriptionID']);
        if ($change === null) {
            return null;
        }
        $agreed = ['tierName' => (string) $change['toName'], 'cycle' => (string) $change['toCycle'],
            'price' => (string) $change['price'], 'currency' => (string) $change['currency']];
        $there = StripeProvider::readSubscription((string) $plan['paymentProviderSubscriptionID']);
        // Once the new price is charged the old one is gone, but the terms are these
        if ($change['providerPlanID'] !== null
            && ($there['items']['data'][0]['price']['id'] ?? null) === $change['providerPlanID']) {
            return $agreed;
        }
        $held = self::held($change, $there);

        // Unreadable: a booked change is told as agreed, an unconfirmed one not
        return ($held ?? $change['status'] === 'agreed') ? $agreed : null;
    }

    // ------------------------------------------------------------------ when money arrives

    /**
     * Called inside the renewal's transaction, before the payment is described:
     * moves the plan to the new terms when this payment is the first at the new
     * price. Asks Stripe nothing.
     *
     * @param array      $sub    The locked subscription row, updated in place
     * @param array|null $period ['start', 'end', 'priceID'] from the invoice
     *
     * @return array{result: string, change: array}|array{} result: 'applied',
     *         'old_price' (the old price was taken instead) or 'unexpected'
     */
    public static function applyAtRenewal(array &$sub, ?array $period): array
    {
        $price = $period['priceID'] ?? null;
        // Only money for a later period moves anything
        if ($price === null || (string) ($period['end'] ?? '') <= (string) $sub['currentPeriodEnd']) {
            return [];
        }
        $id = (int) $sub['subscriptionID'];
        $change = Database::fetchOne(self::SELECT . 'c.subscriptionID = ? AND c.providerPlanID = ? ORDER BY c.changeID DESC LIMIT 1',
            [$id, $price], 'is');
        $problem = static function (array $change, string $why) use ($id): array {
            Database::query('UPDATE tblPlanChanges SET problem = ?, checkedAt = UTC_TIMESTAMP() WHERE changeID = ?', [$why, (int) $change['changeID']], 'si');
            return ['result' => 'unexpected', 'change' => $change];
        };

        if ($change !== null) {
            $waiting = in_array($change['status'], ['asked', 'agreed'], true)
                // Stopped after the new price had already started: this money is for it
                || ($change['status'] === 'undone' && $change['settledAt'] >= $change['effectiveAt']);
            if ($waiting) {
                $days = (int) round((strtotime($period['end'] . ' UTC') - strtotime($period['start'] . ' UTC')) / 86400);
                $fits = $change['toCycle'] === 'yearly' ? $days >= 365 && $days <= 366 : $days >= 28 && $days <= 31;
                if (!$fits) {
                    return $problem($change, 'The new price was taken for a period of the wrong length');
                }
                Database::query('UPDATE tblSubscriptions SET tierID = ?, billingCycle = ?, amount = ? WHERE subscriptionID = ?',
                    [(int) $change['toTierID'], $change['toCycle'], $change['price'], $id], 'issi');
                Database::query("UPDATE tblPlanChanges SET status = 'applied', settledAt = UTC_TIMESTAMP() WHERE changeID = ?",
                    [(int) $change['changeID']], 'i');
                $sub = ['tierID' => (int) $change['toTierID'], 'billingCycle' => $change['toCycle'],
                    'amount' => $change['price']] + $sub;
                return ['result' => 'applied', 'change' => $change];
            }
            if ($change['status'] !== 'applied' && ((int) $sub['tierID'] !== (int) $change['toTierID']
                || $sub['billingCycle'] !== $change['toCycle'])) {
                return $problem($change, 'The new price was taken after the change was dropped');
            }

            return [];
        }

        $change = self::open($id);
        if ($change !== null && (string) $period['start'] >= substr((string) $change['effectiveAt'], 0, 10)) {
            Database::query("UPDATE tblPlanChanges SET status = 'failed', settledAt = UTC_TIMESTAMP() WHERE changeID = ?",
                [(int) $change['changeID']], 'i');
            return ['result' => 'old_price', 'change' => $change];
        }

        return [];
    }

    /** The payment that first took the new price, for the right to withdraw */
    public static function paidBy(int $changeID, int $paymentID): void
    {
        Database::query('UPDATE tblPlanChanges SET paymentID = ? WHERE changeID = ?', [$paymentID, $changeID], 'ii');
    }

    /** Once the renewal is stored: log, tell partners, tell the customer */
    public static function afterRenewal(array $done): void
    {
        $change = $done['change'];
        $details = ['changeID' => (int) $change['changeID'], 'subscriptionID' => (int) $change['subscriptionID']];
        if ($done['result'] === 'applied') {
            ActivityLogger::log((int) $change['userID'], 'plan_change_applied', 'payment', 'info',
                'The change of plan on subscription #' . $change['subscriptionID'] . ' has taken effect', $details);
            if (class_exists('WebhookManager')) {
                WebhookManager::dispatch('subscription.plan_changed', $details + [
                    'userID' => (int) $change['userID'], 'newTierID' => (int) $change['toTierID'],
                    'newBillingCycle' => $change['toCycle']]);
            }
            return;
        }
        ActivityLogger::log((int) $change['userID'], 'plan_change_wrong_payment', 'payment', 'critical',
            $done['result'] === 'old_price'
                ? 'The old price was taken after the date of a change of plan (subscription #' . $change['subscriptionID'] . ')'
                : 'A new price was taken with no change of plan to apply (subscription #' . $change['subscriptionID']
                    . '). Check it and refund if owed.', $details);
        if ($done['result'] === 'old_price') {
            self::tell($change, 'failed', 'Your change of plan was not made', "The latest payment was for your "
                . "{$change['fromName']} plan at its old price, so the change to the {$change['toName']} plan was not made. "
                . 'Your plan stays as it was.');
        }
    }

    /** One e-mail for each thing that happens to a change */
    private static function tell(array $change, string $what, string $heading, string $message): void
    {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'PlanNotices.php';
        try {
            $plan = Database::fetchOne("SELECT s.subscriptionID, s.userID, u.email, u.displayName FROM tblSubscriptions s
                   JOIN tblUsers u ON u.userID = s.userID WHERE s.subscriptionID = ? AND u.accountStatus <> 'deleted'",
                [(int) $change['subscriptionID']], 'i');
            if ($plan !== null) {
                PlanNotices::once($plan, 'chg' . $change['changeID'] . '-' . $what, gmdate('Y-m-d'), 'plan_change', [
                    'heading'    => $heading,
                    'message'    => $message,
                    'billingURL' => PlanNotices::url('/settings/billing'),
                    'seller'     => CheckoutTerms::sellerLine(),
                ]);
            }
        } catch (\Throwable $e) {
            app_log('🚨 [PlanChanges] no e-mail about change ' . $change['changeID'] . ': ' . $e->getMessage());
        }
    }
}
