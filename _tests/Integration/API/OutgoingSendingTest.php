<?php

namespace SIGNula\Tests\Integration\API;

use SIGNula\Tests\DatabaseTestCase;

/**
 * 📤 What actually goes over the wire: the signature, the address connected to,
 * redirects, and two retry runs at once.
 */
class OutgoingSendingTest extends DatabaseTestCase
{
    // The code under test uses its own connection, so rows must be committed
    protected bool $useTransactions = false;

    protected array $truncateTables = ['tblWebhookDeliveries', 'tblWebhookEndpoints', 'tblWebhookDeliveryLog'];

    private string $directory;
    private $server = null;
    private int $port;
    private int $partner;
    private string $wasEnabled;

    protected function setUp(): void
    {
        parent::setUp();
        requireSource('_config/database.php');
        requireSource('private_html/security/SecurityUtils.php');
        requireSource('private_html/utils/ActivityLogger.php');
        requireSource('private_html/utils/ErrorLogger.php');
        requireSource('private_html/auth/LogoutService.php');
        requireSource('private_html/api/WebhookManager.php');

        $this->wasEnabled = $this->enabled();
        $this->enabled('1');
        $this->partner = $this->insertRecord('tblPartners', [
            'partnerName' => 'Send Partner', 'partnerEmail' => 'send-test-' . bin2hex(random_bytes(6)) . '@example.test',
        ]);

        // A receiver that notes what arrives
        $this->directory = sys_get_temp_dir() . '/send_' . bin2hex(random_bytes(6));
        mkdir($this->directory);
        file_put_contents($this->directory . '/router.php', '<?php
            file_put_contents(__DIR__ . "/seen", json_encode(["path" => $_SERVER["REQUEST_URI"],
                "signature" => $_SERVER["HTTP_X_SIGNULA_SIGNATURE"] ?? "", "time" => $_SERVER["HTTP_X_SIGNULA_TIMESTAMP"] ?? "",
                "body" => file_get_contents("php://input")]) . "\n", FILE_APPEND);
            if (is_file(__DIR__ . "/sql")) {
                $db = new mysqli(getenv("DB_HOST"), getenv("DB_USER"), getenv("DB_PASS"), getenv("DB_NAME"), (int) getenv("DB_PORT"));
                $db->query(file_get_contents(__DIR__ . "/sql"));
                unlink(__DIR__ . "/sql");
            }
            if ($_SERVER["REQUEST_URI"] === "/moved") { header("Location: /elsewhere", true, 302); exit; }
            http_response_code(str_starts_with($_SERVER["REQUEST_URI"], "/fail") ? 500 : 200);');
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $this->port = (int) substr(strrchr(stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);
        $this->server = proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:{$this->port}", $this->directory . '/router.php'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes
        );
        for ($i = 0; $i < 100 && !($socket = @fsockopen('127.0.0.1', $this->port)); $i++) {
            usleep(50000);
        }
    }

    protected function tearDown(): void
    {
        if ($this->server) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
        array_map('unlink', glob($this->directory . '/*'));
        rmdir($this->directory);
        $this->enabled($this->wasEnabled);
        $this->truncateTables($this->truncateTables);
        $this->db->query("DELETE FROM tblPartners WHERE partnerEmail LIKE 'send-test-%'");
        parent::tearDown();
    }

    private function enabled(?string $value = null): string
    {
        if ($value !== null) {
            $this->db->query("UPDATE tblSettings SET settingValue = '" . (int) $value . "' WHERE settingKey = 'webhook.enabled'");
        }
        return (string) $this->db->query("SELECT settingValue FROM tblSettings WHERE settingKey = 'webhook.enabled'")->fetch_row()[0];
    }

    private function harness(string ...$arguments): array
    {
        $process = proc_open(
            array_merge([PHP_BINARY, '-d', 'mysqli.default_port=' . ini_get('mysqli.default_port'),
                TESTS_ROOT . '/Fixtures/webhook_send_harness.php'], $arguments),
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        $this->assertSame(0, proc_close($process), $err . $out);
        return (array) json_decode($out, true);
    }

    private function seen(): array
    {
        $file = $this->directory . '/seen';
        return is_file($file) ? array_map(static fn (string $l): array => json_decode($l, true), file($file)) : [];
    }

    private function endpoint(string $path): string
    {
        $made = \WebhookManager::createEndpoint($this->partner, 'https://hooks.partner.invalid/in', ['payment.completed']);
        $this->assertTrue($made['success'], $made['message'] ?? '');
        $url = "http://127.0.0.1:{$this->port}{$path}";
        $this->db->query("UPDATE tblWebhookEndpoints SET url = '{$url}' WHERE endpointID = " . (int) $made['endpointID']);
        return $made['secret'];
    }

    private function makeDue(): void
    {
        $this->db->query('UPDATE tblWebhookDeliveries SET nextRetryAt = NOW() - INTERVAL 1 MINUTE');
    }

    public function testEveryAttemptIsSignedWithTheEndpointsSecret(): void
    {
        $secret = $this->endpoint('/fail');
        $this->harness('dispatch', 'payment.completed', (string) $this->partner);
        $this->makeDue();
        $this->harness('retries');

        $seen = $this->seen();
        $this->assertCount(2, $seen);
        foreach ($seen as $request) {
            $this->assertSame('sha256=' . hash_hmac('sha256', $request['time'] . '.' . $request['body'], $secret), $request['signature']);
        }
    }

    public function testARedirectIsNotFollowed(): void
    {
        $answer = $this->harness('send', "http://127.0.0.1:{$this->port}/moved", '127.0.0.1');
        $this->assertSame(302, $answer['status']);
        $this->assertSame(['/moved'], array_column($this->seen(), 'path'));
    }

    public function testTheConnectionGoesToTheAddressThatWasChecked(): void
    {
        // The name does not resolve by itself, so only the checked address can be used
        $answer = $this->harness('send', "http://pinned.partner.invalid:{$this->port}/here", '127.0.0.1');
        $this->assertSame(200, $answer['status'], (string) $answer['error']);
        $this->assertSame(['/here'], array_column($this->seen(), 'path'));
    }

    public function testANameThatLeadsToAPrivateAddressIsRefused(): void
    {
        foreach (['127.0.0.1', '10.1.2.3', '169.254.169.254', '::1'] as $address) {
            $answer = \LogoutService::send('https://hooks.partner.invalid/in', '{}', [], static fn (): array => [$address], 1);
            $this->assertTrue($answer['refused'], $address);
        }
    }

    public function testARetryAnotherRunHasTakenIsLeftAlone(): void
    {
        $this->endpoint('/fail/a');
        $this->endpoint('/fail/b');
        $this->harness('dispatch', 'payment.completed', (string) $this->partner);
        $this->makeDue();
        $this->db->query('UPDATE tblWebhookDeliveries SET nextRetryAt = nextRetryAt + INTERVAL 30 SECOND ORDER BY deliveryID DESC LIMIT 1');
        unlink($this->directory . '/seen');

        // While the first is being sent, another run takes the second
        $second = (int) $this->db->query('SELECT MAX(deliveryID) FROM tblWebhookDeliveries')->fetch_row()[0];
        file_put_contents($this->directory . '/sql',
            "UPDATE tblWebhookDeliveries SET nextRetryAt = NOW() + INTERVAL 5 MINUTE WHERE deliveryID = {$second}");

        $this->assertSame(1, $this->harness('retries')['processed']);
        $this->assertCount(1, $this->seen());
    }
}
