<?php
/**
 * 🧪 Emergency ("break glass") recovery, driven through the real /recover and
 * /login pages.
 *
 * @package SIGNula\Tests\Integration\Pages
 */

namespace SIGNula\Tests\Integration\Pages;

require_once __DIR__ . '/PageTestCase.php';

class BreakGlassRecoveryTest extends PageTestCase
{
    private const CODE = 'k3Jd9QpZ7mVx2NcB8sRt5WyH1aLf6GuE4iOo0PqS';
    private const NEW_PASSWORD = 'Fresh-Passphrase-93!';
    private const REFUSED = 'Recovery was not carried out';

    protected function setUp(): void
    {
        $this->truncateTables = array_merge($this->truncateTables, ['tblBreakGlassUsed']);
        parent::setUp();
        // The limiter the sign-in page uses, with the limits migration 014 ships
        $this->sql("INSERT IGNORE INTO tblRateLimitConfig
            (identifierType, endpoint, tier, requestsPerHour, requestsPerMinute, burstLimit, burstWindow)
            VALUES ('ip', '/login', 'default', 30, 5, 10, 60)");
        @mkdir(self::$web . '/_private/logs', 0700, true);
        @unlink(self::$web . '/_private/logs/break-glass-state.json');
        @unlink($this->file());
    }

    // ------------------------------------------------------------------ helpers

    private function file(): string
    {
        return self::$web . '/_private/break-glass.txt';
    }

    private function writeFile(string $email, string $code = self::CODE, int $expiresIn = 600): void
    {
        file_put_contents($this->file(),
            "email: {$email}\ncode: {$code}\nexpires: " . gmdate('Y-m-d H:i', time() + $expiresIn) . " UTC\n");
    }

    private function admin(array $extra = []): array
    {
        return $this->user($extra + ['isSuperAdmin' => 1]);
    }

    private function recover(string $code = self::CODE, ?string $token = null): array
    {
        // The page sets the token cookie and repeats it in the form
        $page = $this->http('GET', '/recover', browser: 'rescue')['body'];
        if ($token === null) {
            preg_match('/name="csrf_token" value="([0-9a-f]{64})"/', $page, $m);
            $token = $m[1] ?? '';
            $this->assertNotSame('', $token, $page);
        }
        return $this->http('POST', '/recover', [
            'csrf_token' => $token, 'code' => $code,
            'password' => self::NEW_PASSWORD, 'confirm_password' => self::NEW_PASSWORD,
        ], browser: 'rescue');
    }

    private function signIn(array $user, string $password): array
    {
        return $this->post('/login', ['identifier' => $user['email'], 'password' => $password]);
    }

    private function hash(array $user): ?string
    {
        return $this->value("SELECT passwordHash FROM tblUsers WHERE userID = ?", [$user['userID']]);
    }

    private function assertRefused(array $response, array $user): void
    {
        $this->assertStringContainsString(self::REFUSED, $response['body']);
        $this->assertSame($user['passwordHash'], $this->hash($user), 'the password was changed');
        $this->assertSame(0, (int) $this->value("SELECT COUNT(*) FROM tblBreakGlassUsed"));
    }

    // -------------------------------------------------------------------- tests

    public function testAfterSeveralFailuresTheRecoveredAdministratorCanSignIn(): void
    {
        $admin = $this->admin();
        for ($i = 0; $i < 7; $i++) {
            $last = $this->signIn($admin, 'Wrong-Passphrase-00!');
        }
        $this->assertStringContainsString('Too many attempts', $last['body'], 'the sign-in page never blocked');
        // API limiters keyed on the account rather than the address
        foreach (['id:' . strtolower($admin['email']), 'id:' . strtolower($admin['username'])] as $who) {
            $this->sql("INSERT INTO tblRateLimits (identifier, identifierType, endpoint, requestCount,
                windowStart, windowEnd) VALUES (?, 'ip', 'api_login', 99, NOW(), NOW() + INTERVAL 1 HOUR)", [$who]);
        }

        $this->writeFile($admin['email']);
        $this->assertStringContainsString('The password has been changed', $this->recover()['body']);
        $this->assertFileDoesNotExist($this->file());

        $response = $this->signIn($admin, self::NEW_PASSWORD);

        $this->assertStringNotContainsString('Too many', $response['body']);
        $this->assertSame(302, $response['status'], $response['body']);
        $this->assertTrue($this->signedIn());
        $this->assertSame(0, (int) $this->value("SELECT COUNT(*) FROM tblRateLimits WHERE identifier LIKE 'id:%'"));
    }

    /** "Confirm your e-mail first" (#181) must not shut a sole administrator out */
    public function testAnUnconfirmedAdministratorGetsBackToTheSettings(): void
    {
        $this->setting('email_verification.required', '1');
        $this->setting('email_verification.allow_login_unverified', '0');
        $admin = $this->admin(['emailVerified' => 0]);
        $this->writeFile($admin['email']);
        $this->assertStringContainsString('The password has been changed', $this->recover()['body']);

        $this->signIn($admin, self::NEW_PASSWORD);

        $this->assertSame(1, (int) $this->value("SELECT emailVerified FROM tblUsers WHERE userID = ?", [$admin['userID']]));
        $this->assertSame(200, $this->http('GET', '/admin')['status']);
        $this->assertSame(200, $this->http('GET', '/admin/settings')['status']);
    }

    public function testAnExpiredFileIsRefused(): void
    {
        $admin = $this->admin();
        $this->writeFile($admin['email'], expiresIn: -120);

        $this->assertRefused($this->recover(), $admin);
    }

    public function testAnOldFileIsRefused(): void
    {
        $admin = $this->admin();
        $this->writeFile($admin['email']);
        touch($this->file(), time() - 1000);

        $this->assertRefused($this->recover(), $admin);
    }

    public function testACodeWorksOnlyOnce(): void
    {
        $admin = $this->admin();
        $this->writeFile($admin['email']);
        $this->assertStringContainsString('The password has been changed', $this->recover()['body']);

        // Put the old password back so that "unchanged" can only mean "refused"
        $this->writeFile($admin['email']);
        $this->sql("UPDATE tblUsers SET passwordHash = ? WHERE userID = ?", [$admin['passwordHash'], $admin['userID']]);
        $this->sql("DELETE FROM tblPasswordHistory");

        $this->assertStringContainsString(self::REFUSED, $this->recover()['body']);
        $this->assertSame($admin['passwordHash'], $this->hash($admin));
    }

    public function testAWrongCodeIsRefused(): void
    {
        $admin = $this->admin();
        $this->writeFile($admin['email']);

        $this->assertRefused($this->recover(strrev(self::CODE)), $admin);
    }

    public function testAnOrdinaryAccountIsRefused(): void
    {
        $user = $this->user();
        $this->writeFile($user['email']);

        $this->assertRefused($this->recover(), $user);
    }

    public function testASuspendedAdministratorIsRefused(): void
    {
        $admin = $this->admin(['accountStatus' => 'suspended']);
        $this->writeFile($admin['email']);

        $this->assertRefused($this->recover(), $admin);
    }

    public function testNothingHappensWithoutTheFile(): void
    {
        $admin = $this->admin();

        $this->assertRefused($this->recover(), $admin);
    }

    public function testAForgedFormTokenIsRefused(): void
    {
        $admin = $this->admin();
        $this->writeFile($admin['email']);

        $this->assertRefused($this->recover(token: str_repeat('a', 64)), $admin);
        $this->assertFileExists($this->file());
    }

    public function testTooManyTriesFromOneAddressAreRefused(): void
    {
        $admin = $this->admin();
        $this->writeFile($admin['email']);
        for ($i = 0; $i < 10; $i++) {
            $this->recover(strrev(self::CODE));
        }

        $this->assertRefused($this->recover(), $admin);
    }
}
