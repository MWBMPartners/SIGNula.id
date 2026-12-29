<?php
/**
 * ============================================================================
 * 🧪 Cookies before consent, the cookie policy, the CAPTCHA script, future blog
 * posts, developer notes and odd input values
 * ============================================================================
 *
 * The web server runs with a very large output_buffering, the setting under
 * which a cookie "too late to send" is sent after all.
 *
 * @package SIGNula\Tests\Integration\Pages
 */

namespace SIGNula\Tests\Integration\Pages;

require_once __DIR__ . '/PageTestCase.php';

class CookiesAndScriptsTest extends PageTestCase
{
    protected const PHP_OPTIONS = ['output_buffering=10000000'];

    /** Website pages that are only looked at here */
    private const PAGES = ['/SIGNula.com/index', '/SIGNula.com/features', '/SIGNula.com/about',
        '/SIGNula.com/blog/index', '/SIGNula.com/support/index', '/SIGNula.com/contact',
        '/SIGNula.com/legal/cookies', '/SIGNula.com/legal/privacy', '/SIGNula.com/legal/consent/index',
        '/SIGNula.com/legal/do-not-sell/index', '/SIGNula.com/legal/data-request/index', '/login'];

    public function testLookingAtAPageSetsOnlyTheSessionCookie(): void
    {
        foreach (self::PAGES as $i => $page) {
            $answer = $this->http('GET', $page, browser: "look{$i}");
            $this->assertSame(200, $answer['status'], $page);
            $this->assertSame(['SIGNULA_SESSION'], $this->cookieNames("look{$i}"), $page);
        }
    }

    public function testSavingAChoiceSetsTheVisitorCookie(): void
    {
        $posts = [
            '/SIGNula.com/legal/consent/index' => ['accept_mode' => 'necessary_only'],
            '/SIGNula.com/legal/do-not-sell/index' => [],
            '/api/v1/consent' => ['accept_mode' => 'all'],
        ];
        foreach ($posts as $address => $fields) {
            $this->sql('DELETE FROM tblRateLimits');
            $this->post($address, $fields, $address);
            $this->assertContains('SIGNULA_VID', $this->cookieNames($address), $address);
        }
    }

    public function testAWrongTokenSavesNothingAndSetsNoVisitorCookie(): void
    {
        foreach (['/SIGNula.com/legal/consent/index', '/SIGNula.com/legal/do-not-sell/index'] as $page) {
            $this->http('GET', $page, browser: $page);
            $answer = $this->http('POST', $page, ['csrf_token' => ['x']], browser: $page);
            $this->assertSame(200, $answer['status'], $page);
            $this->assertStringContainsString('Invalid security token', $answer['body'], $page);
            $this->assertNotContains('SIGNULA_VID', $this->cookieNames($page), $page);
        }
    }

    public function testEveryFooterLinksToTheCookieSettings(): void
    {
        $body = $this->http('GET', '/SIGNula.com/index')['body'];
        $this->assertStringContainsString('href="/legal/consent">Cookie settings</a>', $body);
    }

