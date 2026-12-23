<?php
/**
 * 🧪 Migration 058 releases only the accounts the old automatic rule locked.
 *
 * @package SIGNula\Tests\Integration\Auth
 */

namespace SIGNula\Tests\Integration\Auth;

use SIGNula\Tests\DatabaseTestCase;

class TemporaryLockoutMigrationTest extends DatabaseTestCase
{
    // The migration has schema statements, which end any open transaction
    protected bool $useTransactions = false;
    protected array $truncateTables = ['tblUsers', 'tblActivityLog', 'tblAdminAuditLog'];

    private const MARK = 'Account locked due to multiple failed login attempts';

    private function locked(int $failures, bool $automatic = true, bool $byAdmin = false, bool $spaced = false): int
    {
        $userID = $this->createTestUser([
            'accountStatus' => 'locked', 'failedLoginAttempts' => $failures,
        ])['userID'];
        if ($automatic) {
            $this->insertRecord('tblActivityLog', [
                'userID' => $userID, 'activityType' => 'account_locked', 'description' => self::MARK,
            ]);
        }
        if ($byAdmin) {
            $changes = json_encode(['previousStatus' => 'active', 'newStatus' => 'locked']);
            if ($spaced) {
                // MySQL hands JSON back with a space after each colon
                $changes = '{"newStatus": "locked", "previousStatus": "active"}';
            }
            $this->insertRecord('tblAdminAuditLog', [
                'userID' => 1, 'adminLevel' => 'super-admin', 'action' => 'update_user_status',
                'targetType' => 'user', 'targetID' => $userID,
                'changes' => $changes,
            ]);
        }
        return $userID;
    }

    private function migrate(): void
    {
        $this->db->multi_query(file_get_contents(
            PROJECT_ROOT . '/_database/migrations/058_temporary_lockout.sql'));
        do {
            if ($result = $this->db->store_result()) {
                $result->free();
            }
        } while ($this->db->more_results() && $this->db->next_result());
        $this->assertSame('', $this->db->error);
    }

    public function testOnlyAutomaticLocksAreReleased(): void
    {
        $this->db->query("UPDATE tblSettings SET settingValue = '8'
            WHERE settingKey = 'security.login.max_attempts'");
        try {
            $automatic = $this->locked(8);
            $adminLocked = $this->locked(9, false, true);
            $adminLockedAfterwards = $this->locked(8, true, true);
            $spacedRecord = $this->locked(8, true, true, true);
            $noRecord = $this->locked(8, false);
            $belowTheConfiguredLimit = $this->locked(6);

            $this->migrate();
            $this->migrate(); // safe to run twice

            $status = fn (int $id): string => $this->getRecord('tblUsers', ['userID' => $id])['accountStatus'];
            $this->assertSame('active', $status($automatic));
            $this->assertSame('locked', $status($adminLocked));
            $this->assertSame('locked', $status($adminLockedAfterwards));
            $this->assertSame('locked', $status($spacedRecord));
            $this->assertSame('locked', $status($noRecord));
            $this->assertSame('locked', $status($belowTheConfiguredLimit));
        } finally {
            $this->db->query("UPDATE tblSettings SET settingValue = '5'
                WHERE settingKey = 'security.login.max_attempts'");
        }
    }
}
