<?php
/**
 * 🧪 Migration 078 (#220): upgrading an older database gives the same tables as
 * a fresh install, and only one plan may carry a provider subscription id.
 *
 * @package SIGNula\Tests\Integration\Config
 */

namespace SIGNula\Tests\Integration\Config;

use SIGNula\Tests\DatabaseTestCase;

class AutomaticRenewalMigrationTest extends DatabaseTestCase
{
    // Schema statements end any open transaction
    protected bool $useTransactions = false;

    protected array $truncateTables = ['tblSubscriptions'];

    protected function tearDown(): void
    {
        $this->truncateTables($this->truncateTables);
        $this->db->query("DELETE FROM tblSettings WHERE settingKey = 'payment.auto_renew_default' AND settingValue <> '1'");
        parent::tearDown();
    }

    private function migrate(): void
    {
        // 081 adds to the tables 078 makes, so it belongs with it
        foreach (['078_automatic_renewal', '081_daily_provider_check'] as $name) {
            $this->db->multi_query(file_get_contents(dirname(__DIR__, 3) . "/_database/migrations/{$name}.sql"));
            do {
                if ($result = $this->db->store_result()) {
                    $result->free();
                }
            } while ($this->db->more_results() && $this->db->next_result());
            $this->assertSame('', $this->db->error, $name);
        }
    }

    /** The table as MySQL describes it, without the next id to be used */
    private function shape(string $table): string
    {
        $create = $this->db->query("SHOW CREATE TABLE `{$table}`")->fetch_row()[1];
        return preg_replace('/ AUTO_INCREMENT=\d+/', '', $create);
    }

    private function row(int $userID, ?string $providerID): int
    {
        return $this->insertRecord('tblSubscriptions', [
            'userID' => $userID, 'tierID' => 2, 'subscriptionStatus' => 'cancelled', 'startDate' => '2097-01-10',
            'currentPeriodStart' => '2097-01-10', 'currentPeriodEnd' => '2097-02-10',
            'paymentProviderSubscriptionID' => $providerID,
        ]);
    }

    public function testAnUpgradedDatabaseMatchesAFreshInstall(): void
    {
        $fresh = array_map($this->shape(...), ['p' => 'tblProviderPlans', 'c' => 'tblRenewalChoices', 's' => 'tblSubscriptions']);

        // As the database was before 078
        $this->db->query('DROP TABLE tblProviderPlans');
        $this->db->query('DROP TABLE tblRenewalChoices');
        $this->db->query('ALTER TABLE tblSubscriptions DROP INDEX uk_sub_provider_id, ADD INDEX idx_sub_provider_id (paymentProviderSubscriptionID)');
        $this->db->query("DELETE FROM tblSettings WHERE settingKey = 'payment.auto_renew_default'");

        $user = $this->createTestUser()['userID'];
        $older = $this->row($user, 'I-TWICE');
        $newer = $this->row($user, 'I-TWICE');
        $empty = [$this->row($user, ''), $this->row($user, '')];
        // Details that are an empty list, and a list with something in it
        $lists = [];
        foreach (['I-LIST' => '[]', 'I-FULL' => '["kept"]'] as $id => $details) {
            $lists[$id] = $this->row($user, $id);
            $this->db->query("UPDATE tblSubscriptions SET metadata = '{$details}' WHERE subscriptionID = {$lists[$id]}");
            $this->row($user, $id);
        }

        $this->migrate();
        $this->migrate();

        $upgraded = array_map($this->shape(...), ['p' => 'tblProviderPlans', 'c' => 'tblRenewalChoices', 's' => 'tblSubscriptions']);
        // MySQL lists keys in the order they were added
        $sorted = static function (string $create): array {
            $lines = array_map(static fn (string $line): string => rtrim($line, ','), explode("\n", $create));
            sort($lines);
            return $lines;
        };
        foreach ($fresh as $key => $create) {
            $this->assertSame($sorted($create), $sorted($upgraded[$key]), $key);
        }

        $get = fn (int $id) => $this->db->query("SELECT paymentProviderSubscriptionID AS id,
            JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.formerProviderSubscriptionID')) AS former
            FROM tblSubscriptions WHERE subscriptionID = {$id}")->fetch_assoc();
        $this->assertSame(['id' => 'I-TWICE', 'former' => null], $get($newer));
        $this->assertSame(['id' => null, 'former' => 'I-TWICE'], $get($older));
        foreach ($lists as $id => $row) {
            $this->assertSame(['id' => null, 'former' => $id], $get($row), $id);
        }
        $this->assertSame('["kept"]', $this->db->query("SELECT JSON_EXTRACT(metadata, '$.previousMetadata')
            FROM tblSubscriptions WHERE subscriptionID = {$lists['I-FULL']}")->fetch_row()[0]);
        foreach ($empty as $id) {
            $this->assertSame(['id' => null, 'former' => null], $get($id));
        }

        $this->assertSame('1', $this->db->query("SELECT settingValue FROM tblSettings WHERE settingKey = 'payment.auto_renew_default'")->fetch_row()[0]);
    }

    public function testTwoPlansCannotCarryOneProviderSubscription(): void
    {
        $user = $this->createTestUser()['userID'];
        $this->row($user, 'I-ONCE');
        $this->row($user, null);
        $this->row($user, null);

        $this->expectException(\mysqli_sql_exception::class);
        $this->expectExceptionMessage('Duplicate');
        $this->row($user, 'I-ONCE');
    }

    /** An empty id must be stored as none, or the second plan without one would be refused */
    public function testAnEmptyProviderIdIsStoredAsNone(): void
    {
        foreach (['_config/database.php', 'private_html/utils/ActivityLogger.php', 'private_html/payments/PaymentManager.php'] as $source) {
            requireSource($source);
        }
        foreach ([1, 2] as $unused) {
            $answer = \PaymentManager::createSubscription($this->createTestUser()['userID'], 2, 'monthly', 'manual',
                ['paymentProviderSubscriptionID' => '']);
            $this->assertTrue($answer['success'], $answer['message']);
        }
        $this->assertSame('2', $this->db->query('SELECT COUNT(*) FROM tblSubscriptions WHERE paymentProviderSubscriptionID IS NULL')->fetch_row()[0]);
    }
}
