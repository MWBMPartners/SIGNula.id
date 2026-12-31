<?php
/**
 * 🧪 Migration 082 (#234): VAT is switched off once, and a later choice is kept.
 *
 * @package SIGNula\Tests\Integration\Config
 */

namespace SIGNula\Tests\Integration\Config;

use SIGNula\Tests\DatabaseTestCase;

class VatSettingsMigrationTest extends DatabaseTestCase
{
    protected bool $useTransactions = false;

    private const NEW = "'payment.price_listing', 'payment.invoice.last_number', 'payment.vat_off_applied'";

    private array $before = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->before = $this->rows();
    }

    protected function tearDown(): void
    {
        foreach ($this->rows() as $key => $value) {
            array_key_exists($key, $this->before)
                ? $this->db->query("UPDATE tblSettings SET settingValue = '{$this->before[$key]}' WHERE settingKey = '{$key}'")
                : $this->db->query("DELETE FROM tblSettings WHERE settingKey = '{$key}'");
        }
        parent::tearDown();
    }

    private function rows(): array
    {
        return array_column($this->db->query(
            "SELECT settingKey, settingValue FROM tblSettings WHERE settingKey IN ('payment.tax_enabled', " . self::NEW . ')'
        )->fetch_all(MYSQLI_ASSOC), 'settingValue', 'settingKey');
    }

    private function migrate(): void
    {
        $this->db->multi_query(file_get_contents(dirname(__DIR__, 3) . '/_database/migrations/082_vat_settings.sql'));
        do {
            if ($result = $this->db->store_result()) {
                $result->free();
            }
        } while ($this->db->more_results() && $this->db->next_result());
        $this->assertSame('', $this->db->error);
    }

    public function testVatIsSwitchedOffOnceAndALaterChoiceIsKept(): void
    {
        // As a database was before: VAT on, none of the new rows
        $this->db->query('DELETE FROM tblSettings WHERE settingKey IN (' . self::NEW . ')');
        $this->db->query("UPDATE tblSettings SET settingValue = '1' WHERE settingKey = 'payment.tax_enabled'");

        $this->migrate();
        $rows = $this->rows();
        $this->assertSame(['0', 'inclusive', '0', '1'], [$rows['payment.tax_enabled'], $rows['payment.price_listing'],
            $rows['payment.invoice.last_number'], $rows['payment.vat_off_applied']]);

        $this->db->query("UPDATE tblSettings SET settingValue = '1' WHERE settingKey = 'payment.tax_enabled'");
        $this->migrate();
        $this->assertSame('1', $this->rows()['payment.tax_enabled']);
    }
}
