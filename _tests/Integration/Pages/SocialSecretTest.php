<?php
/**
 * 🧪 A social provider whose client secret is stored encrypted (as it is on a
 * real installation) counts as configured.
 *
 * @package SIGNula\Tests\Integration\Pages
 */

namespace SIGNula\Tests\Integration\Pages;

require_once __DIR__ . '/PageTestCase.php';

class SocialSecretTest extends PageTestCase
{
    public function testAnEncryptedClientSecretIsReadOnce(): void
    {
        $before = $this->sql("SELECT settingKey, settingValue FROM tblSettings
            WHERE settingKey IN ('oauth.google.client_id', 'oauth.google.client_secret')");
        $this->sql("UPDATE tblSettings SET settingValue = ? WHERE settingKey = 'oauth.google.client_id'",
            [\SecurityUtils::encrypt('test-client-id')]);
        $this->sql("UPDATE tblSettings SET settingValue = ? WHERE settingKey = 'oauth.google.client_secret'",
            [\SecurityUtils::encrypt('test-client-secret')]);

        $this->setting('oauth.google.enabled', '1');

        try {
            $response = $this->http('GET', '/oauth/authorize?provider=google&purpose=signin');

            $this->assertStringStartsWith('https://accounts.google.com/', $response['location']);
            $this->assertStringContainsString('client_id=test-client-id', $response['location']);
        } finally {
            foreach ($before as $row) {
                $this->sql("UPDATE tblSettings SET settingValue = ? WHERE settingKey = ?",
                    [$row['settingValue'], $row['settingKey']]);
            }
        }
    }
}
