<?php
/**
 * 🧪 The developer guides on the website need a sign-in (#162): the old website
 * addresses send people to the sign-in site, which shows a guide only to
 * somebody signed in. Public website documentation pages are still whole.
 *
 * @package SIGNula\Tests\Integration\Pages
 */

namespace SIGNula\Tests\Integration\Pages;

require_once __DIR__ . '/PageTestCase.php';

class DocsSignInTest extends PageTestCase
{
    private const GUIDES = ['getting-started', 'integration-guide', 'signin-with-signula', 'oidc-quickstart',
        'oidc-web', 'oidc-native', 'oidc-server', 'oidc-security'];

    public function testTheWebsiteAddressSendsToTheSignInSiteAndGivesNothingAway(): void
    {
        foreach (self::GUIDES as $guide) {
            $answer = $this->http('GET', "/SIGNula.com/docs/{$guide}");
            $this->assertSame(302, $answer['status'], $guide);
            $this->assertSame("https://signula.id/api/docs/guides/?page={$guide}", $answer['location']);
            $this->assertSame('', $answer['body'], $guide);
        }
    }

    public function testSignedOutGoesToSignInWithTheWayBack(): void
    {
        foreach (self::GUIDES as $guide) {
            $answer = $this->http('GET', "/api/docs/guides/?page={$guide}");
            $this->assertSame(302, $answer['status'], $guide);
            $this->assertSame('/login?redirect=' . urlencode("/api/docs/guides/?page={$guide}"), $answer['location']);
            $this->assertStringNotContainsString('<h1', $answer['body'], $guide);
        }
        // Nothing from the request reaches the return address
        foreach (['?page=//evil.example', '?page[]=x'] as $query) {
            $this->assertSame('/login?redirect=' . urlencode('/api/docs/guides/'),
                $this->http('GET', "/api/docs/guides/{$query}")['location'], $query);
        }
    }

    public function testSignedInReadsEveryGuideToTheEnd(): void
    {
        $this->login($this->user(['accountStatus' => 'active', 'emailVerified' => 1])['userID']);
        foreach (self::GUIDES as $guide) {
            $answer = $this->http('GET', "/api/docs/guides/?page={$guide}");
            $this->assertSame(200, $answer['status'], $guide);
            $this->assertMatchesRegularExpression('/<h1[^>]*>.+<\/main>\s*<\/body>\s*<\/html>/s', $answer['body'], $guide);
            $this->assertDoesNotMatchRegularExpression('/(Fatal error|Warning|Notice):/', $answer['body'], $guide);
            $this->assertStringNotContainsString('href="/docs', $answer['body'], $guide);
        }
        $this->assertSame(404, $this->http('GET', '/api/docs/guides/?page=nothing')['status']);
    }

    public function testTheApiReferenceNeedsSignInToo(): void
    {
        $answer = $this->http('GET', '/SIGNula.com/docs/api-reference');
        $this->assertSame(302, $answer['status']);
        $this->assertSame('https://signula.id/api/docs/', $answer['location']);
        $this->assertSame('', $answer['body']);
        $this->assertSame(302, $this->http('GET', '/api/docs/')['status']);
    }

    public function testPublicDocumentationPagesAreWhole(): void
    {
        foreach (['', '/faq', '/security'] as $page) {
            $answer = $this->http('GET', '/SIGNula.com/docs' . ($page === '' ? '/index' : $page));
            $this->assertSame(200, $answer['status'], $page);
            $this->assertStringContainsString('</html>', $answer['body'], $page);
        }
    }
}
