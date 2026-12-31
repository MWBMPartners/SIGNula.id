<?php
/**
 * ============================================================================
 * 📝 SIGNula - What the buyer is told and agrees to at checkout (#220, step 4)
 * ============================================================================
 *
 * The one place that works out the price and the words for a way of paying.
 * The checkout page shows them and checkout/process rebuilds them from what was
 * posted: each pay button carries a fingerprint of the words beside it, so a
 * payment only starts when the words the buyer saw are the words for what is
 * about to happen. The same words are stored in tblRenewalChoices.
 *
 * Only what is true today is said. There is no online button for the UK and EU
 * 14-day right yet (step 9): change the words here when it is built.
 *
 * Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
 *
 * @package    SIGNula
 * @subpackage Payments
 * ============================================================================
 */

require_once __DIR__ . DIRECTORY_SEPARATOR . 'PaymentManager.php';

class CheckoutTerms
{
    private const SYMBOLS = ['GBP' => '£', 'USD' => '$', 'EUR' => '€'];

    /**
     * The words that are true whichever way the buyer pays. The 14-day right is
     * stated, with no promise of a button or an outcome.
     */
    private const WITHDRAWAL = 'If you are a consumer in the UK or EU, the law may give you 14 days to change your mind. '
        . 'There is no online button for this yet: contact support.';

    /**
     * The smallest card payment Stripe takes, in the currencies the site has
     * symbols for. The official package only states $0.50 or its equivalent;
     * the other two are from Stripe's published table, not checked here.
     */
    private const SMALLEST_CARD_PAYMENT = ['GBP' => 0.30, 'USD' => 0.50, 'EUR' => 0.50];

    /**
     * Is a first payment on a renewing plan too small for Stripe to take now?
     * Stripe would mark that invoice paid and add the sum to the next one.
     * Nothing at all is not too small: there is nothing to carry over.
     */
    public static function tooSmallToTake(string|float $amount, string $currency): bool
    {
        $amount = (float) $amount;

        return $amount > 0 && $amount < (self::SMALLEST_CARD_PAYMENT[$currency] ?? 0.0);
    }

    /** Is the "Renew automatically" box ticked before the buyer touches it? */
    public static function renewsByDefault(): bool
    {
        return filter_var(getSetting('payment.auto_renew_default', true), FILTER_VALIDATE_BOOLEAN);
    }

    public static function money(string|float $amount, string $currency): string
    {
        return (self::SYMBOLS[$currency] ?? $currency . ' ') . number_format((float) $amount, 2);
    }

