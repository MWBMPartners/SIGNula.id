<?php
/**
 * 🧪 A new database can be built the way the web installer does it: the
 * install script, then every migration it does not already record as applied.
 *
 * Needs MySQL (the install script does not load on MariaDB) and a database
 * user that may create databases.
 *
 * @package SIGNula\Tests\Integration\Config
 */

namespace SIGNula\Tests\Integration\Config;

use SIGNula\Tests\DatabaseTestCase;

require_once PROJECT_ROOT . '/web/_backend/SqlScript.php';

class FreshInstallTest extends DatabaseTestCase
{
    protected bool $useTransactions = false;

    private string $original = '';
    private string $fresh = '';

    protected function setUp(): void
    {
        parent::setUp();
        if (str_contains($this->db->server_info, 'MariaDB')) {
            $this->markTestSkipped('The install script is for MySQL.');
        }
        $this->original = $this->db->query('SELECT DATABASE()')->fetch_row()[0];
        $this->fresh = $this->original . '_fresh_' . bin2hex(random_bytes(3));
        try {
            $this->db->query("CREATE DATABASE `{$this->fresh}`");
        } catch (\mysqli_sql_exception $e) {
            $this->fresh = '';
            $this->markTestSkipped('The test database user cannot create databases.');
        }
        $this->db->select_db($this->fresh);
    }

    protected function tearDown(): void
    {
        if ($this->fresh !== '') {
            $this->db->query("DROP DATABASE `{$this->fresh}`");
            $this->db->select_db($this->original);
            // the install script changes these for its own session
            $this->db->query('SET SESSION sql_mode = DEFAULT, foreign_key_checks = 1');
        }
        parent::tearDown();
    }

    public function testInstallScriptThenMigrations(): void
    {
        $root = PROJECT_ROOT . '/_database/';
        \SqlScript::run($this->db, file_get_contents($root . 'signula_complete_install_v2.5.0.sql'));

        $done = array_column($this->db->query(
            "SELECT migrationName FROM tblMigrations WHERE status = 'completed'"
        )->fetch_all(MYSQLI_ASSOC), 'migrationName');

        $files = glob($root . 'migrations/*.sql');
        natsort($files);
        $applied = 0;
        foreach ($files as $file) {
            if (!in_array(basename($file), $done, true)) {
                try {
                    \SqlScript::run($this->db, file_get_contents($file));
                } catch (\RuntimeException $e) {
                    $this->fail(basename($file) . ': ' . $e->getMessage());
                }
                $applied++;
            }
        }

        $this->assertGreaterThanOrEqual(47, $applied);

        // #170: the age rule's columns are there and its switch is off
        $this->db->query('SELECT ageStatus, childUntil, parentUntil FROM tblUsers');
        $this->assertSame('0', $this->db->query(
            "SELECT settingValue FROM tblSettings WHERE settingKey = 'compliance.age_gate.enabled'"
        )->fetch_row()[0]);

        // #234: VAT is off until the operator switches it on
        $this->assertSame(['0', 'inclusive'], array_column($this->db->query(
            "SELECT settingValue FROM tblSettings WHERE settingKey IN ('payment.tax_enabled', 'payment.price_listing')
              ORDER BY settingKey DESC"
        )->fetch_all(), 0));
    }
}
