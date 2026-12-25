<?php
/**
 * 🧪 #192: the real cron sender, run as its own process against a local mail
 * stand-in.
 *
 * Each test uses a scratch database: every table copied from the test
 * database, with tblEmailQueue built from the install script itself (or from an
 * old one). Needs a database user that may create databases, and `openssl`.
 *
 * @package SIGNula\Tests\Integration\Email
 */

namespace SIGNula\Tests\Integration\Email;

use SIGNula\Tests\DatabaseTestCase;

require_once PROJECT_ROOT . '/web/_backend/SqlScript.php';
requireSource('_config/database.php');
requireSource('private_html/security/SecurityUtils.php');
requireSource('private_html/utils/ErrorLogger.php');
requireSource('private_html/utils/ActivityLogger.php');
requireSource('private_html/email/EmailService.php');
requireSource('private_html/email/EmailQueueProcessor.php');

class EmailQueueSenderTest extends DatabaseTestCase
{
    protected bool $useTransactions = false;

    private const INSTALL = '/_database/signula_complete_install_v2.5.0.sql';
    private const OLD_ADDON = '/_database/archive/signula_email_system_addon_v2.1.0.sql';
    private const OLDEST = '/_database/archive/001_initial_schema.sql';
    /** The columns migration 069 adds: an install before #192 lacks them */
    private const ADDED = ['attemptCount', 'lastError', 'provider', 'providerMessageID', 'trackingEnabled',
        'trackingToken', 'openedAt', 'openCount', 'clickCount', 'metadata'];