    /** A new setcookie() anywhere in the site must be added to the policy */
    public function testThePolicyListsEveryCookieTheCodeSets(): void
    {
        $policy = $this->http('GET', '/SIGNula.com/legal/cookies')['body'];
        preg_match_all('#<td><code>([^<]+)</code></td>#', $policy, $m);
        $this->assertSame(['SIGNULA_SESSION', 'signula_session', 'mfa_trust_(your account number)', 'SIGNULA_VID',
            'SIGNULA_PARENT_ASK', 'SIGNULA_AGE_WAIT', 'SIGNULA_RECOVER'], $m[1]);

        $calls = [];
        foreach (['private_html', 'public_html', '_config', '_backend'] as $folder) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(
                self::$web . "/{$folder}", \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                // The guides only print example code
                if ($file->getExtension() !== 'php' || str_contains($file->getPathname(), '/docs/guides/')) {
                    continue;
                }
                preg_match_all('/(?<![\w>])set(?:raw)?cookie\(\s*([^,\n]*)/', (string) file_get_contents($file->getPathname()), $found);
                foreach ($found[1] as $name) {
                    if (trim($name) !== '') {
                        $calls[trim($name)] = true;
                    }
                }
            }
        }
        $expected = ['$cookieName', "'mfa_trust_' . \$userID", "'signula_session'", 'BREAK_GLASS_COOKIE',
            'self::BLOCK_COOKIE', 'self::BROWSER_COOKIE'];
        // Comments that mention setcookie() are not calls
        $names = array_values(array_filter(array_keys($calls), static fn (string $n): bool => !str_starts_with($n, ')')));
        $this->assertEqualsCanonicalizing($expected, $names);
    }

    public function testTheCaptchaScriptLoadsOnlyWhereThereIsAProtectedForm(): void
    {
        $this->setting('captcha.enabled', '1');
        $this->setting('captcha.provider', 'recaptcha');
        $this->setting('captcha.recaptcha.site_key', 'test-site-key');
        $this->setting('captcha.recaptcha.secret_key', 'test-secret-key');

        $protected = ['/SIGNula.com/contact', '/SIGNula.com/legal/data-request/index', '/login'];
        foreach (self::PAGES as $page) {
            $body = $this->http('GET', $page)['body'];
            $this->assertSame(in_array($page, $protected, true),
                str_contains($body, 'google.com/recaptcha/api.js'), $page);
        }
    }

    public function testAFutureDatedPostIsNowhere(): void
    {
        $this->sql("DELETE FROM tblBlogPosts WHERE slug LIKE 'cookie-test-%'");
        $author = $this->user(['accountStatus' => 'active', 'emailVerified' => 1])['userID'];
        foreach ([['now', 'News', '2020-01-01'], ['later', 'News', '2099-01-01'], ['only-later', 'Secretplan', '2099-01-01']]
            as [$slug, $category, $date]) {
            $this->sql("INSERT INTO tblBlogPosts (authorID, title, slug, content, excerpt, category, status, publishedAt)
                VALUES (?, ?, ?, '<p>Body</p>', 'Excerpt', ?, 'published', ?)",
                [$author, "Title {$slug}", "cookie-test-{$slug}", $category, $date]);
        }
        try {
            foreach (['/SIGNula.com/blog/post?slug=cookie-test-now', '/SIGNula.com/blog/index'] as $page) {
                $body = $this->http('GET', $page)['body'];
                $this->assertStringContainsString('Title now', $body, $page);
                $this->assertStringNotContainsString('later', $body, $page);
                $this->assertStringNotContainsString('Secretplan', $body, $page);
            }
        } finally {
            $this->sql("DELETE FROM tblBlogPosts WHERE slug LIKE 'cookie-test-%'");
        }
    }

    public function testOddValuesDoNotBreakAPage(): void
    {
        foreach (['/SIGNula.com/blog/index?page=0', '/SIGNula.com/blog/index?page=-5',
            '/SIGNula.com/blog/index?page=1e400', '/SIGNula.com/blog/index?category[]=x',
            '/SIGNula.com/blog/post?slug[]=x', '/SIGNula.com/legal/data-request/verify?token[]=x&requestID[]=1'] as $address) {
            $answer = $this->http('GET', $address);
            $this->assertLessThan(500, $answer['status'], $address);
            $this->assertDoesNotMatchRegularExpression('/(Fatal error|Warning|Notice|Deprecated)(<\/b>)?: /', $answer['body'], $address);
        }

        $odd = ['name' => ['x'], 'email' => ['x'], 'subject' => ['x'], 'message' => ['x'], 'type' => ['x'],
            'requestType' => ['x'], 'details' => ['x'], 'accept_mode' => ['x'], 'categories' => ['a' => ['x']],
            'return_to' => ['x']];
        foreach (['/SIGNula.com/contact', '/SIGNula.com/legal/data-request/index', '/SIGNula.com/legal/consent/index',
            '/SIGNula.com/legal/do-not-sell/index', '/api/v1/consent'] as $address) {
            foreach ([$this->post($address, $odd), $this->http('POST', $address, $odd + ['csrf_token' => ['x']])] as $answer) {
                $this->assertLessThan(500, $answer['status'], $address);
                $this->assertDoesNotMatchRegularExpression('/(Fatal error|Warning|Notice|Deprecated)(<\/b>)?: /', $answer['body'], $address);
            }
            $this->sql('DELETE FROM tblRateLimits');
        }
    }

    public function testDeveloperNotesAreBehindTheSignIn(): void
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(
            self::$web . '/public_html', \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $this->assertNotSame('md', strtolower($file->getExtension()), $file->getPathname());
        }
        $this->assertSame(302, $this->http('GET', '/api/docs/guides/?page=signin-button')['status']);

        $this->login($this->user(['accountStatus' => 'active', 'emailVerified' => 1])['userID']);
        $answer = $this->http('GET', '/api/docs/guides/?page=signin-button');
        $this->assertSame(200, $answer['status']);
        $this->assertStringContainsString('data-client-id', $answer['body']);
        $this->assertStringNotContainsString('docs/signin-with-signula.php', $answer['body']);
    }

    /** @return list<string> */
    private function cookieNames(string $browser): array
    {
        $property = new \ReflectionProperty(PageTestCase::class, 'cookies');
        return array_keys($property->getValue($this)[$browser] ?? []);
    }
}
