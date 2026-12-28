<?php
/**
 * 🧪 Pages that need a sign-in send people to the real sign-in page (#188).
 *
 * @package SIGNula\Tests\Integration\Pages
 */

namespace SIGNula\Tests\Integration\Pages;

require_once __DIR__ . '/PageTestCase.php';

class LoginLinksTest extends PageTestCase
{
    /** /auth/login and /auth/login.php do not exist */
    public function testNoPagePointsAtTheMissingSignInPage(): void
    {
        $bad = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(PROJECT_ROOT . '/web/public_html'));
        foreach ($files as $file) {
            if ($file->getExtension() === 'php'
                && preg_match('~(Location: |href=["\'])/auth/login\b~', (string) file_get_contents($file->getPathname()))) {
                $bad[] = $file->getPathname();
            }
        }
        $this->assertSame([], $bad);
    }

    public function testASignedOutVisitorReachesSignInAndComesBack(): void
    {
        $admin = $this->user(['isSuperAdmin' => 1]);

        $this->assertSame('/login', $this->http('GET', '/admin')['location']);
        $location = $this->http('GET', '/partners/dashboard?x=1')['location'];
        $this->assertSame('/login?redirect=' . urlencode('/partners/dashboard?x=1'), $location);
        $this->assertSame(200, $this->http('GET', $location)['status']);

        $signIn = $this->post($location, ['identifier' => $admin['email'], 'password' => self::PASSWORD]);
        $this->assertSame('/partners/dashboard?x=1', $signIn['location']);
    }
}
