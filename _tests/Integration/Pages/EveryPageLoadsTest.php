<?php
/**
 * ============================================================================
 * 🧪 Every page loads, to the end, without a PHP error
 * ============================================================================
 *
 * The public website once stopped with a PHP error half way down every page and
 * no test noticed, because no test asked for them. This one asks for EVERY PHP
 * address under public_html (a new page is picked up by itself), signed out,
 * signed in, and as a SIGNula administrator.
 *
 * What it cannot see: anything a page only does on POST; pages that need values
 * in the address (they are asked without); and Apache (.htaccess) behaviour.
 *
 * @package SIGNula\Tests\Integration\Pages
 */

namespace SIGNula\Tests\Integration\Pages;

require_once __DIR__ . '/PageTestCase.php';

class EveryPageLoadsTest extends PageTestCase
{
    /**
     * Pages that are broken today and need more than an obvious fix (see the
     * GitHub issue). The test fails when one starts working, so that it is
     * taken off this list. Never add a public page here.
     */
    private const KNOWN_BROKEN = [
        '/admin/api/tier-actions'  => 'answers 500 without an action',
        '/admin/payments/credits'  => 'asks for a column that does not exist',
        '/admin/payments/invoices' => 'asks for a column that does not exist',
        '/admin/system/deployment' => 'declares getSetting() a second time',
        '/admin/system/health'     => 'asks for a column that does not exist',
        '/partners/api-keys'       => 'asks for a column that does not exist',
        '/partners/dashboard'      => 'asks for a column that does not exist',
    ];

    /** Answer an error status on purpose when asked bare */
    private const MEANT_TO_REFUSE = [
        '/cron/billing' => 503, '/cron/compliance' => 503, '/cron/remittance' => 503, '/error/500' => 500,
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->sql("DELETE FROM tblBlogPosts WHERE slug = 'every-page-test'");
        $author = $this->user(['accountStatus' => 'active', 'emailVerified' => 1]);
        $this->sql("INSERT INTO tblBlogPosts (authorID, title, slug, content, category, status, publishedAt,
            allowComments) VALUES (?, 'Post', 'every-page-test', '<p>Body</p>', 'News', 'published',
            '2020-01-01', 1)", [$author['userID']]);
    }

    protected function tearDown(): void
    {
        $this->sql("DELETE FROM tblBlogPosts WHERE slug = 'every-page-test'");
        parent::tearDown();
    }

    public function testSignedOut(): void
    {
        $this->crawl(null);
    }

    public function testSignedIn(): void
    {
        $this->crawl($this->user(['accountStatus' => 'active', 'emailVerified' => 1])['userID']);
    }

    public function testSignedInAsAdministrator(): void
    {
        $this->crawl($this->user(['accountStatus' => 'active', 'emailVerified' => 1, 'isSuperAdmin' => 1])['userID']);
    }

    public function testTheLandingPageFinishes(): void
    {
        $page = self::$web . '/public_html_landing/index.php';
        exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=stderr ' . escapeshellarg($page) . ' 2>&1', $out, $code);
        $html = implode("\n", $out);
        $this->assertSame(0, $code, $html);
        $this->assertStringEndsWith('</html>', rtrim($html));
        $this->assertDoesNotMatchRegularExpression('/(Fatal error|Warning|Notice|Deprecated): /', $html);
    }

    /** @return list<string> */
    private function addresses(): array
    {
        $root = self::$web . '/public_html';
        $found = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->getExtension() === 'php') {
                $path = substr($file->getPathname(), strlen($root), -4);
                $found[] = preg_replace('#/index$#', '', $path) ?: '/';
            }
        }
        // .well-known is reached by its folder name; the router does that already
        $found[] = '/SIGNula.com/blog/post?slug=every-page-test';
        sort($found);
        return $found;
    }

    private function crawl(?int $userID): void
    {
        $addresses = $this->addresses();
        $this->assertGreaterThan(200, count($addresses));
        $problems = [];
        $fixed = [];
        $signedIn = false;

        foreach ($addresses as $address) {
            if ($userID !== null && !$signedIn) {
                $this->sql('DELETE FROM tblRateLimits');
                $this->login($userID);
                $signedIn = true;
            }
            $this->newLogLines();
            $answer = $this->http('GET', $address);
            $errors = $this->newLogLines();
            if (str_ends_with($address, '/logout')) {
                $signedIn = false;
            }

            $body = $answer['body'];
            $wrong = [];
            if ($errors !== []) {
                $wrong[] = 'PHP: ' . implode(' | ', array_slice($errors, 0, 2));
            }
            if (stripos(substr($body, 0, 3000), '<html') !== false && !str_ends_with(rtrim($body), '</html>')) {
                $wrong[] = 'page is not finished';
            }
            if ($answer['status'] >= 500 && $answer['status'] !== (self::MEANT_TO_REFUSE[$address] ?? 0)) {
                $wrong[] = 'status ' . $answer['status'];
            }
            if ($answer['status'] === 200 && trim($body) === '') {
                $wrong[] = 'empty answer';
            }

            if (isset(self::KNOWN_BROKEN[$address])) {
                // Signed out these only send you to sign in, so judge administrators
                if ($wrong === [] && $answer['status'] === 200) {
                    $fixed[] = $address;
                }
            } elseif ($wrong !== []) {
                $problems[] = "{$address}: " . implode('; ', $wrong);
            }
        }

        $this->assertSame([], $problems, implode("\n", $problems));
        $this->assertSame([], $fixed, 'These work now: take them off KNOWN_BROKEN');
    }

    /** PHP errors written since the last call, by the application or the server */
    private function newLogLines(): array
    {
        $found = [];
        $logs = array_merge([self::$web . '/server.log'], glob(self::$web . '/_private/logs/*') ?: []);
        foreach ($logs as $log) {
            if (!is_file($log)) {
                continue;
            }
            foreach (file($log, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
                if (preg_match('/(E_[A-Z_]+: |Exception: |PHP (Fatal error|Warning|Notice|Deprecated|Parse error))/', $line)) {
                    $found[] = substr($line, 0, 250);
                }
            }
            file_put_contents($log, '');
        }
        return $found;
    }
}