    /**
     * The price and words for paying by $provider ('paypal' or 'stripe').
     *
     * PayPal: renewing is a subscription at PaymentManager::quote()'s price, to
     * which no discount code applies; not renewing is one order, less a valid
     * code, plus tax.
     * Stripe: a card is charged the plan price as cardQuote() has it. A valid
     * code comes off one payment only: the single one, or the first of a
     * renewing plan. A renewing plan with a free trial takes no code (callers
     * refuse it), as which payment it would come off is not settled.
     *
     * price is each payment when renewing, or the one payment; firstPrice is
     * what is charged for the first period (nothing during a trial aside).
     * What Stripe is sent comes from these values and nowhere else (#223).
     *
     * @return array{button: string, lines: list<string>, wording: string, token: string, price: string,
     *               firstPrice: string, trialDays: int, taxAmount: string, taxRate: string, currency: string,
     *               discountAmount: float}
     */
    public static function build(array $tier, string $billingCycle, bool $renews, string $provider, string $discountCode = ''): array
    {
        $yearly = $billingCycle === 'yearly';
        $every = $yearly ? 'year' : 'month';
        $quote = PaymentManager::quote($tier, $billingCycle);
        $currency = $quote['currency'];
        $discountAmount = 0.0;

        $firstPrice = null;
        if ($provider === 'stripe') {
            $quote = self::cardQuote($tier, $billingCycle);
            $trialDays = $renews ? max(0, (int) ($tier['trialDays'] ?? 0)) : 0;
            $off = $discountCode !== '' && $trialDays === 0
                ? self::codeValue($tier, $discountCode, 'stripe', (float) $quote['price']) : 0.0;
            if ($off > 0) {
                $discountAmount = $off;
                $less = number_format(max(0, round((float) $quote['price'] - $off, 2)), 2, '.', '');
                if ($renews) {
                    $firstPrice = $less;
                } else {
                    $quote['price'] = $less;
                }
            }
        } elseif (!$renews && $discountCode !== '') {
            $net = (float) ($tier[$yearly ? 'yearlyPrice' : 'monthlyPrice'] ?? 0);
            $off = self::codeValue($tier, $discountCode, 'paypal', $net);
            if ($off > 0) {
                $discountAmount = $off;
                $subtotal = $net - $discountAmount;
                $tax = round($subtotal * ((float) $quote['taxRate'] / 100), 2);
                $quote['price'] = number_format(round($subtotal + $tax, 2), 2, '.', '');
                $quote['taxAmount'] = number_format($tax, 2, '.', '');
            }
        }

        $amount = self::money($quote['price'], $currency);
        $inVAT = (float) $quote['taxAmount'] > 0
            ? ', including ' . self::money($quote['taxAmount'], $currency) . ' VAT ('
                . rtrim(rtrim($quote['taxRate'], '0'), '.') . '%)'
            : '';
        $noVAT = $provider === 'stripe' ? '. VAT is not added to card payments at present' : '. No VAT is added';
        $until = gmdate('j F Y', strtotime('+1 ' . $every) ?: time());
        $stop = 'You can turn renewal off, or cancel, on the Billing page of your account before the next payment date. '
            . 'Your plan then stays on until the end of the time paid for.';
        $grace = 'If a renewal payment fails, your plan stays on for ' . SubscriptionRenewals::GRACE_DAYS . ' days and then ends.';

        $trial = $renews && $provider === 'stripe' ? max(0, (int) ($tier['trialDays'] ?? 0)) : 0;
        $now = self::money($firstPrice ?? $quote['price'], $currency);
        $withCode = $discountAmount > 0 && $provider === 'stripe'
            ? ' with the code ' . $discountCode . ' (' . self::money($discountAmount, $currency) . ' off)' : '';

        if ($renews) {
            $button = $trial > 0
                ? "Start your {$trial}-day free trial, then pay {$amount} every {$every}"
                : "Subscribe and pay {$now} now, then {$amount} every {$every}";
            $lines = [
                "Price: {$amount} every {$every}" . ($inVAT !== '' ? $inVAT : $noVAT) . '.'
                    . ($firstPrice !== null ? " The first payment is {$now}{$withCode}; the code comes off that payment only." : ''),
                'Renews automatically until it is cancelled. ' . ($trial > 0
                    ? 'Nothing is charged during the trial; the first payment is about ' . gmdate('j F Y', strtotime("+{$trial} days") ?: time()) . '.'
                    : "The next payment is about {$until}, and one every {$every} after that.")
                    . ($provider === 'paypal' && (int) ($tier['trialDays'] ?? 0) > 0 ? ' No free trial applies with PayPal.' : ''),
                $grace,
                $stop,
                self::WITHDRAWAL,
            ];
        } else {
            $button = "Pay {$amount} once";
            $lines = [
                "Price: {$amount} once" . $withCode . ($inVAT !== '' ? $inVAT : $noVAT) . '.',
                "Pays for one {$every}, until about {$until}. It does not renew: the plan then ends and nothing more is taken. "
                    . 'No free trial applies.',
                self::WITHDRAWAL,
            ];
        }

        $wording = implode("\n", array_merge([$button], $lines));

        return $quote + [
            'button'         => $button,
            'lines'          => $lines,
            'wording'        => $wording,
            'token'          => substr(hash('sha256', $wording), 0, 32),
            'discountAmount' => $discountAmount,
            'firstPrice'     => $firstPrice ?? $quote['price'],
            'trialDays'      => $trial,
        ];
    }

    /**
     * What a card is charged for one period, and the tax within it. No VAT is
     * added to card payments at present. To add tax later, do it here: the
     * page, the amount sent to Stripe and the records all follow this.
     *
     * @return array{price: string, taxAmount: string, taxRate: string, currency: string}
     */
    private static function cardQuote(array $tier, string $billingCycle): array
    {
        return [
            'price'     => number_format((float) ($tier[$billingCycle === 'yearly' ? 'yearlyPrice' : 'monthlyPrice'] ?? 0), 2, '.', ''),
            'taxAmount' => '0.00',
            'taxRate'   => '0.00',
            'currency'  => PaymentManager::quote($tier, $billingCycle)['currency'],
        ];
    }

    /** How much a code takes off, or nothing when it cannot be used */
    private static function codeValue(array $tier, string $code, string $method, float $amount): float
    {
        $found = PaymentManager::validateDiscountCode($code, (string) $tier['tierSlug'], $method, $amount);

        return ($found['valid'] ?? false) ? min($amount, (float) ($found['discountAmount'] ?? 0)) : 0.0;
    }

    /**
     * Keep what the buyer chose and agreed to. PayPal subscriptions are recorded
     * by PayPalProvider::createSubscription(); this is for every other payment,
     * and for turning renewal off or on for a plan already bought ($subscriptionID).
     *
     * @return int The choiceID
     */
    public static function record(int $userID, int $tierID, string $billingCycle, bool $renews, string $provider,
        array $terms, ?int $subscriptionID = null): int
    {
        Database::query(
            "INSERT INTO tblRenewalChoices (userID, tierID, billingCycle, autoRenew, price, taxAmount, taxRate,
                currency, wording, agreedAt, provider, subscriptionID)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), ?, ?)",
            [$userID, $tierID, $billingCycle, (int) $renews, $terms['price'], $terms['taxAmount'], $terms['taxRate'],
                $terms['currency'], $terms['wording'], $provider, $subscriptionID],
            'iisissssssi'
        );
        return (int) Database::getLastInsertId();
    }
}
