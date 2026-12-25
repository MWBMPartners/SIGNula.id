<?php
/**
 * 🧪 Migration 064 (age rule, #170): run twice on a database that lacks it.
 *
 * Needs a database user that may create databases.
 *
 * @package SIGNula\Tests\Integration\Config
 */

namespace SIGNula\Tests\Integration\Config;

use SIGNula\Tests\DatabaseTestCase;

require_once PROJECT_ROOT . '/web/_backend/SqlScript.php';
requireSource('_config/database.php');
requireSource('private_html/auth/AgeRule.php');

class AgeRuleMigrationTest extends DatabaseTestCase
{
    protected bool $useTransactions = false;

    private string $original = '';
    private string $scratch = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->original = $this->db->query('SELECT DATABASE()')->fetch_row()[0];
        $this->scratch = $this->original . '_age_' . bin2hex(random_bytes(3));
        try {
            $this->db->query("CREATE DATABASE `{$this->scratch}`");
        } catch (\mysqli_sql_exception $e) {
            $this->scratch = '';
            $this->markTestSkipped('The test database user cannot create databases.');
        }
        // As the two tables stand before 064
        $this->db->query("CREATE TABLE `{$this->scratch}`.tblSettings LIKE `{$this->original}`.tblSettings");
        $this->db->query("CREATE TABLE `{$this->scratch}`.tblUsers (userID INT PRIMARY KEY)");
        $this->db->query("INSERT INTO `{$this->scratch}`.tblUsers VALUES (1)");
        $this->db->select_db($this->scratch);
    }

    protected function tearDown(): void
    {
        if ($this->scratch !== '') {
            $this->db->select_db($this->original);
            $this->db->query("DROP DATABASE `{$this->scratch}`");
        }
        parent::tearDown();
    }

    private function migrate(string $file = '064_age_rule.sql'): void
    {
        \SqlScript::run($this->db, file_get_contents(PROJECT_ROOT . '/_database/migrations/' . $file));
    }

    private function countryAges(): array
    {
        return json_decode($this->db->query(
            "SELECT settingValue FROM tblSettings WHERE settingKey = 'compliance.age_gate.country_ages'"
        )->fetch_row()[0], true);
    }

    /** A database that already ran 064, with an age somebody changed */
    public function testMigration065AddsTheCountriesAndKeepsWhatIsThere(): void
    {
        $this->migrate();
        $this->db->query("UPDATE tblSettings SET settingValue = '{\"GB\":14,\"IN\":16,\"OTHER\":13}'
            WHERE settingKey = 'compliance.age_gate.country_ages'");

        foreach ([1, 2] as $run) {
            $this->migrate('065_age_rule_countries.sql');
            $ages = $this->countryAges();
            $this->assertSame(14, $ages['GB'], "run {$run}");
            $this->assertSame(16, $ages['IN'], 'an edited age is kept');
            $this->assertSame(14, $ages['KR']);
            $this->assertSame(18, $ages['ZW']);
            $this->assertCount(24, $ages);
        }
    }

    /** An unreadable or emptied value is not touched: the code's own list applies */
    public function testMigration065LeavesAnUnusableValueAlone(): void
    {
        $this->migrate();
        foreach (['', 'not json', '{}', '[13]'] as $value) {
            $this->db->query("UPDATE tblSettings SET settingValue = '{$value}'
                WHERE settingKey = 'compliance.age_gate.country_ages'");
            $this->migrate('065_age_rule_countries.sql');
            $this->assertSame($value, $this->db->query(
                "SELECT settingValue FROM tblSettings WHERE settingKey = 'compliance.age_gate.country_ages'"
            )->fetch_row()[0], $value);
        }
    }

    /** AgeRule::ready() asked afresh, on the application's own connection */
    private function ready(string $database): bool
    {
        \Database::getConnection()->select_db($database);
        (new \ReflectionProperty(\AgeRule::class, 'ready'))->setValue(null, null);
        try {
            return \AgeRule::ready();
        } finally {
            \Database::getConnection()->select_db($this->original);
            (new \ReflectionProperty(\AgeRule::class, 'ready'))->setValue(null, null);
        }
    }

    public function testReadyOnlyWithAllThreeColumns(): void
    {
        $this->assertFalse($this->ready($this->scratch), 'before 064');
        $this->migrate();
        $this->assertFalse($this->ready($this->scratch), 'before 068');
        $this->migrate('068_age_deadline.sql');
        $this->assertTrue($this->ready($this->scratch));
        $this->db->query('ALTER TABLE tblUsers DROP COLUMN parentUntil');
        $this->assertFalse($this->ready($this->scratch), 'one short');
    }

    public function testRunsTwiceAndKeepsWhatIsThere(): void
    {
        $this->migrate();

        $user = $this->db->query('SELECT * FROM tblUsers')->fetch_assoc();
        $this->assertSame(['userID', 'ageStatus', 'childUntil', 'parentUntil'], array_keys($user));
        $this->assertNull($user['ageStatus'], 'existing accounts have not been asked');

        $settings = fn (): array => array_column($this->db->query(
            "SELECT settingKey, settingValue FROM tblSettings WHERE settingKey LIKE 'compliance.age_gate.%'"
        )->fetch_all(MYSQLI_ASSOC), 'settingValue', 'settingKey');

        $stored = $settings();
        $this->assertSame('0', $stored['compliance.age_gate.enabled']);
        $this->assertSame('13', $stored['compliance.age_gate.minimum_age']);
        $this->assertSame('14', $stored['compliance.age_gate.close_days']);
        $this->assertSame('30', $stored['compliance.age_gate.waiting_days']);
        $this->assertSame(15, json_decode($stored['compliance.age_gate.country_ages'], true)['FR']);

        $this->db->query("UPDATE tblSettings SET settingValue = '45' WHERE settingKey = 'compliance.age_gate.waiting_days'");
        $this->db->query("UPDATE tblUsers SET ageStatus = 'child', childUntil = '2030-12-31'");

        $this->migrate();

        $this->assertSame('45', $settings()['compliance.age_gate.waiting_days']);
        $this->assertCount(5, $settings());
        $this->assertSame('child', $this->db->query('SELECT ageStatus FROM tblUsers')->fetch_row()[0]);
    }
}
