<?php
/**
 * 🧪 Secret settings saved in the admin area are stored encrypted, and are
 * read back correctly (including ones an older version stored as plain text).
 *
 * @package SIGNula\Tests\Integration\Pages
 */

namespace SIGNula\Tests\Integration\Pages;

require_once __DIR__ . '/PageTestCase.php';

class SettingsSecretTest extends PageTestCase
{
    private const KEYS = [
        'oauth.google.client_id', 'oauth.google.client_secret',
        'payment.paypal.webhook_id', 'payment.stripe.publishable_key',
        'payment.cron.secret_token',
    ];

    private const NEW_KEY = 'test.settings.secret';

    private array $rowsBefore = [];

    protected function setUp(): void
    {
        parent::setUp();
        $marks = implode(',', array_fill(0, count(self::KEYS), '?'));
        $this->rowsBefore = $this->sql(
            "SELECT settingKey, settingValue, updatedBy FROM tblSettings WHERE settingKey IN ($marks)", self::KEYS);
        $admin = $this->user(['isSuperAdmin' => 1]);
        $this->login($admin['userID']);
    }

    protected function tearDown(): void
    {
        foreach ($this->rowsBefore as $row) {
            $this->sql("UPDATE tblSettings SET settingValue = ?, updatedBy = ? WHERE settingKey = ?",
                [$row['settingValue'], $row['updatedBy'], $row['settingKey']]);
        }
        $this->sql("DELETE FROM tblSettings WHERE settingKey = ?", [self::NEW_KEY]);
        parent::tearDown();
    }

    public function testSavingASecretStoresItEncrypted(): void
    {
        $this->setting('oauth.google.enabled', '1');
        $this->save('oauth.google.client_id', 'test-client-id');
        $this->save('oauth.google.client_secret', 'test-client-secret');

        $this->assertStoredEncrypted('test-client-secret', 'oauth.google.client_secret');

        $reveal = json_decode($this->http('GET', '/admin/api/settings-actions.php?action=reveal_sensitive&settingID='
            . $this->id('oauth.google.client_secret'))['body'], true);
        $this->assertSame('test-client-secret', $reveal['value'] ?? null, json_encode($reveal));

        $response = $this->http('GET', '/oauth/authorize?provider=google&purpose=signin');
        $this->assertStringContainsString('client_id=test-client-id', $response['location']);
    }

    public function testSavingTheMaskBackKeepsTheStoredValue(): void
    {
        $this->save('oauth.google.client_id', 'real-client-id');
        $this->save('payment.stripe.publishable_key', 'pk_test_example_9876');

        $this->save('oauth.google.client_id', '••••••••');
        $this->save('oauth.google.client_id', '••••t-id');
        $result = $this->admin('provider-actions.php', ['action' => 'update_provider',
            'provider' => 'stripe', 'settings' => ['publishable_key' => '••••9876']]);
        $this->assertTrue($result['success'] ?? false, json_encode($result));
        $created = $this->admin('settings-actions.php', ['action' => 'create_setting',
            'key' => self::NEW_KEY, 'value' => '••••••••', 'type' => 'encrypted', 'category' => 'test']);

        $this->assertStoredEncrypted('real-client-id', 'oauth.google.client_id');
        $this->assertStoredEncrypted('pk_test_example_9876', 'payment.stripe.publishable_key');
        $this->assertFalse($created['success'] ?? true, json_encode($created));
        $this->assertNull($this->value("SELECT settingID FROM tblSettings WHERE settingKey = ?", [self::NEW_KEY]));
    }

    public function testTheOAuthPageIsNeverGivenAMaskToSaveBack(): void
    {
        $this->save('oauth.google.client_id', 'real-client-id');

        $page = $this->http('GET', '/admin/settings/oauth.php')['body'];

        $this->assertStringContainsString('</html>', $page);
        preg_match('/const configMap = (\{.*\});/', $page, $m);
        $row = json_decode($m[1] ?? '', true)['google']['client_id'] ?? null;
        $this->assertSame(['value' => '', 'isSensitive' => true, 'hasValue' => true], $row);
    }

    public function testCreatingASecretStoresItEncrypted(): void
    {
        $result = $this->admin('settings-actions.php', [
            'action' => 'create_setting', 'key' => self::NEW_KEY, 'value' => 'a-new-secret',
            'type' => 'encrypted', 'category' => 'test', 'isSensitive' => false,
        ]);
        $this->assertTrue($result['success'] ?? false, json_encode($result));

        $this->assertStoredEncrypted('a-new-secret', self::NEW_KEY);
        $this->assertSame(1, (int) $this->value(
            "SELECT isSensitive FROM tblSettings WHERE settingKey = ?", [self::NEW_KEY]));
    }

