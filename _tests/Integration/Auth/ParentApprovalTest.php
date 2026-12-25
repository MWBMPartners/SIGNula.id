<?php
/**
 * 🧪 A parent's approval (#170, block 4).
 *
 * The limits are counted in tblRateLimits; the tests age rows there, and dates
 * on the requests, instead of waiting.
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
require_once PROJECT_ROOT . '/web/_backend/SqlScript.php';

class ParentApprovalTest extends DatabaseTestCase
{
    // The workers are other processes, so the rows must really be committed
    protected bool $useTransactions = false;

    protected array $truncateTables = [
        'tblParentApprovals', 'tblParentAddressBlocks', 'tblRateLimits', 'tblEmailQueue', 'tblUsers', 'tblActivityLog',
        'tblUserSessions',
    ];

    private const PARENT = 'parent@family.example';
    private const UNTIL = '2040-12-31';

    protected function setUp(): void
    {
        parent::setUp();
        setTestSetting('compliance.age_gate.enabled', '1');
        // Other tests empty the template table; 066 is safe to run again
        \SqlScript::run($this->db, file_get_contents(PROJECT_ROOT . '/_database/migrations/066_parent_approval.sql'));
        \SqlScript::run($this->db, file_get_contents(PROJECT_ROOT . '/_database/migrations/067_parent_account_created.sql'));
        \SqlScript::run($this->db, file_get_contents(PROJECT_ROOT . '/_database/migrations/068_age_deadline.sql'));
    }

    // ------------------------------------------------------------- helpers

    private function ask(string $parent = self::PARENT, string $browser = 'b1', string $ip = '192.0.2.1',
        ?int $userID = null): string
    {
        return \ParentApproval::ask($parent, $browser, $ip, $userID, self::UNTIL, self::UNTIL);
    }

    /** @return list<array{recipientEmail:string, subject:string, bodyText:string, bodyHTML:?string, userID:?int}> */
    private function mail(): array
    {
        return $this->db->query('SELECT recipientEmail, subject, bodyText, bodyHTML, userID FROM tblEmailQueue ORDER BY emailID')
            ->fetch_all(MYSQLI_ASSOC);
    }

    private function lastLink(): string
    {
        $mail = $this->mail();
        $this->assertSame(1, preg_match('/token=([0-9a-f]{64})/', end($mail)['bodyText'], $m), end($mail)['bodyText']);
        return $m[1];
    }

    private function lastCode(): string
    {
        $mail = $this->mail();
        $this->assertSame(1, preg_match('/^([A-Z2-9]{10})$/m', end($mail)['bodyText'], $m), end($mail)['bodyText']);
        return $m[1];
    }

    /** Asked and approved, for a child with no account: [link, code] */
    private function approved(string $parent = self::PARENT, string $browser = 'b1'): array
    {
        $this->db->query('DELETE FROM tblRateLimits');
        $this->assertSame('sent', $this->ask($parent, $browser));
        $token = $this->lastLink();
        $this->assertSame('ok', \ParentApproval::approve($token));
        return [$token, $this->lastCode()];
    }

    private function row(string $token): array
    {
        $hash = hash('sha256', $token);
        return $this->db->query("SELECT * FROM tblParentApprovals WHERE linkHash = '{$hash}'")->fetch_assoc();
    }

    private function tally(string $sql): int
    {
        return (int) $this->db->query($sql)->fetch_row()[0];
    }

    private function child(array $extra = []): array
    {
        return $this->createTestUser($extra + [
            'ageStatus' => 'waiting_parent', 'childUntil' => self::UNTIL, 'parentUntil' => self::UNTIL,
        ]);
    }

    private function account(array $user): array
    {
        return $this->db->query("SELECT * FROM tblUsers WHERE userID = {$user['userID']}")->fetch_assoc();
    }

    /**
     * Run calls at the same moment: hold the lock they all need, start them,
     * let go.
     *
     * @param list<array{0:string, 1:array}> $calls
     * @return list<mixed> their answers
     */
    private function atOnce(array $calls): array
    {
        $name = "CONCAT('signula_parent_', LEFT(SHA2(DATABASE(), 256), 32))";
        $this->assertSame(1, $this->tally("SELECT GET_LOCK({$name}, 5)"));
        $env = getenv();
        $env['ENVIRONMENT'] = 'development';
        $env['DB_PORT'] = getenv('DB_PORT') ?: (ini_get('mysqli.default_port') ?: '3306');
        $env['ENCRYPTION_KEY'] = ENCRYPTION_KEY;
        $running = [];
        foreach ($calls as [$method, $arguments]) {
            $process = proc_open(
                [PHP_BINARY, '-d', 'sendmail_path=/bin/true', TESTS_ROOT . '/Fixtures/parent_worker.php',
                    $method, json_encode($arguments)],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env
            );
            $running[] = [$process, $pipes];
        }
        $waiting = 0;
        for ($i = 0; $i < 100 && $waiting < count($calls); $i++) {
            usleep(100000);
            $waiting = $this->tally("SELECT COUNT(*) FROM information_schema.PROCESSLIST
                WHERE DB = DATABASE() AND STATE = 'User lock'");
        }
        $this->db->query("SELECT RELEASE_LOCK({$name})");
        $answers = [];
        foreach ($running as [$process, $pipes]) {
            $output = stream_get_contents($pipes[1]);
            $errors = stream_get_contents($pipes[2]);
            proc_close($process);
            $answer = json_decode($output, true);
            $this->assertNotNull($answer, $output . $errors);
            $answers[] = $answer;
        }
        $this->assertSame(count($calls), $waiting, 'the calls did not all wait for the lock');
        return $answers;
    }

    // ------------------------------------------------------------- asking

    public function testAskingStoresNoSecretAsItIsAndSaysNothingAboutTheChild(): void
    {
        $this->assertSame('sent', $this->ask());
        $mail = $this->mail();
        $this->assertSame([self::PARENT], array_column($mail, 'recipientEmail'));
        $this->assertNull($mail[0]['userID']);
        $token = $this->lastLink();

        $row = $this->row($token);
        $this->assertSame(['pending', null, self::UNTIL], [$row['status'], $row['userID'], $row['childUntil']]);
        $this->assertStringNotContainsString($token, json_encode($row));
        $this->assertStringNotContainsString('family', json_encode($row));
        $this->assertSame(self::PARENT, \SecurityUtils::decrypt($row['parentEmail']));
        $this->assertSame(7, $this->tally("SELECT TIMESTAMPDIFF(DAY, createdAt, expiresAt) FROM tblParentApprovals"));

        $open = \ParentApproval::open($token);
        $this->assertSame(['pending', false], [$open['status'], $open['existingAccount']]);
        $this->assertSame('pending', $this->row($token)['status'], 'opening changes nothing');
        $this->assertNull(\ParentApproval::open(str_repeat('0', 64)));
    }

    public function testBadAndOwnAddressesAreTurnedAway(): void
    {
        $this->assertSame('invalid', $this->ask('not an address'));
        foreach (['kid.name@gmail.com' => 'KidName+mum@googlemail.com', 'kid@school.example' => 'Kid+x@school.example'] as $own => $same) {
            $child = $this->child(['email' => $own]);
            $this->assertSame('same_address', $this->ask($same, userID: (int) $child['userID']), $same);
            $this->assertSame('same_address',
                \ParentApproval::ask($same, 'b1', '192.0.2.1', null, self::UNTIL, self::UNTIL, $own));
        }
        $this->assertFalse(\ParentApproval::sameAddress('kid.name@school.example', 'kidname@school.example'));
        $this->assertSame([], $this->mail());
        setTestSetting('compliance.age_gate.enabled', '0');
        $this->assertSame('unavailable', $this->ask());
    }

    public function testEveryAddressGetsTheSameAnswer(): void
    {
        // Blocked: ask, then "never again"
        $this->ask('blocked@family.example');
        $token = $this->lastLink();
        $this->assertSame('ok', \ParentApproval::block($token));
        $this->assertNull(\ParentApproval::open($token), 'a waiting request is dropped');
        $this->db->query('DELETE FROM tblEmailQueue');
        $this->createTestUser(['email' => 'known@family.example']);

        foreach (['unknown@family.example', 'known@family.example', 'Blocked+2@family.example'] as $i => $address) {
            $this->assertSame('sent', $this->ask($address, "x{$i}"), $address);
        }
        $this->assertSame(['unknown@family.example', 'known@family.example'], array_column($this->mail(), 'recipientEmail'));
    }

    public function testThreeEmailsToAnAddressInSevenDays(): void
    {
        foreach (range(1, 4) as $i) {
            // Tags and capitals are the same mailbox
            $this->assertSame('sent', $this->ask("Parent+{$i}@family.example", "b{$i}"));
        }
        $this->assertCount(3, $this->mail());
        $this->db->query("UPDATE tblRateLimits SET windowStart = windowStart - INTERVAL 8 DAY");
        $this->ask(browser: 'b9');
        $this->assertCount(4, $this->mail());
    }

    public function testThreeRequestsPerBrowserAndTwentyPerNetworkADay(): void
    {
        foreach (range(1, 3) as $i) {
            $this->assertSame('sent', $this->ask("p{$i}@family.example"));
        }
        $this->assertSame('too_many', $this->ask('p4@family.example'));
        // Lost links are counted apart: three a browser, twenty a network
        foreach (range(1, 3) as $i) {
            $this->assertSame('sent', \ParentApproval::lostLink('p4@family.example', 'b1', '192.0.2.1'));
        }
        $this->assertSame('too_many', \ParentApproval::lostLink('p4@family.example', 'b1', '192.0.2.1'));
        foreach (range(2, 18) as $i) {
            $this->assertSame('sent', \ParentApproval::lostLink('p4@family.example', "l{$i}", '192.0.2.1'), (string) $i);
        }
        $this->assertSame('too_many', \ParentApproval::lostLink('p4@family.example', 'l99', '192.0.2.1'));
        foreach (range(4, 20) as $i) {
            $this->assertSame('sent', $this->ask("p{$i}@family.example", "c{$i}"), (string) $i);
        }
        $this->assertSame('too_many', $this->ask('p21@family.example', 'c21'));
        $this->assertSame('sent', $this->ask('p21@family.example', 'c21', '192.0.2.2'));
        $this->db->query("UPDATE tblRateLimits SET windowStart = windowStart - INTERVAL 2 DAY");
        $this->assertSame('sent', $this->ask('p22@family.example'));
    }

    public function testTheSiteWideDailyCapAlertsAnAdministratorOnce(): void
    {
        setTestSetting('compliance.age_gate.parent_daily_cap', 2);
        $this->createTestUser(['email' => 'boss@site.example', 'isSuperAdmin' => 1, 'ageStatus' => 'adult']);
        $this->ask('p1@family.example', 'a');
        $this->ask('p2@family.example', 'b');
        $this->assertSame('unavailable', $this->ask('p3@family.example', 'c'));
        $this->assertSame('unavailable', $this->ask('p4@family.example', 'd'));
        $this->assertSame(['p1@family.example', 'p2@family.example', 'boss@site.example'],
            array_column($this->mail(), 'recipientEmail'));
    }

    // ------------------------------------------------------------- answering

    public function testAnAccountThatExistsIsOpenedByTheApproval(): void
    {
        $child = $this->child();
        $this->assertSame('sent', $this->ask(userID: (int) $child['userID']));
        $first = $this->lastLink();
        $this->assertSame('sent', $this->ask('other@family.example', userID: (int) $child['userID']));
        $second = $this->lastLink();
        $this->assertTrue(\ParentApproval::open($first)['existingAccount']);

        $this->assertSame('ok', \ParentApproval::approve($first));
        $this->assertSame('child', $this->account($child)['ageStatus']);
        $this->assertSame('used', $this->row($first)['status']);
        $this->assertSame('cancelled', $this->row($second)['status'], 'the other request is cancelled');
        $mail = $this->mail();
        $this->assertStringContainsString($first, end($mail)['bodyText']);
        $this->assertSame('gone', \ParentApproval::approve($first), 'once only');
        $this->assertSame('gone', \ParentApproval::approve($second), 'the other request is answered');
        $this->assertSame('gone', \ParentApproval::newCode($first));
        // Only an account that is waiting can ask
        $this->assertSame('unavailable', $this->ask(userID: (int) $child['userID']));
    }

    public function testDecliningAndExpiry(): void
    {
        $this->ask();
        $token = $this->lastLink();
        $this->assertSame('ok', \ParentApproval::decline($token));
        $this->assertSame('gone', \ParentApproval::approve($token));
        $this->assertSame('gone', \ParentApproval::decline($token));

        $this->ask(browser: 'b2');
        $token = $this->lastLink();
        $this->db->query("UPDATE tblParentApprovals SET expiresAt = NOW() - INTERVAL 1 MINUTE WHERE status = 'pending'");
        $this->assertNull(\ParentApproval::open($token));
        $this->assertSame('gone', \ParentApproval::approve($token));
        $this->assertSame('gone', \ParentApproval::decline($token), 'too late to say no');
    }

    public function testSixWorkingApprovalsPerParent(): void
    {
        foreach (range(1, 6) as $i) {
            $this->approved(browser: "b{$i}");
        }
        $this->db->query('DELETE FROM tblRateLimits');
        $this->ask(browser: 'b7');
        $token = $this->lastLink();
        $this->assertSame('limit', \ParentApproval::approve($token));
        // A code nobody used stops counting when it lapses
        $this->db->query("UPDATE tblParentApprovals SET codeExpiresAt = NOW() - INTERVAL 1 MINUTE
            WHERE status = 'approved' LIMIT 1");
        $this->assertSame('ok', \ParentApproval::approve($token));
    }

    // ------------------------------------------------------------- the code

    public function testTheCodeWorksOnceAndTiesToOneAccount(): void
    {
        [$token, $code] = $this->approved();
        $row = $this->row($token);
        $this->assertStringNotContainsString($code, json_encode($row));
        $this->assertNotSame(hash('sha256', $code), $row['codeHash'], 'the hash of a short code is keyed');

        $got = \ParentApproval::redeem(' ' . strtolower(substr($code, 0, 5)) . '-' . substr($code, 5), 'kid', '192.0.2.9');
        $this->assertSame(['ok', self::UNTIL], [$got['result'], $got['childUntil']]);
        $this->assertSame(['result' => 'wrong'], \ParentApproval::redeem($code, 'kid2', '192.0.2.10'));

        $own = $this->createTestUser(['email' => 'Parent+kid@family.example', 'ageStatus' => null]);
        $this->assertSame('same_address', \ParentApproval::use($got['ticket'], (int) $own['userID']));
        $child = $this->createTestUser(['ageStatus' => null]);
        $this->assertSame('ok', \ParentApproval::use($got['ticket'], (int) $child['userID']));
        $account = $this->account($child);
        $this->assertSame(['child', self::UNTIL, self::UNTIL],
            [$account['ageStatus'], $account['childUntil'], $account['parentUntil']]);
        $second = $this->createTestUser(['ageStatus' => null]);
        $this->assertSame('gone', \ParentApproval::use($got['ticket'], (int) $second['userID']));
        $this->assertNull($this->account($second)['ageStatus']);
    }

    public function testANewCodeReplacesTheOldAndACodeLapses(): void
    {
        [$token, $first] = $this->approved();
        $this->assertSame('ok', \ParentApproval::newCode($token));
        $second = $this->lastCode();
        $this->assertNotSame($first, $second);
        $this->assertSame('wrong', \ParentApproval::redeem($first, 'kid', '192.0.2.9')['result']);
        $this->db->query("UPDATE tblParentApprovals SET codeExpiresAt = NOW() - INTERVAL 1 MINUTE");
        $this->assertSame('wrong', \ParentApproval::redeem($second, 'kid', '192.0.2.9')['result']);
    }

    public function testANewCodeCancelsAnEarlierTicket(): void
    {
        [$token, $code] = $this->approved();
        $old = \ParentApproval::redeem($code, 'kid', '192.0.2.9')['ticket'];
        \ParentApproval::newCode($token);
        $new = \ParentApproval::redeem($this->lastCode(), 'kid2', '192.0.2.10')['ticket'];
        $one = $this->createTestUser(['ageStatus' => null]);
        $this->assertSame('gone', \ParentApproval::use($old, (int) $one['userID']));
        $this->assertSame('ok', \ParentApproval::use($new, (int) $one['userID']));
    }

    public function testTenCodeTriesAnHour(): void
    {
        [, $code] = $this->approved();
        foreach (range(1, 10) as $i) {
            $this->assertSame('wrong', \ParentApproval::redeem('WRONGCODE2', 'kid', "192.0.2.{$i}")['result']);
        }
        $this->assertSame('too_many', \ParentApproval::redeem($code, 'kid', '192.0.2.99')['result'], 'by browser');
        foreach (range(1, 10) as $i) {
            \ParentApproval::redeem('WRONGCODE2', "other{$i}", '198.51.100.1');
        }
        $this->assertSame('too_many', \ParentApproval::redeem($code, 'fresh', '198.51.100.1')['result'], 'by network');
        $this->db->query("UPDATE tblRateLimits SET windowStart = windowStart - INTERVAL 2 HOUR");
        $this->assertSame('ok', \ParentApproval::redeem($code, 'kid', '192.0.2.99')['result']);
    }

    // ------------------------------------------------------------- afterwards

    public function testWithdrawingStopsTheAccountAndUndoRestoresIt(): void
    {
        $child = $this->child();
        $this->ask(userID: (int) $child['userID']);
        $token = $this->lastLink();
        \ParentApproval::approve($token);
        $this->db->query("INSERT INTO tblUserSessions (sessionToken, userID, ipAddress, isActive, expiresAt)
            VALUES ('parent-test', {$child['userID']}, '192.0.2.1', TRUE, NOW() + INTERVAL 1 DAY)");

        $this->assertSame('ok', \ParentApproval::withdraw($token));
        $this->assertSame('withdrawn', $this->account($child)['ageStatus']);
        $this->assertSame(0, $this->tally("SELECT COUNT(*) FROM tblUserSessions WHERE isActive = TRUE"));
        $this->assertSame('gone', \ParentApproval::withdraw($token));
        $this->assertTrue(\ParentApproval::open($token)['canUndo']);

        $this->assertSame('ok', \ParentApproval::undo($token));
        $this->assertSame('child', $this->account($child)['ageStatus']);
        $this->assertSame('used', $this->row($token)['status']);
        $this->assertSame('gone', \ParentApproval::undo($token));

        \ParentApproval::withdraw($token);
        $this->db->query("UPDATE tblParentApprovals SET withdrawnAt = NOW() - INTERVAL 15 DAY");
        $this->assertFalse(\ParentApproval::open($token)['canUndo']);
        $this->assertSame('gone', \ParentApproval::undo($token));
        $this->assertSame('withdrawn', $this->account($child)['ageStatus']);
        // No parent action is written to the activity log
        $this->assertSame(0, $this->tally('SELECT COUNT(*) FROM tblActivityLog'));
    }

    public function testNothingToWithdrawOnceOldEnough(): void
    {
        [$token] = $this->approved();
        $this->db->query("UPDATE tblParentApprovals SET parentUntil = '2000-12-31'");
        $this->assertSame('not_needed', \ParentApproval::withdraw($token));
    }

    public function testAWithdrawnCodeIsDead(): void
    {
        [$token, $code] = $this->approved();
        $this->assertSame('ok', \ParentApproval::withdraw($token));
        $this->assertSame('wrong', \ParentApproval::redeem($code, 'kid', '192.0.2.9')['result']);
    }

    public function testLostLinkSendsNewLinksAndTheSameAnswerToAnybody(): void
    {
        [$token] = $this->approved('Parent+one@family.example');
        $this->db->query('DELETE FROM tblEmailQueue');
        $this->assertSame('sent', \ParentApproval::lostLink('nobody@family.example', 'l1', '192.0.2.3'));
        $this->assertSame([], $this->mail());

        $this->db->query('DELETE FROM tblRateLimits');
        $this->assertSame('sent', \ParentApproval::lostLink('parent+typed@family.example', 'l2', '192.0.2.3'));
        // To the address given when asking, not the spelling typed now
        $this->assertSame(['Parent+one@family.example'], array_column($this->mail(), 'recipientEmail'));
        $new = $this->lastLink();
        $this->assertNotSame($token, $new);
        $this->assertNull(\ParentApproval::open($token));
        $this->assertSame('approved', \ParentApproval::open($new)['status']);
        // Three lost-link e-mails to an address in seven days
        \ParentApproval::lostLink(self::PARENT, 'l3', '192.0.2.3');
        \ParentApproval::lostLink(self::PARENT, 'l4', '192.0.2.3');
        \ParentApproval::lostLink(self::PARENT, 'l5', '192.0.2.3');
        $this->assertCount(3, $this->mail());
    }

    private function waiting(int $days = 30): array
    {
        $child = $this->child();
        \AgeGate::scheduleWaitingDeletion((int) $child['userID']);

        return $child;
    }

    public function testUsingACodeTellsTheParentAndEndsTheWaitingDeletion(): void
    {
        [$token, $code] = $this->approved();
        $ticket = \ParentApproval::redeem($code, 'kid', '192.0.2.9')['ticket'];
        $user = $this->waiting();
        $this->assertNotNull($this->account($user)['deletionScheduledFor']);
        $this->db->query('DELETE FROM tblEmailQueue');
        $this->assertSame('ok', \ParentApproval::use($ticket, (int) $user['userID']));
        $this->assertNull($this->account($user)['deletionScheduledFor']);
        $this->assertCount(1, $this->mail());
        $this->assertNull(\ParentApproval::open($token), 'the old link is replaced');
        $this->assertSame('used', \ParentApproval::open($this->lastLink())['status']);
    }

    public function testACodeNeverBringsTheChildsDatesForward(): void
    {
        [, $code] = $this->approved();
        $ticket = \ParentApproval::redeem($code, 'kid', '192.0.2.9')['ticket'];
        $user = $this->createTestUser(['ageStatus' => 'waiting_parent', 'childUntil' => '2090-12-31']);
        $this->assertSame('ok', \ParentApproval::use($ticket, (int) $user['userID']));
        $this->assertSame('2090-12-31', $this->account($user)['childUntil']);
    }

    public function testApprovalLeavesAPersonsOwnDeletionRequestAlone(): void
    {
        $child = $this->waiting();
        $id = (int) $child['userID'];
        $this->assertTrue(\AccountManager::requestAccountDeletion($id, 'password123', 'mine')['success']);
        $this->assertSame('mine', $this->account($child)['deletionReason']);
        $this->ask(userID: $id);
        $this->assertSame('ok', \ParentApproval::approve($this->lastLink()));
        $this->assertSame('mine', $this->account($child)['deletionReason']);
    }

    public function testCancellingTheirOwnRequestPutsTheWaitingDateBack(): void
    {
        $child = $this->waiting();
        $id = (int) $child['userID'];
        \AccountManager::requestAccountDeletion($id, 'password123', 'age_rule');
        $this->assertNotSame('age_rule', $this->account($child)['deletionReason'], 'their words are not the rule');
        $this->assertTrue(\AccountManager::cancelAccountDeletion($id)['success']);
        $this->assertSame('age_rule', $this->account($child)['deletionReason']);
    }

    /** The child who uses the code is younger than the one it was asked for */
    public function testTheParentCanWithdrawForAsLongAsTheAccountNeedsApproval(): void
    {
        // Asked for a child who needs nobody any more, used by one who does
        \ParentApproval::ask(self::PARENT, 'b1', '192.0.2.1', null, '2020-12-31', '2020-12-31');
        $token = $this->lastLink();
        $this->assertSame('ok', \ParentApproval::approve($token));
        $ticket = \ParentApproval::redeem($this->lastCode(), 'kid', '192.0.2.9')['ticket'];
        $user = $this->child();
        $this->assertSame('ok', \ParentApproval::use($ticket, (int) $user['userID']));

        $link = $this->lastLink();
        $this->assertSame([self::UNTIL, self::UNTIL], [$this->row($link)['childUntil'], $this->row($link)['parentUntil']]);
        $this->assertSame('ok', \ParentApproval::withdraw($link));
        $this->assertSame('withdrawn', $this->account($user)['ageStatus']);
    }

    public function testTheLaterParentDateIsKept(): void
    {
        [, $code] = $this->approved();
        $ticket = \ParentApproval::redeem($code, 'kid', '192.0.2.9')['ticket'];
        $user = $this->createTestUser(['ageStatus' => 'waiting_parent', 'childUntil' => '2090-12-31',
            'parentUntil' => '2090-12-31']);
        $this->assertSame('ok', \ParentApproval::use($ticket, (int) $user['userID']));
        $this->assertSame('2090-12-31', $this->account($user)['parentUntil']);
        $this->assertSame('2090-12-31', $this->row($this->lastLink())['parentUntil']);
    }

    /** What keeps an account closed if the process stops before the approval is tied to it */
    public function testAnAccountMadeWithACodeStartsWaitingWithADeletionDate(): void
    {
        \AgeGate::grantWithApproval('not a ticket', self::UNTIL, self::UNTIL);
        $this->assertSame('waiting_parent', \AgeGate::forNewAccount()['ageStatus']);

        $user = $this->createTestUser(['ageStatus' => 'waiting_parent', 'childUntil' => self::UNTIL]);
        $this->assertFalse(\AgeGate::accountCreated((int) $user['userID']));
        $row = $this->account($user);
        $this->assertSame(['waiting_parent', self::UNTIL, 'age_rule'],
            [$row['ageStatus'], $row['parentUntil'], $row['deletionReason']]);
        $this->assertNotNull($row['deletionScheduledFor']);
        $this->assertSame($row['deletionScheduledFor'], $row['ageDeadline']);
    }

    public function testAskingToDeleteAndCancellingDoesNotPushTheWaitingDateBack(): void
    {
        $child = $this->waiting();
        $id = (int) $child['userID'];
        $this->db->query("UPDATE tblUsers SET ageDeadline = DATE_ADD(NOW(), INTERVAL 3 DAY),
            deletionScheduledFor = ageDeadline WHERE userID = {$id}");
        $deadline = $this->account($child)['ageDeadline'];
        $date = date('j F Y', strtotime($deadline));

        foreach (range(1, 2) as $i) {
            $asked = \AccountManager::requestAccountDeletion($id, 'password123', 'mine');
            $this->assertStringContainsString($date, $asked['message']);
            $this->assertStringNotContainsString('30 days', $asked['message']);
            $cancelled = \AccountManager::cancelAccountDeletion($id);
            $this->assertStringContainsString($date, $cancelled['message']);
            $this->assertSame($deadline, $this->account($child)['deletionScheduledFor']);
        }
    }

    /** Their own request came first: cancelling starts the waiting date once */
    public function testAWaitingDateIsSetOnceEvenAfterAnEarlierRequest(): void
    {
        $child = $this->child();
        $id = (int) $child['userID'];
        \AccountManager::requestAccountDeletion($id, 'password123', 'mine');
        \AgeGate::scheduleWaitingDeletion($id);
        $this->db->query("UPDATE tblUsers SET ageDeadline = DATE_ADD(NOW(), INTERVAL 3 DAY) WHERE userID = {$id}");
        $deadline = $this->account($child)['ageDeadline'];
        \AccountManager::cancelAccountDeletion($id);
        $this->assertSame($deadline, $this->account($child)['deletionScheduledFor']);
    }

    /** The database compares without regard to capitals; the reason must not */
    public function testAReasonThatOnlyLooksLikeTheRulesIsThePersonsOwn(): void
    {
        $child = $this->waiting();
        $id = (int) $child['userID'];
        \AccountManager::requestAccountDeletion($id, 'password123', 'AGE_RULE');
        $this->ask(userID: $id);
        $this->assertSame('ok', \ParentApproval::approve($this->lastLink()));
        $row = $this->account($child);
        $this->assertSame(['AGE_RULE', null], [$row['deletionReason'], $row['ageDeadline']]);
        $this->assertNotNull($row['deletionScheduledFor'], 'their own request stays');
        $this->assertTrue(\AccountManager::cancelAccountDeletion($id)['success']);
    }

    public function testNewCodesAndUndosAreLimitedADay(): void
    {
        [$token] = $this->approved();
        foreach (range(1, 3) as $i) {
            $this->assertSame('ok', \ParentApproval::newCode($token));
        }
        $this->assertSame('too_many', \ParentApproval::newCode($token));
        foreach (range(1, 3) as $i) {
            \ParentApproval::withdraw($token);
            $this->assertSame('ok', \ParentApproval::undo($token));
        }
        \ParentApproval::withdraw($token);
        $this->assertSame('too_many', \ParentApproval::undo($token));
    }

    public function testAnIpv6NetworkIsCountedAsOne(): void
    {
        foreach (range(1, 20) as $i) {
            $this->ask("p{$i}@family.example", "b{$i}", "2001:db8:1:2::{$i}");
        }
        $this->assertSame('too_many', $this->ask('q@family.example', 'b99', '2001:db8:1:2:ffff::1'));
        $this->assertSame('sent', $this->ask('q@family.example', 'b99', '2001:db8:1:3::1'));
    }

    public function testRequestsCannotStopAParentGettingTheirLinks(): void
    {
        [$token] = $this->approved();
        // A child uses up the address's requests, and strangers the day's
        foreach (range(1, 3) as $i) {
            $this->ask(self::PARENT, "c{$i}");
        }
        setTestSetting('compliance.age_gate.parent_daily_cap', 4);
        $this->assertSame('unavailable', $this->ask('x@family.example', 'c9'));
        $this->db->query('DELETE FROM tblEmailQueue');
        $this->assertSame('sent', \ParentApproval::lostLink(self::PARENT, 'p', '192.0.2.1'));
        $this->assertCount(1, $this->mail());
        $this->assertNull(\ParentApproval::open($token));
    }

    public function testLostLinkStillWorksAfterNeverAgain(): void
    {
        [$token] = $this->approved();
        \ParentApproval::block($token);
        $this->db->query('DELETE FROM tblEmailQueue');
        $this->assertSame('sent', \ParentApproval::lostLink(self::PARENT, 'p', '192.0.2.3'));
        $new = $this->lastLink();
        $this->assertSame('ok', \ParentApproval::withdraw($new));
    }

    public function testOldLinksStayWhenTheNewOnesCannotBeQueued(): void
    {
        [$token] = $this->approved();
        $this->db->query("DELETE FROM tblEmailTemplates WHERE templateKey = 'parent_approval_lost_link'");
        $this->assertSame('unavailable', \ParentApproval::lostLink(self::PARENT, 'p', '192.0.2.3'));
        $this->assertNotNull(\ParentApproval::open($token));
    }

    public function testQuotedAddressesAreNotAccepted(): void
    {
        foreach (['"mum"@family.example', '"\\mum"@family.example', '"m\\um"@family.example',
            'mum@[192.0.2.1]'] as $address) {
            $this->assertSame('invalid', $this->ask($address), $address);
            $this->assertSame('invalid', \ParentApproval::lostLink($address, 'b1', '192.0.2.1'), $address);
        }
        $this->assertSame([], $this->mail());
    }

    public function testOnlyAnAccountStillWithoutAnAnswerCanUseACode(): void
    {
        [, $code] = $this->approved();
        $ticket = \ParentApproval::redeem($code, 'kid', '192.0.2.9')['ticket'];
        foreach (['adult', 'refused', 'withdrawn'] as $status) {
            $user = $this->createTestUser(['ageStatus' => $status]);
            $this->assertSame('gone', \ParentApproval::use($ticket, (int) $user['userID']), $status);
            $this->assertSame($status, $this->account($user)['ageStatus']);
        }
        // Nor one a parent has already answered for, whatever its state says
        foreach (['used', 'withdrawn'] as $state) {
            $user = $this->child();
            $this->db->query("INSERT INTO tblParentApprovals (status, userID, parentEmail, parentEmailHash,
                linkHash, expiresAt) VALUES ('{$state}', {$user['userID']}, 'x', 'x', '{$state}', NOW())");
            $this->assertSame('gone', \ParentApproval::use($ticket, (int) $user['userID']), $state);
        }
        $this->assertSame('ok', \ParentApproval::use($ticket, (int) $this->child()['userID']));
    }

    public function testACodeThatLapsedCannotBeUsed(): void
    {
        [, $code] = $this->approved();
        $ticket = \ParentApproval::redeem($code, 'kid', '192.0.2.9')['ticket'];
        $this->db->query("UPDATE tblParentApprovals SET codeExpiresAt = NOW() - INTERVAL 1 MINUTE");
        $user = $this->createTestUser(['ageStatus' => null]);
        $this->assertSame('gone', \ParentApproval::use($ticket, (int) $user['userID']));
    }

    public function testApprovingChecksTheAccountsAddressAgain(): void
    {
        $child = $this->child();
        $this->ask(userID: (int) $child['userID']);
        $token = $this->lastLink();
        $this->db->query("UPDATE tblUsers SET email = '" . self::PARENT . "' WHERE userID = {$child['userID']}");
        $this->assertSame('same_address', \ParentApproval::approve($token));
        $this->assertSame('waiting_parent', $this->account($child)['ageStatus']);
    }

    public function testUndoCannotPassSixApprovals(): void
    {
        [$token] = $this->approved();
        \ParentApproval::withdraw($token);
        foreach (range(2, 7) as $i) {
            $this->approved(browser: "b{$i}");
        }
        $this->assertSame('limit', \ParentApproval::undo($token));
    }

    public function testNoEmailCarriesAChildsDetails(): void
    {
        $child = $this->child(['displayName' => 'Zebedee Quill', 'firstName' => 'Zebedee', 'username' => 'zebedee_q',
            'email' => 'zebedee@school.example']);
        $this->ask(userID: (int) $child['userID']);
        $token = $this->lastLink();
        \ParentApproval::approve($token);
        \ParentApproval::withdraw($token);
        \ParentApproval::undo($token);
        \ParentApproval::lostLink(self::PARENT, 'l', '192.0.2.3');
        [$token] = $this->approved('second@family.example');
        $this->assertGreaterThanOrEqual(6, count($this->mail()));
        foreach ($this->mail() as $mail) {
            $all = $mail['subject'] . $mail['bodyText'] . $mail['bodyHTML'];
            $this->assertStringNotContainsStringIgnoringCase('zebedee', $all);
            $this->assertStringNotContainsString('{{', $all);
        }
    }

    // ------------------------------------------------------------- two at once

    public function testTwoApprovalsAtOnceGiveOneCode(): void
    {
        $this->ask();
        $token = $this->lastLink();
        $this->db->query('DELETE FROM tblEmailQueue');
        $answers = $this->atOnce([['approve', [$token]], ['approve', [$token]]]);
        sort($answers);
        $this->assertSame(['gone', 'ok'], $answers);
        $this->assertCount(1, $this->mail());
    }

    public function testOneCodeAtOnceWorksForOne(): void
    {
        [, $code] = $this->approved();
        $answers = array_column($this->atOnce([
            ['redeem', [$code, 'one', '192.0.2.1']], ['redeem', [$code, 'two', '192.0.2.2']],
        ]), 'result');
        sort($answers);
        $this->assertSame(['ok', 'wrong'], $answers);
    }

    public function testOneApprovalAtOnceTiesToOneAccount(): void
    {
        [, $code] = $this->approved();
        $ticket = \ParentApproval::redeem($code, 'kid', '192.0.2.9')['ticket'];
        $one = $this->createTestUser(['ageStatus' => null]);
        $two = $this->createTestUser(['ageStatus' => null]);
        $answers = $this->atOnce([['use', [$ticket, (int) $one['userID']]], ['use', [$ticket, (int) $two['userID']]]]);
        sort($answers);
        $this->assertSame(['gone', 'ok'], $answers);
        $this->assertSame(1, $this->tally("SELECT COUNT(*) FROM tblUsers WHERE ageStatus = 'child'"));
    }

    public function testRequestsAtOnceCannotPassALimit(): void
    {
        $this->ask('p1@family.example');
        $this->ask('p2@family.example');
        // The workers read the settings from the database
        $switch = "UPDATE tblSettings SET settingValue = '%d' WHERE settingKey = 'compliance.age_gate.enabled'";
        $this->db->query(sprintf($switch, 1));
        $answers = $this->atOnce([
            ['ask', ['p3@family.example', 'b1', '192.0.2.1', null, self::UNTIL, self::UNTIL]],
            ['ask', ['p4@family.example', 'b1', '192.0.2.1', null, self::UNTIL, self::UNTIL]],
        ]);
        $this->db->query(sprintf($switch, 0));
        sort($answers);
        $this->assertSame(['sent', 'too_many'], $answers);
    }
}
