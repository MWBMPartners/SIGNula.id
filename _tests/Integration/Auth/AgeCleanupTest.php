<?php
/**
 * 🧪 The age rule's scheduled work (#170, block 6), from a fixed moment. Each
 * job is run twice: the second run must change nothing.
 *
 * @package SIGNula\Tests\Integration\Auth
 */

namespace SIGNula\Tests\Integration\Auth;

use SIGNula\Tests\DatabaseTestCase;

requireSource('_config/database.php');
requireSource('private_html/security/SecurityUtils.php');
requireSource('private_html/security/TokenService.php');
requireSource('private_html/utils/ErrorLogger.php');
requireSource('private_html/utils/ActivityLogger.php');
requireSource('private_html/email/EmailService.php');
requireSource('private_html/auth/Auth.php');
requireSource('private_html/auth/LogoutService.php');
requireSource('private_html/auth/AgeGate.php');
requireSource('private_html/auth/AccountManager.php');
requireSource('private_html/auth/ParentApproval.php');
requireSource('private_html/auth/AgeCleanup.php');
require_once PROJECT_ROOT . '/web/_backend/SqlScript.php';

class AgeCleanupTest extends DatabaseTestCase
{
    protected bool $useTransactions = false;

    protected array $truncateTables = [
        'tblParentApprovals', 'tblParentAddressBlocks', 'tblEmailQueue', 'tblUsers', 'tblRateLimits',
    ];

    private const NOW = '2030-06-15 12:00:00';
    private int $rows = 0;

    protected function setUp(): void
    {
        parent::setUp();
        setTestSetting('compliance.age_gate.enabled', '1');
        foreach (['066_parent_approval', '067_parent_account_created', '068_age_deadline'] as $migration) {
            \SqlScript::run($this->db, file_get_contents(PROJECT_ROOT . "/_database/migrations/{$migration}.sql"));
        }
    }

    // ------------------------------------------------------------- helpers

    private function approval(string $status, array $extra = []): int
    {
        $n = ++$this->rows;
        $row = $extra + [
            'status' => $status, 'parentEmail' => \SecurityUtils::encrypt('parent@family.example'),
            'parentEmailHash' => str_repeat('a', 64), 'linkHash' => hash('sha256', "link{$n}"),
            'expiresAt' => '2030-06-20 00:00:00',
        ];
        $columns = implode(', ', array_keys($row));
        $values = implode(', ', array_map(
            fn ($v) => $v === null ? 'NULL' : "'" . $this->db->real_escape_string((string) $v) . "'", $row));
        $this->db->query("INSERT INTO tblParentApprovals ({$columns}) VALUES ({$values})");
        return (int) $this->db->insert_id;
    }

    private function account(int $userID): array
    {
        return $this->db->query("SELECT * FROM tblUsers WHERE userID = {$userID}")->fetch_assoc();
    }

    private function user(array $data): int
    {
        return (int) $this->createTestUser($data)['userID'];
    }

    private function column(string $sql): array
    {
        return array_column($this->db->query($sql)->fetch_all(), 0);
    }

    /** @return array<string,int> the first run's counts, having checked the second does nothing */
    private function twice(): array
    {
        $at = new \DateTimeImmutable(self::NOW);
        $first = \AgeCleanup::run($at);
        $this->assertSame(0, $first['errors']);
        $mail = $this->column('SELECT emailID FROM tblEmailQueue');
        $second = \AgeCleanup::run($at);
        $this->assertSame(0, array_sum($second), json_encode($second));
        $this->assertSame($mail, $this->column('SELECT emailID FROM tblEmailQueue'));
        return $first;
    }

    private function mailTo(): array
    {
        return $this->column('SELECT recipientEmail FROM tblEmailQueue ORDER BY recipientEmail');
    }

    // --------------------------------------------------------------- jobs

    public function testAWithdrawnAccountIsClosedOnlyAfterTheCloseDays(): void
    {
        // close_days is 14: the first can still be undone, the second cannot
        $recent = $this->user(['ageStatus' => 'withdrawn']);
        $old = $this->user(['ageStatus' => 'withdrawn', 'email' => 'old@kid.example']);
        $this->approval('withdrawn', ['userID' => $recent, 'withdrawnAt' => '2030-06-01 12:00:01']);
        $this->approval('withdrawn', ['userID' => $old, 'withdrawnAt' => '2030-06-01 12:00:00']);

        $this->assertSame(1, $this->twice()['withdrawnClosed']);
        $this->assertNull($this->account($recent)['deletionScheduledFor']);
        $row = $this->account($old);
        $this->assertSame(['2030-07-15 12:00:00', 'age_rule', 'withdrawn'],
            [$row['deletionScheduledFor'], $row['deletionReason'], $row['ageStatus']]);
        $this->assertSame(['old@kid.example'], $this->mailTo());
    }