    public function testThePaymentProviderPageEncryptsEverySecretItSaves(): void
    {
        foreach ([['paypal', 'webhook_id', 'WH-test-webhook-1234'],
                  ['stripe', 'publishable_key', 'pk_test_example_9876']] as [$provider, $name, $value]) {
            $result = $this->admin('provider-actions.php',
                ['action' => 'update_provider', 'provider' => $provider, 'settings' => [$name => $value]]);
            $this->assertTrue($result['success'] ?? false, json_encode($result));
            $this->assertStoredEncrypted($value, "payment.{$provider}.{$name}");
        }

        $listed = json_decode($this->http('GET', '/admin/api/provider-actions.php?action=get_providers')['body'], true);
        $this->assertSame('pk_test_example_9876', $listed['providers']['stripe']['publishable_key'] ?? null);
        $this->assertSame('••••1234', $listed['providers']['paypal']['webhook_id'] ?? null);
    }

    public function testASecretAnOlderVersionStoredAsPlainTextStillWorks(): void
    {
        // 64 hex characters also happen to be valid base64 of the right length
        $id = str_repeat('0123456789abcdef', 4);
        $this->setting('oauth.google.enabled', '1');
        $this->sql("UPDATE tblSettings SET settingValue = ? WHERE settingKey = 'oauth.google.client_id'", [$id]);
        $this->sql("UPDATE tblSettings SET settingValue = ? WHERE settingKey = 'oauth.google.client_secret'",
            ['GOCSPX-plain_old-secret']);

        $response = $this->http('GET', '/oauth/authorize?provider=google&purpose=signin');

        $this->assertStringContainsString("client_id={$id}", $response['location']);
    }

    public function testAPlainSecretThatLooksEncryptedIsStillRead(): void
    {
        // What `openssl rand -base64 48` gives: it has the shape of our
        // encrypted form. One that fails to decrypt, and one that "decrypts"
        // to random bytes.
        $failing = $this->lookalike(static fn (?string $plain): bool => $plain === null);
        $garbage = $this->lookalike(static fn (?string $plain): bool => $plain !== null);

        foreach ([$failing, $garbage] as $token) {
            $this->sql("UPDATE tblSettings SET settingValue = ? WHERE settingKey = 'payment.cron.secret_token'",
                [$token]);
            $this->assertSame($token, \SecurityUtils::readSetting($token));
            $response = $this->http('GET', '/cron/billing.php?token=' . urlencode($token));
            $this->assertNotContains($response['status'], [401, 403, 503], $response['body']);
        }
    }

    public function testASecretEncryptedWithAnotherKeyIsNeverHandedOut(): void
    {
        $stored = \SecurityUtils::protectSetting('a-secret', str_repeat('k', 32));

        $this->expectException(\RuntimeException::class);
        \SecurityUtils::readSetting($stored);
    }

    public function testAnEncryptedSecretSavedWithoutTheMarkIsStillRead(): void
    {
        $this->assertSame('a-secret', \SecurityUtils::readSetting(\SecurityUtils::encrypt('a-secret')));
    }

    public function testTheBillingJobAcceptsAnEncryptedToken(): void
    {
        $this->save('payment.cron.secret_token', 'cron-token-for-the-test');

        foreach (['billing', 'remittance'] as $job) {
            $right = $this->http('GET', "/cron/{$job}.php?token=cron-token-for-the-test");
            $this->assertNotContains($right['status'], [401, 403, 503], "{$job}: " . $right['body']);
            $wrong = $this->http('GET', "/cron/{$job}.php?token=wrong");
            $this->assertContains($wrong['status'], [401, 403], "{$job}: " . $wrong['body']);
        }
    }

    // ------------------------------------------------------------------ helpers

    /** A repeatable random base64 value whose decryption gives what is asked */
    private function lookalike(callable $wanted): string
    {
        for ($i = 0; $i < 5000; $i++) {
            $value = base64_encode(hash('sha384', "lookalike {$i}", true));
            try {
                $plain = \SecurityUtils::decrypt($value);
            } catch (\RuntimeException $e) {
                $plain = null;
            }
            if ($wanted($plain)) {
                return $value;
            }
        }
        self::fail('No such value found');
    }

    private function id(string $key): int
    {
        return (int) $this->value("SELECT settingID FROM tblSettings WHERE settingKey = ?", [$key]);
    }

    private function save(string $key, string $value): void
    {
        $result = $this->admin('settings-actions.php',
            ['action' => 'update_setting', 'settingID' => $this->id($key), 'value' => $value]);
        $this->assertTrue($result['success'] ?? false, $key . ': ' . json_encode($result));
    }

    private function admin(string $script, array $data): array
    {
        $data['csrf_token'] = $this->http('GET', '/__csrf')['body'];
        $response = $this->http('POST', "/admin/api/{$script}", json_encode($data),
            ['Content-Type: application/json']);
        return json_decode($response['body'], true) ?? ['body' => substr($response['body'], 0, 500)];
    }

    private function assertStoredEncrypted(string $plain, string $key): void
    {
        $stored = (string) $this->value("SELECT settingValue FROM tblSettings WHERE settingKey = ?", [$key]);
        $this->assertNotSame($plain, $stored, "{$key} was stored as plain text");
        $this->assertSame($plain, \SecurityUtils::decrypt($stored), $key);
    }
}
