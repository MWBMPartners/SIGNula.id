<?php
/**
 * ============================================================================
 * 🧪 VAT: the one place it is worked out (#234)
 * ============================================================================
 *
 * @package SIGNula\Tests\Integration\Payments
 */

namespace SIGNula\Tests\Integration\Payments;

use SIGNula\Tests\DatabaseTestCase;
use Vat;

requireSource('_config/database.php');
requireSource('private_html/payments/Vat.php');

class VatTest extends DatabaseTestCase
{
    protected bool $useTransactions = false;

    private const KEYS = ['payment.tax_enabled', 'payment.tax_rate', 'payment.price_listing', 'payment.invoice.vat_number'];

    private array $before = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::KEYS as $key) {
            $row = $this->db->query("SELECT settingValue FROM tblSettings WHERE settingKey = '{$key}'")->fetch_row();
            $this->before[$key] = $row[0] ?? null;
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->before as $key => $value) {
            $value === null ? $this->db->query("DELETE FROM tblSettings WHERE settingKey = '{$key}'") : $this->set($key, $value);
        }
        parent::tearDown();
    }

    private function set(string $key, string $value): void
    {
        $stmt = $this->db->prepare("INSERT INTO tblSettings (settingKey, settingValue, settingCategory) VALUES (?, ?, 'payment')
            ON DUPLICATE KEY UPDATE settingValue = VALUES(settingValue)");
        $stmt->bind_param('ss', $key, $value);
        $stmt->execute();
    }

    private function settings(string $on, string $number, string $listing = 'inclusive', string $rate = '20.00'): void
    {
        $this->set('payment.tax_enabled', $on);
        $this->set('payment.invoice.vat_number', $number);
        $this->set('payment.price_listing', $listing);
        $this->set('payment.tax_rate', $rate);
    }

    public function testVatNeedsTheSwitchAndANumber(): void
    {
        foreach ([['0', 'GB123456789', false], ['1', '', false], ['1', '  ', false], ['1', 'GB123456789', true],
            ['true', 'GB123456789', true], ['false', 'GB123456789', false]] as [$switch, $number, $on]) {
            $this->settings($switch, $number, 'exclusive');
            $this->assertSame($on, Vat::on(), "{$switch} / '{$number}'");
            $this->assertSame($on ? '12.00' : '10.00', Vat::price(10.00));
            $this->assertSame($on ? '2.00' : '0.00', Vat::split(12.00)['taxAmount']);
        }
        $this->settings('1', 'GB123456789', 'inclusive', '0');
        $this->assertFalse(Vat::on());
    }

    public function testListingIncludingAndExcluding(): void
    {
        $this->settings('1', 'GB123456789');
        $this->assertSame('9.99', Vat::price(9.99));
        $this->assertSame(['net' => '8.32', 'taxAmount' => '1.67', 'taxRate' => '20.00'], Vat::split(9.99));
        $this->settings('1', 'GB123456789', 'exclusive');
        $this->assertSame('11.99', Vat::price(9.99));
        $this->assertSame(['net' => '9.99', 'taxAmount' => '2.00', 'taxRate' => '20.00'], Vat::split(11.99));
    }

    public function testNetAndVatMakeTheSumTakenAndAnAddedVatSplitsBackOut(): void
    {
        foreach (['5.00', '17.50', '20.00'] as $rate) {
            $this->settings('1', 'GB123456789', 'exclusive', $rate);
            $points = (int) round((float) $rate * 100);
            // Every penny up to £1,000, with the same sums as Vat (read once)
            $wrong = [];
            for ($pence = 1; $pence <= 100000; $pence += ($pence < 500 ? 1 : 97)) {
                $added = intdiv(2 * $pence * $points + 10000, 20000);
                $gross = Vat::price($pence / 100);
                $parts = Vat::split((float) $gross);
                if ((int) round($gross * 100) !== $pence + $added
                    || (int) round($parts['net'] * 100) !== $pence
                    || (int) round($parts['taxAmount'] * 100) !== $added) {
                    $wrong[] = $pence;
                }
            }
            $this->assertSame([], $wrong, $rate);
        }
    }

    /** Part refunds add up to exactly the VAT charged, whatever the settings say now */
    public function testTheVatOnPartRefundsAddsUpExactly(): void
    {
        $this->settings('0', '');
        foreach ([[10.00, 1.67, [3.33, 3.33, 3.34]], [10.00, 1.67, [0.01, 9.98, 0.01]], [9.99, 1.67, [0.03, 0.03, 9.93]],
            [99.99, 16.67, [33.33, 33.33, 33.33]], [10.00, 0.00, [4.00, 6.00]]] as [$paid, $vat, $parts]) {
            [$gross, $credited] = [0.0, 0.0];
            foreach ($parts as $part) {
                $share = (float) Vat::part($vat, $paid, $gross, $credited, $part);
                $this->assertGreaterThanOrEqual(0.0, $share);
                [$gross, $credited] = [$gross + $part, $credited + $share];
            }
            $this->assertSame(number_format($vat, 2), number_format($credited, 2), "{$paid} " . implode('+', $parts));
        }
    }
}