    public function testTheEndOfParentApproval(): void
    {
        $child = $this->user(['ageStatus' => 'child', 'childUntil' => '2033-12-31', 'parentUntil' => '2029-12-31',
            'email' => 'a@kid.example']);
        $waiting = $this->user(['ageStatus' => 'waiting_parent', 'childUntil' => '2033-12-31',
            'parentUntil' => '2029-12-31', 'email' => 'b@kid.example', 'ageDeadline' => '2030-06-01 00:00:00',
            'deletionRequestedAt' => '2030-05-01 00:00:00', 'deletionScheduledFor' => '2030-06-01 00:00:00',
            'deletionReason' => 'age_rule']);
        // Their own request stays
        $own = $this->user(['ageStatus' => 'waiting_parent', 'parentUntil' => '2029-12-31', 'email' => 'c@kid.example',
            'deletionRequestedAt' => '2030-06-01 00:00:00', 'deletionScheduledFor' => '2030-07-01 00:00:00']);
        // Needed up to and including today
        $still = $this->user(['ageStatus' => 'child', 'parentUntil' => '2030-06-15']);
        $this->approval('used', ['userID' => $child, 'parentUntil' => '2029-12-31']);

        $done = $this->twice();
        $this->assertSame(3, $done['approvalEnded']);
        $this->assertSame(1, $done['approvals'], 'the finished record goes');
        foreach ([$child, $waiting] as $id) {
            $row = $this->account($id);
            $this->assertSame(['child', null, null, null],
                [$row['ageStatus'], $row['parentUntil'], $row['deletionScheduledFor'], $row['ageDeadline']]);
        }
        $this->assertSame('2030-07-01 00:00:00', $this->account($own)['deletionScheduledFor']);
        $this->assertSame('2030-06-15', $this->account($still)['parentUntil']);
        $this->assertSame(['a@kid.example', 'b@kid.example', 'c@kid.example'], $this->mailTo());
    }

    public function testTurningEighteen(): void
    {
        $adult = $this->user(['ageStatus' => 'child', 'childUntil' => '2029-12-31']);
        $child = $this->user(['ageStatus' => 'child', 'childUntil' => '2030-06-15']);

        $this->assertSame(1, $this->twice()['adults']);
        $this->assertSame(['adult', null], [$this->account($adult)['ageStatus'], $this->account($adult)['childUntil']]);
        $this->assertSame('child', $this->account($child)['ageStatus']);
    }

    public function testFinishedAndRunOutRequestsAreCleared(): void
    {
        $here = $this->user(['ageStatus' => 'child']);
        $gone = $this->user(['deletedAt' => '2030-01-01 00:00:00']);
        $keep = [
            $this->approval('pending', ['expiresAt' => '2030-06-15 12:00:01']),
            // The code ran out 6 days ago: a new one can still be asked for
            $this->approval('approved', ['codeExpiresAt' => '2030-06-09 12:00:00']),
            $this->approval('used', ['userID' => $here, 'parentUntil' => '2030-06-15']),
            $this->approval('withdrawn', ['withdrawnAt' => '2030-06-10 00:00:00']),
        ];
        $this->approval('pending', ['expiresAt' => '2030-06-15 12:00:00']);
        $this->approval('declined');
        $this->approval('blocked');
        $this->approval('cancelled');
        $this->approval('approved', ['codeExpiresAt' => '2030-06-08 12:00:00']);
        $this->approval('redeemed', ['codeExpiresAt' => '2030-06-01 00:00:00']);
        $this->approval('withdrawn', ['withdrawnAt' => '2030-06-01 12:00:00']);
        $this->approval('used', ['userID' => $here, 'parentUntil' => '2030-06-14']);
        $this->approval('used', ['userID' => $gone, 'parentUntil' => '2035-12-31']);

        $this->assertSame(9, $this->twice()['approvals']);
        $this->assertEquals($keep, $this->column('SELECT approvalID FROM tblParentApprovals ORDER BY approvalID'));
    }

