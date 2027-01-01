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
 * Only what is true today is said. Whether these words, and the button's, meet
 * the law is to be confirmed by a lawyer.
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

    /**
     * Who sells the plans, from the invoice settings. What is not set shows as a
     * clear placeholder: nothing is guessed.
     *
     * @return array{name: string, address: string, email: string}
     */
    public static function seller(): array
    {
        $value = getSetting('payment.invoice.company_address', '');
        $parts = is_array($value) ? $value : (json_decode((string) $value, true) ?? ['line1' => (string) $value]);
        $address = implode(', ', array_filter(array_map(static fn ($p): string => trim((string) $p), (array) $parts)));

        return [
            'name'    => trim((string) getSetting('payment.invoice.company_name', '')) ?: 'MWBM Partners Ltd (t/a MWservices)',
            'address' => $address !== '' ? $address : '[postal address not yet set]',
            'email'   => trim((string) getSetting('payment.invoice.contact_email', '')) ?: '[contact e-mail address not yet set]',
        ];
    }

    public static function sellerLine(): string
    {
        $seller = self::seller();

        return "{$seller['name']}, {$seller['address']}. E-mail: {$seller['email']}";
    }

    /**
     * Where to write for help, as HTML. The account site has no support page, so
     * this is the seller's e-mail address; with none set, no link is offered.
     */
    public static function supportLink(): string
    {
        $email = self::seller()['email'];
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return 'contact support';
        }
        $email = htmlspecialchars($email, ENT_QUOTES, 'UTF-8');

        return "contact support at <a href=\"mailto:{$email}\">{$email}</a>";
    }

    /**
     * The 14-day right as this site honours it, for every buyer. The wording and
     * what the law requires are still to be confirmed by a lawyer.
     */
    public static function withdrawalWords(): string
    {
        return 'You can change your mind within 14 days of buying: starting the day after you buy, and again after '
            . 'the first payment that follows a free trial, after the first payment for a changed plan and after each yearly '
            . 'renewal. We refund the payment in '
            . 'full, within 14 days of you telling us. To withdraw, press "Withdraw from contract here" on the Billing '
            . 'page of your account, or write to ' . self::seller()['email'] . '. You do not have to give a reason.';
    }

    /** When the billing job's reminders go (PlanNotices; same settings, same floor) */
    public static function reminderWords(bool $yearly, bool $trial): string
    {
        $short = max(1, (int) getSetting('payment.reminder_days', 7));
        $long = max($short, (int) getSetting('payment.reminder_days_yearly', 30));

        return 'We e-mail you ' . ($yearly && $long > $short ? "{$long} days and again {$short} days" : "{$short} days")
            . ' before each renewal' . ($trial ? ' and before the first payment after the trial' : '') . '.';
    }

    /** The model withdrawal form. Its words are to be confirmed by a lawyer */
    public static function modelForm(): string
    {
        $seller = self::seller();

        return "To: {$seller['name']}, {$seller['address']}, {$seller['email']}\n"
            . "I/We (*) give notice that I/We (*) withdraw from my/our (*) contract for the following service:\n"
            . "Ordered on:\nName:\nAddress:\nSignature (only if sent on paper):\nDate:\n(*) Delete as appropriate.";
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
     * The price and words for paying by $provider ('paypal', 'stripe' or
     * 'coinbase'). Every one is charged PaymentManager::quote()'s price.
     *
     * A valid code comes off the listed price, before any VAT is added, and off
     * one payment only: the single one, or the first of a renewing card plan.
     * No code applies to a PayPal subscription, or to a renewing card plan with
     * a free trial (callers refuse it), as which payment it would come off is
     * not settled. Cryptocurrency then takes its own discount off that sum.
     *
     * price is each payment when renewing, or the one payment; firstPrice is
     * what is charged for the first period (nothing during a trial aside).
     * discountAmount is what the code takes off the sum paid; discountTotal is
     * that and any cryptocurrency discount. The providers are sent these values
     * and nothing else (#223, #234).
     *
     * @return array{button: string, lines: list<string>, wording: string, token: string, price: string,
     *               firstPrice: string, trialDays: int, taxAmount: string, taxRate: string, currency: string,
     *               discountAmount: float, discountTotal: float}
     */
    public static function build(array $tier, string $billingCycle, bool $renews, string $provider, string $discountCode = ''): array
    {
        $yearly = $billingCycle === 'yearly';
        $every = $yearly ? 'year' : 'month';
        $quote = PaymentManager::quote($tier, $billingCycle);
        $currency = $quote['currency'];
        $trial = $renews && $provider === 'stripe' ? max(0, (int) ($tier['trialDays'] ?? 0)) : 0;
        $full = (float) $quote['price'];
        $charged = $quote['price'];
        $discountAmount = 0.0;

        if ($discountCode !== '' && $trial === 0 && !($renews && $provider === 'paypal')) {
            $listed = (float) ($tier[$yearly ? 'yearlyPrice' : 'monthlyPrice'] ?? 0);
            $off = self::codeValue($tier, $discountCode, $provider, $listed);
            if ($off > 0) {
                $charged = Vat::price(max(0, round($listed - $off, 2)));
                $discountAmount = round($full - (float) $charged, 2);
            }
        }
        $cryptoOff = $provider === 'coinbase' ? (float) getSetting('payment.crypto.discount_percent', '0') : 0.0;
        if ($cryptoOff > 0) {
            $charged = number_format(round((float) $charged * (1 - $cryptoOff / 100), 2), 2, '.', '');
        }

        $firstPrice = null;
        if ($renews && $discountAmount > 0) {
            $firstPrice = $charged;
        } elseif ($charged !== $quote['price']) {
            $vat = Vat::split((float) $charged);
            $quote = ['price' => $charged, 'taxAmount' => $vat['taxAmount'], 'taxRate' => $vat['taxRate']] + $quote;
        }

        $amount = self::money($quote['price'], $currency);
        $inVAT = (float) $quote['taxAmount'] > 0
            ? ', including ' . self::money($quote['taxAmount'], $currency) . ' VAT ('
                . rtrim(rtrim($quote['taxRate'], '0'), '.') . '%)'
            : '';
        $noVAT = '. No VAT is added';
        $until = gmdate('j F Y', strtotime('+1 ' . $every) ?: time());
        $stop = 'You can turn renewal off, or cancel, on the Billing page of your account before the next payment date. '
            . 'Your plan then stays on until the end of the time paid for.';
        $grace = 'If a renewal payment fails, your plan stays on for ' . SubscriptionRenewals::GRACE_DAYS . ' days and then ends.';

        $now = self::money($firstPrice ?? $quote['price'], $currency);
        $withCode = $discountAmount > 0 && $provider !== 'paypal'
            ? ' with the code ' . $discountCode . ' (' . self::money($discountAmount, $currency) . ' off)' : '';
        if ($cryptoOff > 0) {
            $withCode .= ', after the ' . $cryptoOff . '% cryptocurrency discount';
        }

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
                self::reminderWords($yearly, $trial > 0),
                $grace,
                $stop,
                self::withdrawalWords(),
                'Sold by ' . self::sellerLine(),
            ];
        } else {
            $button = "Pay {$amount} once";
            $lines = [
                "Price: {$amount} once" . $withCode . ($inVAT !== '' ? $inVAT : $noVAT) . '.',
                "Pays for one {$every}, until about {$until}. It does not renew: the plan then ends and nothing more is taken. "
                    . 'No free trial applies.',
                self::withdrawalWords(),
                'Sold by ' . self::sellerLine(),
            ];
        }

        $wording = implode("\n", array_merge([$button], $lines));

        return $quote + [
            'button'         => $button,
            'lines'          => $lines,
            'wording'        => $wording,
            'token'          => substr(hash('sha256', $wording), 0, 32),
            'discountAmount' => $discountAmount,
            'discountTotal'  => round($full - (float) ($firstPrice ?? $quote['price']), 2),
            'firstPrice'     => $firstPrice ?? $quote['price'],
            'trialDays'      => $trial,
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
