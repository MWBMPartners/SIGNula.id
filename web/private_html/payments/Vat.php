<?php
/**
 * ============================================================================
 * 🧾 SIGNula - VAT, worked out in one place (#234)
 * ============================================================================
 *
 * The plan price in the database is the LISTED price; payment.price_listing says
 * whether it already includes VAT. Everywhere else, "price" and "amount" mean
 * the full sum the buyer pays, and the VAT is always taken out of that sum by
 * split(). No other code multiplies by a rate.
 *
 * VAT counts as on only when the switch is on AND a VAT number and a rate above
 * 0 are set, so a half-finished setup charges none. Sums are in whole pence,
 * rounded half up, once per payment. Settings are read from the database each
 * time (not the start-of-request copy), so a test or a long job sees a change.
 *
 * Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
 *
 * @package    SIGNula
 * @subpackage Payments
 * ============================================================================
 */

if (!defined('SIGNULA_INIT')) {
    http_response_code(403);
    die('Direct access not permitted');
}

class Vat
{
    /** Is VAT charged? */
    public static function on(): bool
    {
        $rate = (float) self::setting('payment.tax_rate', '20.00');

        return filter_var(self::setting('payment.tax_enabled', '0'), FILTER_VALIDATE_BOOLEAN)
            && self::number() !== '' && $rate > 0 && $rate <= 100;
    }

    /** The percentage charged: 0 when VAT is off */
    public static function rate(): float
    {
        return self::on() ? (float) self::setting('payment.tax_rate', '20.00') : 0.0;
    }

    /** Do the listed plan prices already include VAT? Anything but "exclusive" does */
    public static function inclusive(): bool
    {
        return self::setting('payment.price_listing', 'inclusive') !== 'exclusive';
    }

    /** The VAT registration number, '' when none is set */
    public static function number(): string
    {
        return trim(self::setting('payment.invoice.vat_number', ''));
    }

    /** The full sum to pay for a listed price, after any discount off that price */
    public static function price(float $listed): string
    {
        $pence = (int) round($listed * 100);
        if (!self::inclusive()) {
            $pence += self::share($pence, self::points(self::rate()), 10000);
        }

        return self::money($pence);
    }

    /** What a price box holds: "including VAT", "excluding VAT" or "no VAT" */
    public static function label(): string
    {
        return !self::on() ? 'no VAT' : (self::inclusive() ? 'including VAT' : 'excluding VAT');
    }

    /**
     * What a price page says beside a listed price: nothing with VAT off,
     * "including VAT", or the figure with VAT when it is added on top. Plain
     * text: escape it.
     */
    public static function note(float $listed, string $currency): string
    {
        if (!self::on() || $listed <= 0) {
            return '';
        }
        if (self::inclusive()) {
            return 'including VAT';
        }
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'CheckoutTerms.php';

        return '+ VAT (' . CheckoutTerms::money(self::price($listed), $currency) . ' including VAT)';
    }

    /**
     * The VAT within a full sum that was, or will be, taken.
     *
     * @return array{net: string, taxAmount: string, taxRate: string}
     */
    public static function split(float $gross): array
    {
        $rate = self::rate();
        $pence = (int) round($gross * 100);
        $points = self::points($rate);
        $tax = self::share($pence, $points, 10000 + $points);

        return ['net' => self::money($pence - $tax), 'taxAmount' => self::money($tax),
            'taxRate' => number_format($rate, 2, '.', '')];
    }

    /**
     * The VAT to show on a credit note for $now of a payment. It is what all
     * the money credited so far carries, less what was credited before, so part
     * refunds always add up to exactly the invoice's VAT. Today's rate and
     * switch play no part.
     */
    public static function part(float $invoiceVat, float $paid, float $creditedBefore, float $vatCreditedBefore, float $now): string
    {
        $pence = static fn (float $sum): int => (int) round($sum * 100);
        if ($pence($paid) <= 0) {
            return '0.00';
        }
        $soFar = self::share($pence($invoiceVat), min($pence($paid), $pence($creditedBefore) + $pence($now)), $pence($paid));

        return self::money(max(0, min($pence($now), $soFar - $pence($vatCreditedBefore))));
    }

    /** A rate in hundredths of a percent: 20% is 2000 */
    private static function points(float $rate): int
    {
        return (int) round($rate * 100);
    }

    /** $pence × $top / $bottom in whole pence, halves away from zero */
    private static function share(int $pence, int $top, int $bottom): int
    {
        $share = intdiv(2 * abs($pence) * $top + $bottom, 2 * $bottom);

        return $pence < 0 ? -$share : $share;
    }

    private static function money(int $pence): string
    {
        return number_format($pence / 100, 2, '.', '');
    }

    private static function setting(string $key, string $default): string
    {
        $row = Database::fetchOne('SELECT settingValue FROM tblSettings WHERE settingKey = ?', [$key], 's');

        return $row === null ? $default : (string) $row['settingValue'];
    }
}
