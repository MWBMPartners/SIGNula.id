<?php
/**
 * 🧪 The sign-in link shown in a template preview is an address that exists.
 *
 * @package SIGNula\Tests\Unit\Email
 */

namespace SIGNula\Tests\Unit\Email;

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3) . '/web/private_html/email/EmailTemplateManager.php';

class TemplatePreviewLinkTest extends TestCase
{
    public function testSampleSignInLinkPointsAtAPage(): void
    {
        $url = (new \ReflectionMethod(\EmailTemplateManager::class, 'generateSampleData'))->invoke(null, 'loginUrl');

        $this->assertFileExists(dirname(__DIR__, 3) . '/web/public_html' . parse_url($url, PHP_URL_PATH) . '.php');
    }
}
