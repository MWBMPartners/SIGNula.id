<?php

namespace SIGNula\Tests\Integration\API;

use SIGNula\Tests\DatabaseTestCase;

/**
 * 📤 Outgoing webhooks: an event reaches its own partner's address, and only
 * public addresses are ever connected to.
 */
class OutgoingWebhooksTest extends DatabaseTestCase
{
    // The code under test uses its own connection, so rows must be committed
    protected bool $useTransactions = false;

    protected array $truncateTables = [
        'tblWebhookDeliveries', 'tblWebhookEndpoints', 'tblWebhookDeliveryLog', 'tblWebhooks',
    ];

    /** A public-looking name that never resolves, so nothing leaves the machine */
    private const URL = 'https://hooks.partner.invalid/in';

    private int $partner;
    private int $other;
    private string $wasEnabled;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        requireSource('_config/database.php');
        requireSource('private_html/security/SecurityUtils.php');
        requireSource('private_html/utils/ActivityLogger.php');
        requireSource('private_html/utils/ErrorLogger.php');
        requireSource('private_html/auth/LogoutService.php');
        requireSource('private_html/api/WebhookManager.php');
        requireSource('private_html/webhooks/WebhookService.php');
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->wasEnabled = $this->setting();
        $this->setting('1');
        $this->partner = $this->partner();
        $this->other = $this->partner();
    }

    protected function tearDown(): void
    {
        $this->setting($this->wasEnabled);
        $this->truncateTables($this->truncateTables);
        $this->db->query("DELETE FROM tblPartners WHERE partnerEmail LIKE 'hook-test-%'");
        parent::tearDown();
    }

    private function setting(?string $value = null): string
    {
        if ($value !== null) {
            $this->db->query("UPDATE tblSettings SET settingValue = '" . (int) $value . "' WHERE settingKey = 'webhook.enabled'");
        }
        return (string) $this->db->query("SELECT settingValue FROM tblSettings WHERE settingKey = 'webhook.enabled'")->fetch_row()[0];
    }

    private function partner(): int
    {
        return $this->insertRecord('tblPartners', [
            'partnerName' => 'Hook Partner', 'partnerEmail' => 'hook-test-' . bin2hex(random_bytes(6)) . '@example.test',
        ]);
    }

    private function endpoint(int $partnerID, array $events = ['payment.completed'], string $url = self::URL): int
    {
        $made = \WebhookManager::createEndpoint($partnerID, $url, $events);
        $this->assertTrue($made['success'], $made['message'] ?? '');
        return (int) $made['endpointID'];
    }

    private function deliveries(): array
    {
        return $this->db->query('SELECT * FROM tblWebhookDeliveries ORDER BY deliveryID')->fetch_all(MYSQLI_ASSOC);
    }

    public function testAnEventGoesToItsOwnPartnerOnly(): void
    {
        $mine = $this->endpoint($this->partner);
        $this->endpoint($this->other);

        \WebhookManager::dispatch('payment.completed', ['paymentID' => 0, 'partnerID' => $this->partner]);
        $rows = $this->deliveries();
        $this->assertCount(1, $rows);
        $this->assertSame($mine, (int) $rows[0]['endpointID']);
        $this->assertSame('retrying', $rows[0]['status']);
        $this->assertNotEmpty($rows[0]['errorMessage']);

        // An event that belongs to no partner goes to nobody
        \WebhookManager::dispatch('payment.completed', ['userID' => 1]);
        $this->assertCount(1, $this->deliveries());
    }

    public function testATestMessageReachesTheChosenEndpoint(): void
    {
        $this->endpoint($this->partner);
        $chosen = $this->endpoint($this->partner);

        \WebhookManager::dispatch('test.ping', ['endpointID' => $chosen], $this->partner);
        $rows = $this->deliveries();
        $this->assertCount(1, $rows);
        $this->assertSame($chosen, (int) $rows[0]['endpointID']);
    }

    public function testNothingIsSentWhileSwitchedOff(): void
    {
        $this->endpoint($this->partner);
        $this->setting('0');
        \WebhookManager::dispatch('payment.completed', ['partnerID' => $this->partner]);
        $this->assertCount(0, $this->deliveries());
    }

    public function testADueRetryIsAttemptedOnce(): void
    {
        $this->endpoint($this->partner);
        \WebhookManager::dispatch('payment.completed', ['partnerID' => $this->partner]);
        $this->db->query('UPDATE tblWebhookDeliveries SET nextRetryAt = NOW() - INTERVAL 1 MINUTE');

        $this->assertSame(1, \WebhookManager::processRetries()['processed']);
        $this->assertSame(0, \WebhookManager::processRetries()['processed']);
        $row = $this->deliveries()[0];
        $this->assertSame(2, (int) $row['attemptNumber']);
        $this->assertSame('retrying', $row['status']);
    }

    public function testAddressesThatAreNotPublicAreRefusedOnSaving(): void
    {
        $mine = $this->endpoint($this->partner);
        foreach (['https://127.0.0.1/', 'https://10.1.2.3/', 'https://169.254.169.254/x', 'https://[::1]/',
            'https://localhost/', 'https://2130706433/', 'http://example.com/'] as $url) {
            $this->assertFalse(\WebhookManager::createEndpoint($this->partner, $url, ['payment.completed'])['success'], $url);
            $this->assertFalse(\WebhookManager::updateEndpoint($mine, $this->partner, ['url' => $url])['success'], $url);
            $this->assertFalse(\WebhookService::register(['partnerID' => $this->partner, 'userID' => null, 'name' => 'x',
                'url' => $url, 'events' => ['webhook.test']])['success'], $url);
        }
    }

    public function testAStoredInternalAddressIsNotConnectedTo(): void
    {
        $listener = stream_socket_server('tcp://127.0.0.1:0');
        $url = 'https://' . stream_socket_get_name($listener, false) . '/';

        $mine = $this->endpoint($this->partner);
        $this->db->query("UPDATE tblWebhookEndpoints SET url = '{$url}' WHERE endpointID = {$mine}");
        \WebhookManager::dispatch('payment.completed', ['partnerID' => $this->partner]);
        $this->assertFalse(@stream_socket_accept($listener, 0), 'partner webhook');

        $id = $this->insertRecord('tblWebhooks', [
            'partnerID' => $this->partner, 'name' => 'x', 'url' => $url,
            'secret' => \SecurityUtils::encrypt('s'), 'events' => '["webhook.test"]', 'timeoutSeconds' => 1,
        ]);
        \WebhookService::sendTest($id);
        $this->assertFalse(@stream_socket_accept($listener, 0), 'admin webhook');
        fclose($listener);
    }
}