    public function testSentAndFailedParentEmailsAreRemoved(): void
    {
        $queue = function (string $template, string $status, string $created): void {
            \EmailService::sendTemplateEmail("{$status}@family.example", $template, ['link' => 'x', 'days' => 7]);
            $this->db->query("UPDATE tblEmailQueue SET status = '{$status}', createdAt = '{$created}'
                ORDER BY emailID DESC LIMIT 1");
        };
        $queue('parent_approval_request', 'sent', '2030-06-15 11:00:00');
        $queue('parent_approval_done', 'failed', '2030-06-15 11:00:00');
        $queue('parent_approval_request', 'pending', '2030-06-08 12:00:00');   // a week unsent
        $queue('parent_approval_request', 'pending', '2030-06-14 00:00:00');   // still to be sent
        \EmailService::queueEmail('other@family.example', 'Hello', null, 'Hello');
        $this->db->query("UPDATE tblEmailQueue SET status = 'sent' ORDER BY emailID DESC LIMIT 1");

        $this->assertSame(3, $this->twice()['emails']);
        $this->assertSame(['other@family.example', 'pending@family.example'], $this->mailTo());
    }

    public function testOldAddressBlocksAreRemoved(): void
    {
        $this->db->query("INSERT INTO tblParentAddressBlocks (emailHash, createdAt) VALUES
            ('" . str_repeat('a', 64) . "', '2025-06-15 12:00:00'),
            ('" . str_repeat('b', 64) . "', '2025-06-15 12:00:01')");

        $this->assertSame(1, $this->twice()['blocks']);
        $this->assertSame([str_repeat('b', 64)], $this->column('SELECT emailHash FROM tblParentAddressBlocks'));
    }

    public function testWithTheRuleOffNoAccountChanges(): void
    {
        setTestSetting('compliance.age_gate.enabled', '0');
        $withdrawn = $this->user(['ageStatus' => 'withdrawn']);
        $old = $this->user(['ageStatus' => 'child', 'childUntil' => '2029-12-31', 'parentUntil' => '2029-12-31']);
        $this->approval('withdrawn', ['userID' => $withdrawn, 'withdrawnAt' => '2030-01-01 00:00:00']);
        $this->approval('declined');

        $done = $this->twice();
        $this->assertSame([0, 0, 0, 1],
            [$done['withdrawnClosed'], $done['approvalEnded'], $done['adults'], $done['approvals']]);
        $this->assertNull($this->account($withdrawn)['deletionScheduledFor']);
        $this->assertSame('child', $this->account($old)['ageStatus']);
    }

    // ------------------------------------------------- deletion and export

    public function testDeletionTakesTheApprovalAndTheAgeColumnsWithIt(): void
    {
        $id = $this->user(['ageStatus' => 'child', 'childUntil' => '2033-12-31', 'parentUntil' => '2031-12-31']);
        $token = bin2hex(random_bytes(32));
        $this->approval('used', ['userID' => $id, 'linkHash' => hash('sha256', $token),
            'parentUntil' => '2031-12-31']);
        $this->assertSame('used', \ParentApproval::open($token)['status']);

        \AccountManager::permanentlyDeleteAccount($id);

        $row = $this->account($id);
        $this->assertSame([null, null, null, null],
            [$row['ageStatus'], $row['childUntil'], $row['parentUntil'], $row['ageDeadline']]);
        $this->assertSame([], $this->column('SELECT approvalID FROM tblParentApprovals'));
        $this->assertNull(\ParentApproval::open($token));
    }

    /** Should a record outlive its account, the parent is still not told it exists */
    public function testALinkToADeletedAccountSaysNothing(): void
    {
        $id = $this->user(['deletedAt' => '2030-01-01 00:00:00']);
        $token = bin2hex(random_bytes(32));
        $this->approval('used', ['userID' => $id, 'linkHash' => hash('sha256', $token)]);
        $this->assertNull(\ParentApproval::open($token));
        $this->assertSame('gone', \ParentApproval::withdraw($token));
    }

    public function testTheExportShowsTheApprovalDateAndNotTheParentsAddress(): void
    {
        $id = $this->user(['ageStatus' => 'child', 'childUntil' => '2033-12-31']);
        $collect = new \ReflectionMethod(\AccountManager::class, 'collectUserData');
        $plain = $collect->invoke(null, $this->user([]), []);
        $this->assertArrayNotHasKey('age_rule', $plain);
        $this->assertArrayNotHasKey('parent_approval', $plain);

        $this->approval('used', ['userID' => $id, 'approvedAt' => '2030-02-03 04:05:06']);
        $data = $collect->invoke(null, $id, $this->account($id));
        $this->assertSame('2030-02-03 04:05:06', $data['parent_approval'][0]['approved_at']);
        $this->assertSame('child', $data['age_rule']['status']);
        $json = json_encode($data);
        $this->assertStringNotContainsString('parent@family.example', $json);
        $this->assertStringNotContainsString(str_repeat('a', 64), $json);
    }
}
