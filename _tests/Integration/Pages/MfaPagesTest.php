<?php
/**
 * 🧪 The MFA pages, driven over HTTP
 *
 * @package SIGNula\Tests\Integration\Pages
 */

namespace SIGNula\Tests\Integration\Pages;

require_once __DIR__ . '/PageTestCase.php';

class MfaPagesTest extends PageTestCase
{
    public function testTheSetupPageRenders(): void
    {
        $user = $this->user();
        $this->login($user['userID']);

        $page = $this->http('GET', '/mfa/setup');

        $this->assertSame(200, $page['status'], substr($page['body'], 0, 300));
        $this->assertStringContainsString('</html>', $page['body']);
    }
}
