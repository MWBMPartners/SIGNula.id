<?php
/**
 * 🧪 The deletion job looks at each account again before deleting it.
 *
 * The test holds the account's row, starts the job (and, once, a parent's
 * approval) in other processes, waits for them to be stopped by the lock, and
 * then changes the account or lets go.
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

class ScheduledDeletionTest extends DatabaseTestCase
{
    // The workers are other processes, so the rows must really be committed
    protected bool $useTransactions = false;

    protected array $truncateTables = ['tblParentApprovals', 'tblEmailQueue', 'tblUsers', 'tblRateLimits'];

    protected function setUp(): void
    {
        parent::setUp();
        setTestSetting('compliance.age_gate.enabled', '1');
    }

    protected function tearDown(): void
    {
        $this->db->rollback();
        parent::tearDown();
    }

    private function due(array $extra = []): int
    {
        return (int) $this->createTestUser($extra + [
            'deletionRequestedAt' => '2020-01-01 00:00:00', 'deletionScheduledFor' => '2020-02-01 00:00:00',
        ])['userID'];
    }

    private function deleted(int $userID): bool
    {
        return $this->db->query("SELECT deletedAt FROM tblUsers WHERE userID = {$userID}")->fetch_row()[0] !== null;
    }

    /** @return array{0:resource, 1:array} */
    private function start(string $script, array $arguments = []): array
    {
        $env = getenv();
        $env['ENVIRONMENT'] = 'development';
        $env['DB_PORT'] = getenv('DB_PORT') ?: (ini_get('mysqli.default_port') ?: '3306');
        $env['ENCRYPTION_KEY'] = ENCRYPTION_KEY;
        $process = proc_open(
            array_merge([PHP_BINARY, '-d', 'sendmail_path=/bin/true', TESTS_ROOT . '/Fixtures/' . $script], $arguments),
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env
        );

        return [$process, $pipes];
    }

    private function answer(array $running): mixed
    {
        [$process, $pipes] = $running;
        $out = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        proc_close($process);
        $answer = json_decode($out, true);
        $this->assertNotNull($answer, $out . $errors);

        return $answer;
    }

    private function awaitStopped(int $howMany): void
    {
        $sql = "SELECT COUNT(*) FROM information_schema.innodb_trx WHERE trx_state = 'LOCK WAIT'";
        for ($i = 0; $i < 100; $i++) {
            usleep(150000);
            if ((int) $this->db->query($sql)->fetch_row()[0] >= $howMany) {
                return;
            }
        }
        $this->fail('The job never reached the lock');
    }

    /** Run the job, changing the account after it has made its list */
    private function changeWhileRunning(int $userID, string $change): array
    {
        $this->db->begin_transaction();
        $this->db->query("UPDATE tblUsers SET {$change} WHERE userID = {$userID}");
        $job = $this->start('deletion_worker.php');
        $this->awaitStopped(1);
        $this->db->commit();

        return $this->answer($job);
    }

    public function testDueAccountsAreDeletedAndOthersAreNot(): void
    {
        $due = $this->due();
        $later = $this->due(['deletionScheduledFor' => '2099-01-01 00:00:00']);
        $result = \AccountManager::processScheduledDeletions();
        $this->assertSame([1, 0], [$result['deleted'], $result['errors']]);
        $this->assertSame([true, false], [$this->deleted($due), $this->deleted($later)]);
    }

    public function testCancelledWhileTheJobRuns(): void
    {
        $id = $this->due();
        $result = $this->changeWhileRunning($id,
            'deletionRequestedAt = NULL, deletionScheduledFor = NULL, deletionReason = NULL');
        $this->assertSame([0, 0], [$result['deleted'], $result['errors']]);
        $this->assertFalse($this->deleted($id));
        $this->assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM tblEmailQueue')->fetch_row()[0]);
    }

    public function testPutBackWhileTheJobRuns(): void
    {
        $id = $this->due();
        $this->changeWhileRunning($id, "deletionScheduledFor = '2099-01-01 00:00:00'");
        $this->assertFalse($this->deleted($id));
    }

    /** Even before the rule's date has been cleared */
    public function testApprovedWhileTheJobRuns(): void
    {
        $id = $this->due(['ageStatus' => 'waiting_parent', 'deletionReason' => 'age_rule']);
        $this->changeWhileRunning($id, "ageStatus = 'child'");
        $this->assertFalse($this->deleted($id));
    }

    public function testTwoRunsAtOnceDeleteOnce(): void
    {
        $id = $this->due();
        $this->db->begin_transaction();
        $this->db->query("SELECT userID FROM tblUsers WHERE userID = {$id} FOR UPDATE")->free();
        $jobs = [$this->start('deletion_worker.php'), $this->start('deletion_worker.php')];
        $this->awaitStopped(2);
        $this->db->commit();
        $results = array_map([$this, 'answer'], $jobs);
        $this->assertSame(1, $results[0]['deleted'] + $results[1]['deleted']);
        $this->assertSame(0, $results[0]['errors'] + $results[1]['errors']);
        $this->assertTrue($this->deleted($id));
    }

    public function testAParentIsNotToldAnAccountOpenedThatWasJustDeleted(): void
    {
        $child = $this->createTestUser(['ageStatus' => 'waiting_parent', 'childUntil' => '2040-12-31',
            'parentUntil' => '2040-12-31']);
        $id = (int) $child['userID'];
        $this->assertSame('sent', \ParentApproval::ask('parent@family.example', 'b1', '192.0.2.1', $id));
        preg_match('/token=([0-9a-f]{64})/',
            $this->db->query('SELECT bodyText FROM tblEmailQueue ORDER BY emailID DESC LIMIT 1')->fetch_row()[0], $m);

        $this->db->begin_transaction();
        $this->db->query("UPDATE tblUsers SET deletedAt = NOW(), ageStatus = NULL WHERE userID = {$id}");
        $approval = $this->start('parent_worker.php', ['approve', json_encode([$m[1]])]);
        $this->awaitStopped(1);
        $this->db->commit();

        $this->assertSame('gone', $this->answer($approval));
        $this->assertSame('pending', $this->db->query('SELECT status FROM tblParentApprovals')->fetch_row()[0]);
    }
}