    private string $original = '';
    private string $scratch = '';
    private string $work = '';
    /** @var resource|null */
    private $mail = null;
    /** @var resource|null */
    private $silent = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->original = $this->db->query('SELECT DATABASE()')->fetch_row()[0];
        $name = $this->original . '_mail_' . bin2hex(random_bytes(3));
        try {
            $this->db->query("CREATE DATABASE `{$name}`");
        } catch (\mysqli_sql_exception $e) {
            $this->markTestSkipped('The test database user cannot create databases.');
        }
        $this->scratch = $name;
        $tables = $this->db->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetch_all();
        foreach ($tables as [$table]) {
            $this->db->query("CREATE TABLE `{$name}`.`{$table}` LIKE `{$this->original}`.`{$table}`");
        }
        $this->db->query("INSERT INTO `{$name}`.tblSettings SELECT * FROM `{$this->original}`.tblSettings");
        $this->db->select_db($name);
        \Database::getConnection()->select_db($name);
        $this->create(self::INSTALL, 'tblEmailQueue');
        $this->startMailServer();
    }

    protected function tearDown(): void
    {
        foreach ([$this->mail, $this->silent] as $server) {
            if ($server) {
                proc_terminate($server);
                proc_close($server);
            }
        }
        if ($this->work !== '') {
            array_map('unlink', glob($this->work . '/*'));
            rmdir($this->work);
        }
        if ($this->scratch !== '') {
            \Database::getConnection()->select_db($this->original);
            $this->db->select_db($this->original);
            $this->db->query("DROP DATABASE `{$this->scratch}`");
        }
        parent::tearDown();
    }

    /** Replace a table with the one a SQL file creates */
    private function create(string $file, string $table): void
    {
        foreach (\SqlScript::statements(file_get_contents(PROJECT_ROOT . $file)) as $statement) {
            if (preg_match("/^CREATE TABLE IF NOT EXISTS `{$table}`/", $statement)) {
                $this->db->query('SET foreign_key_checks = 0');
                $this->db->query("DROP TABLE IF EXISTS `{$table}`");
                $this->db->query($statement);
                $this->db->query('SET foreign_key_checks = 1');
                return;
            }
        }
        $this->fail("No {$table} in {$file}");
    }

    private function asBefore192(): void
    {
        $this->db->query('ALTER TABLE tblEmailQueue DROP COLUMN ' . implode(', DROP COLUMN ', self::ADDED));
    }

    private function migrate(): void
    {
        \SqlScript::run($this->db, file_get_contents(PROJECT_ROOT . '/_database/migrations/069_email_queue_columns.sql'));
    }

    private function startMailServer(): void
    {
        $this->work = sys_get_temp_dir() . '/signula_mail_' . bin2hex(random_bytes(4));
        mkdir($this->work);
        exec('openssl req -x509 -newkey rsa:2048 -nodes -days 2 -subj /CN=localhost -addext subjectAltName=DNS:localhost'
            . " -keyout {$this->work}/key.pem -out {$this->work}/cert.pem 2>&1", $out, $code);
        if ($code !== 0) {
            $this->markTestSkipped('openssl is needed for the mail stand-in.');
        }
        file_put_contents("{$this->work}/both.pem",
            file_get_contents("{$this->work}/cert.pem") . file_get_contents("{$this->work}/key.pem"));
        $this->mail = proc_open(
            [PHP_BINARY, TESTS_ROOT . '/Fixtures/smtp_standin.php', "{$this->work}/both.pem",
                "{$this->work}/port", "{$this->work}/delivered"],
            [1 => ['file', "{$this->work}/mail.out", 'w'], 2 => ['file', "{$this->work}/mail.err", 'w']], $pipes
        );
        for ($i = 0; $i < 100 && !is_file("{$this->work}/port"); $i++) {
            usleep(100000);
        }
        $settings = ['host' => 'localhost', 'port' => trim(file_get_contents("{$this->work}/port")),
            'encryption' => 'ssl', 'username' => 'u', 'password' => 'p', 'from_email' => 'noreply@example.org',
            'timeout' => '10'];
        foreach ($settings as $key => $value) {
            $this->db->query("INSERT INTO tblSettings (settingKey, settingValue, settingCategory, isSensitive)
                VALUES ('email.smtp.{$key}', '{$value}', 'email', 0)
                ON DUPLICATE KEY UPDATE settingValue = VALUES(settingValue), isSensitive = 0, settingType = 'string'");
        }
    }

    /** @return array{0:resource, 1:array} */
    private function start(array $extraEnv = []): array
    {
        $env = $extraEnv + getenv();
        $env['ENVIRONMENT'] = 'development';
        $env['DB_NAME'] = $this->scratch;
        $env['DB_PORT'] = getenv('DB_PORT') ?: (ini_get('mysqli.default_port') ?: '3306');
        $env['ENCRYPTION_KEY'] = ENCRYPTION_KEY;
        $process = proc_open(
            [PHP_BINARY, '-d', "openssl.cafile={$this->work}/cert.pem", '-d', 'log_errors=0',
                PROJECT_ROOT . '/web/_scripts/process_email_queue.php'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env
        );

        return [$process, $pipes];
    }

    /** @return array{code:int, out:string, err:string} */
    private function finish(array $running): array
    {
        [$process, $pipes] = $running;
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);

        return ['code' => proc_close($process), 'out' => $out, 'err' => $err];
    }

    private function send(): array
    {
        return $this->finish($this->start());
    }

    /** @return string[] */
    private function delivered(): array
    {
        return is_file("{$this->work}/delivered") ? file("{$this->work}/delivered", FILE_IGNORE_NEW_LINES) : [];
    }

    private function queue(string $name, int $priority = 5): void
    {
        $this->assertTrue(\EmailService::queueEmail("{$name}@example.org", $name, '<p>hi</p>', 'hi',
            null, null, null, null, null, $priority));
    }

    /** A row as any install's queue can hold it, waiting since $days ago */
    private function waiting(string $name, int $days, ?string $scheduled = null): void
    {
        $this->db->query("INSERT INTO tblEmailQueue (recipientEmail, subject, bodyHTML, bodyText, fromEmail,
                status, createdAt, scheduledAt)
            VALUES ('{$name}@example.org', '{$name}', 'hi', 'hi', 'noreply@example.org', 'pending',
                DATE_SUB(UTC_TIMESTAMP(), INTERVAL {$days} DAY), " . ($scheduled ?? 'NULL') . ')');
    }

    private function row(string $name): array
    {
        return $this->db->query("SELECT * FROM tblEmailQueue WHERE recipientEmail = '{$name}@example.org'")->fetch_assoc();
    }

    private function statusOf(string $name): string
    {
        return $this->row($name)['status'];
    }

    public function testFreshInstallSendsOnce(): void
    {
        $this->queue('one');
        $this->migrate(); // nothing to repair, so nothing is dropped
        $first = $this->send();
        $this->assertSame(0, $first['code'], $first['out'] . $first['err']);
        $second = $this->send();
        $this->assertSame(0, $second['code'], $second['out'] . $second['err']);

        $this->assertSame(['one@example.org'], $this->delivered());
        $row = $this->row('one');
        $this->assertSame(['sent', 'smtp'], [$row['status'], $row['provider']]);
    }

    public function testMostUrgentGoesFirst(): void
    {
        $this->queue('later', 9);
        $this->queue('urgent', 1);
        $this->queue('usual', 5);
        $this->send();

        $this->assertSame(['urgent@example.org', 'usual@example.org', 'later@example.org'], $this->delivered());
    }

    public function testUpgradedDatabaseDropsTheWaitingMailOnce(): void
    {
        $this->asBefore192();
        $this->waiting('old', 3);
        $this->waiting('recent', 0);
        $this->waiting('planned', 0, 'DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 DAY)');
        $this->waiting('halfsent', 0);
        $this->waiting('done', 3);
        $this->db->query("UPDATE tblEmailQueue SET status = 'sending' WHERE subject = 'halfsent'");
        $this->db->query("UPDATE tblEmailQueue SET status = 'sent' WHERE subject = 'done'");

        $before = $this->send();
        $this->assertSame(2, $before['code'], $before['out']);
        $this->assertStringContainsString('069_email_queue_columns.sql', $before['err']);
        $this->assertSame([], $this->delivered());

        $this->migrate();
        $this->assertSame(['cancelled', 'cancelled', 'cancelled', 'cancelled', 'sent'], array_map(
            [$this, 'statusOf'], ['old', 'recent', 'planned', 'halfsent', 'done']));

        // Run again: mail queued since is left alone, however long it has waited
        $this->waiting('since', 3);
        $this->queue('new');
        $this->migrate();
        $this->assertSame(['pending', 'pending'], [$this->statusOf('since'), $this->statusOf('new')]);

        $this->assertSame(0, $this->send()['code']);
        $this->send();
        $this->assertSame(['since@example.org', 'new@example.org'], $this->delivered());
    }

    /** The queue and tracking tables of the v2.1.0 add-on, keyed `queueID` */
    public function testOldQueueIdTableIsRepaired(): void
    {
        $this->create(self::OLD_ADDON, 'tblEmailQueue');
        $this->create(self::OLD_ADDON, 'tblEmailTrackingEvents');
        $this->waiting('old', 3);
        $this->waiting('recent', 0);
        $this->db->query("UPDATE tblEmailQueue SET status = 'processing' WHERE subject = 'recent'");

        $before = $this->send();
        $this->assertSame(2, $before['code'], $before['out']);
        $this->assertStringContainsString('emailID', $before['err']);
        $this->assertSame([], $this->delivered());

        $this->migrate();
        $this->migrate();
        $this->assertSame(['cancelled', 'cancelled'], [$this->statusOf('old'), $this->statusOf('recent')]);
        $this->assertArrayHasKey('emailID', $this->row('recent'));
        $this->queue('new');
        $this->migrate();
        $after = $this->send();
        $this->assertSame(0, $after['code'], $after['out'] . $after['err']);
        $this->send();
        $this->assertSame(['new@example.org'], $this->delivered());
    }

    /** Too old to repair: the migration says so and changes nothing */
    public function testOldestTableIsRefused(): void
    {
        $this->create(self::OLDEST, 'tblEmailQueue');
        $before = $this->db->query('SHOW CREATE TABLE tblEmailQueue')->fetch_row()[1];
        try {
            $this->migrate();
            $this->fail('Not refused');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsStringIgnoringCase('STOP_069', $e->getMessage());
        }
        $this->assertSame($before, $this->db->query('SHOW CREATE TABLE tblEmailQueue')->fetch_row()[1]);
        $this->assertSame(2, $this->send()['code']);
    }

    public function testNoQueueTableIsAFailureNotAnEmptyQueue(): void
    {
        $this->db->query('SET foreign_key_checks = 0');
        $this->db->query('DROP TABLE tblEmailQueue');
        $result = $this->send();

        $this->assertSame(2, $result['code'], $result['out']);
        $this->assertStringContainsString('not processed', $result['err']);
    }

    public function testThreeTriesThenFailedAndRetryAsksAgain(): void
    {
        $this->queue('refuse');
        foreach ([[1, 'pending'], [2, 'pending'], [3, 'failed']] as [$attempts, $status]) {
            $result = $this->send();
            $this->assertSame(1, $result['code'], $result['out'] . $result['err']);
            $row = $this->row('refuse');
            $this->assertSame([$attempts, $status], [(int) $row['attemptCount'], $row['status']]);
            $this->assertStringContainsString('550', $row['lastError']);
            $this->db->query('UPDATE tblEmailQueue SET scheduledAt = NULL');
        }
        $this->assertSame(0, $this->send()['code']);
        $this->assertSame(3, (int) $this->row('refuse')['attemptCount']);

        $this->assertSame(['requeued' => 1, 'skipped' => 0], \EmailQueueProcessor::retryFailed(3));
        $this->db->query('UPDATE tblEmailQueue SET scheduledAt = NULL');
        $this->assertSame(1, $this->send()['code']);
        $row = $this->row('refuse');
        $this->assertSame([1, 'pending'], [(int) $row['attemptCount'], $row['status']]);
    }

    private function setting(string $key, string $value): void
    {
        $value = $this->db->real_escape_string($value);
        $this->db->query("INSERT INTO tblSettings (settingKey, settingValue, settingCategory, isSensitive)
            VALUES ('{$key}', '{$value}', 'email', 0)
            ON DUPLICATE KEY UPDATE settingValue = VALUES(settingValue), isSensitive = 0, settingType = 'string'");
    }

    /**
     * Every API provider that can be configured is sent, by proxy, to a server
     * that says nothing. Without a time limit the first request never ends.
     */
    public function testSilentProvidersAreGivenUpOn(): void
    {
        openssl_pkey_export(openssl_pkey_new(['private_key_bits' => 2048]), $key);
        $from = 'noreply@example.org';
        foreach ([
            'microsoft.tenant_id' => 't', 'microsoft.client_id' => 'c', 'microsoft.client_secret' => 's',
            'microsoft.from_email' => $from, 'gmail.from_email' => $from,
            'gmail.service_account_json' => json_encode(['private_key' => $key, 'client_email' => $from]),
            'mailgun.api_key' => 'k', 'mailgun.domain' => 'example.org', 'mailgun.from_email' => $from,
            'ses.access_key' => 'a', 'ses.secret_key' => 's', 'ses.from_email' => $from,
        ] as $name => $value) {
            $this->setting("email.{$name}", $value);
        }
        $this->silent = proc_open(
            [PHP_BINARY, TESTS_ROOT . '/Fixtures/silent_server.php', "{$this->work}/silent.port",
                "{$this->work}/silent.log"],
            [1 => ['file', "{$this->work}/silent.out", 'w'], 2 => ['file', "{$this->work}/silent.err", 'w']], $pipes
        );
        for ($i = 0; $i < 100 && !is_file("{$this->work}/silent.port"); $i++) {
            usleep(100000);
        }
        $this->queue('one');

        $proxy = 'http://127.0.0.1:' . file_get_contents("{$this->work}/silent.port");
        $running = $this->start(['https_proxy' => $proxy, 'HTTPS_PROXY' => $proxy, 'no_proxy' => '',
            'NO_PROXY' => '']);
        // Four requests of at most 30 s each
        for ($i = 0; $i < 1500 && proc_get_status($running[0])['running']; $i++) {
            usleep(100000);
        }
        if (proc_get_status($running[0])['running']) {
            proc_terminate($running[0], 9);
            $this->finish($running);
            $this->fail('The sender was still waiting on a silent provider after 150 s');
        }
        $result = $this->finish($running);

        $this->assertCount(4, file("{$this->work}/silent.log"));
        $this->assertSame(['one@example.org'], $this->delivered(), $result['out'] . $result['err']);
        $this->assertSame('sent', $this->statusOf('one'));
    }

    public function testMailServerThatDribblesIsGivenUpOn(): void
    {
        $this->setting('email.smtp.timeout', '2');
        $this->queue('dribble');
        $running = $this->start();
        for ($i = 0; $i < 200 && proc_get_status($running[0])['running']; $i++) {
            usleep(100000);
        }
        if (proc_get_status($running[0])['running']) {
            proc_terminate($running[0], 9);
            $this->finish($running);
            $this->fail('The sender was still reading a reply after 20 s');
        }
        $this->assertSame(1, $this->finish($running)['code']);
        $this->assertStringContainsString('too long', $this->row('dribble')['lastError']);
    }

    public function testRefusalThatIsNotUtf8IsRecordedAndTheRestStillGo(): void
    {
        $this->queue('refuse-latin1', 1);
        $this->queue('next');
        $result = $this->send();

        $this->assertSame(1, $result['code'], $result['out'] . $result['err']);
        $this->assertSame(['next@example.org'], $this->delivered());
        $row = $this->row('refuse-latin1');
        $this->assertSame([1, 'pending'], [(int) $row['attemptCount'], $row['status']]);
        $this->assertStringContainsString('550 Bo?te pleine', $row['lastError']);
    }

    /** A message whose result cannot be saved is set aside, not left to stop the rest */
    public function testOneBrokenMessageDoesNotEndTheBatch(): void
    {
        $this->db->query("CREATE TRIGGER refuse_text BEFORE UPDATE ON tblEmailQueue FOR EACH ROW
            BEGIN IF NEW.lastError LIKE '%550%' THEN SIGNAL SQLSTATE '45000'; END IF; END");
        $this->queue('refuse', 1);
        $this->queue('next');
        $result = $this->send();

        $this->assertSame(1, $result['code'], $result['out'] . $result['err']);
        $this->assertSame(['next@example.org'], $this->delivered());
        $row = $this->row('refuse');
        $this->assertSame([1, 'pending'], [(int) $row['attemptCount'], $row['status']]);
    }

    public function testBusyForALongTimeIsAFailure(): void
    {
        $this->queue('waiting');
        $this->db->query("SELECT GET_LOCK(CONCAT('signula_mail_', MD5(DATABASE())), 0)");

        $this->setting('email.queue.sender_heartbeat', (string) (time() - 60));
        $recent = $this->send();
        $this->assertSame(0, $recent['code'], $recent['out'] . $recent['err']);

        $this->setting('email.queue.sender_heartbeat', (string) (time() - 3600));
        $stuck = $this->send();
        $this->assertSame(2, $stuck['code'], $stuck['out']);
        $this->assertStringContainsString('no progress for 60 minutes', $stuck['err']);
        $this->assertSame([], $this->delivered());
    }

    public function testCancel(): void
    {
        $this->queue('unwanted');
        $id = (int) $this->row('unwanted')['emailID'];

        $this->assertTrue(\EmailQueueProcessor::cancelEmail($id));
        $this->assertFalse(\EmailQueueProcessor::cancelEmail($id));
        $this->send();
        $this->assertSame([], $this->delivered());
    }

    public function testTwoRunsAtOnceSendOnce(): void
    {
        $this->queue('slow');
        $this->queue('second');
        $first = $this->start();
        for ($i = 0; $i < 100 && $this->delivered() === []; $i++) {
            usleep(100000);
        }
        // The first is now waiting on the mail server
        $second = $this->send();
        $first = $this->finish($first);

        $this->assertSame(0, $second['code'], $second['out'] . $second['err']);
        $this->assertStringContainsString('Another sender', $second['out']);
        $this->assertSame(0, $first['code'], $first['out'] . $first['err']);
        $this->assertSame(['slow@example.org', 'second@example.org'], $this->delivered());
    }
}
