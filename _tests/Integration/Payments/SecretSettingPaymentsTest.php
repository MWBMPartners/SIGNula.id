<?php
/**
 * 🧪 The payment providers use the secret getSetting() returns as it is
 *
 * @package SIGNula\Tests\Integration\Payments
 */

namespace SIGNula\Tests\Integration\Payments;

use SIGNula\Tests\DatabaseTestCase;

requireSource('private_html/security/SecurityUtils.php');
requireSource('_config/database.php');
requireSource('private_html/utils/ActivityLogger.php');

final class SecretSettingPaymentsTest extends DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        clearTestSettings();
    }

    protected function tearDown(): void
    {
        clearTestSettings();
        parent::tearDown();
    }

    public function testWebhooksAreVerifiedWithTheStoredSecret(): void
    {
        foreach (['StripeProvider', 'PatreonProvider', 'CoinbaseProvider', 'KofiProvider'] as $class) {
            requireSource("private_html/payments/{$class}.php");
        }
        setTestSetting('payment.stripe.webhook_secret', 'whsec_test');
        setTestSetting('payment.patreon.webhook_secret', 'patreon-test');
        setTestSetting('payment.crypto.webhook_secret', 'coinbase-test');
        setTestSetting('payment.kofi.verification_token', 'kofi-test');
        $payload = '{"id":"evt_test"}';
        $now = time();

        $this->assertTrue(\StripeProvider::verifyWebhookSignature(
            $payload, "t={$now},v1=" . hash_hmac('sha256', "{$now}.{$payload}", 'whsec_test')), 'Stripe');
        $this->assertTrue(\PatreonProvider::verifyWebhookSignature(
            $payload, hash_hmac('md5', $payload, 'patreon-test')), 'Patreon');
        $this->assertTrue(\CoinbaseProvider::verifyWebhookSignature(
            $payload, hash_hmac('sha256', $payload, 'coinbase-test')), 'Coinbase');
        $this->assertTrue(\KofiProvider::verifyWebhookToken(['verification_token' => 'kofi-test']), 'Ko-fi');
    }

    public function testStripeCountsAsEnabledAndTheGlobalSaltIsReadable(): void
    {
        requireSource('private_html/payments/StripeProvider.php');
        requireSource('private_html/admin/CredentialResetService.php');
        setTestSetting('payment.stripe.enabled', '1');
        setTestSetting('payment.stripe.secret_key', 'sk_test_example');
        setTestSetting('security.global_salt', 'a-salt');

        $this->assertTrue(\StripeProvider::isEnabled());
        $this->assertSame('a-salt', \CredentialResetService::getCurrentGlobalSalt());
    }
}
