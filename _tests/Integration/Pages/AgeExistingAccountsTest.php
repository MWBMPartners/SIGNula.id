<?php
/**
 * 🧪 The age rule (#170), block 3: existing accounts are asked once, and every
 * way in waits for the answer. The real pages are driven over HTTP.
 *
 * @package SIGNula\Tests\Integration\Pages
 */

namespace SIGNula\Tests\Integration\Pages;

require_once __DIR__ . '/PageTestCase.php';
require_once PROJECT_ROOT . '/web/_backend/SqlScript.php';
requireSource('private_html/auth/OAuthClientManager.php');
requireSource('private_html/auth/AccountManager.php');
requireSource('private_html/security/KeyManager.php');

class AgeExistingAccountsTest extends PageTestCase
{
    protected array $truncateTables = [
        'tblUsers', 'tblUserMFA', 'tblUserSessions', 'tblVerificationTokens', 'tblRateLimits',
        'tblMFAAttempts', 'tblOAuthAccounts', 'tblPasswordHistory', 'tblActivityLog', 'tblRefreshTokens',
        'tblOAuthClients', 'tblOAuthClientRedirectUris', 'tblOAuthAuthCodes', 'tblOAuthConsents', 'tblEmailQueue',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setting('compliance.age_gate.enabled', '1');
        $this->setting('security.form_protection.enabled', '0');
        $this->setting('security.captcha.provider', 'none');
        // API tokens need a signing key; a fresh database has none
        if (\KeyManager::getActiveKid() === '') {
            \KeyManager::generateKey(true);
        }
    }

    // ------------------------------------------------------------- helpers

    /** An account from before the rule: never asked */
    private function unasked(array $extra = []): array
    {
        return $this->user($extra + ['ageStatus' => null]);
    }

    private function born(int $years): string
    {
        return (new \DateTimeImmutable('today'))->modify("-{$years} years")->modify('-1 day')->format('Y-m-d');
    }

    private function answer(string $birth, ?string $country = null, string $query = '', string $browser = 'one'): array
    {
        return $this->post('/age-check' . $query, ['birth_date' => $birth, 'answer' => 'yes']
            + ($country === null ? [] : ['country' => $country]), $browser);
    }

    private function account(array $user): array
    {
        return $this->sql("SELECT * FROM tblUsers WHERE userID = ?", [$user['userID']])[0];
    }

    private function signIn(array $user, string $query = '', string $browser = 'one'): array
    {
        return $this->post('/login' . $query, ['identifier' => $user['email'], 'password' => self::PASSWORD], $browser);
    }

    private function assertSentToAgeCheck(string $path, string $method = 'GET', array $fields = []): void
    {
        $response = $method === 'GET' ? $this->http('GET', $path) : $this->post($path, $fields);
        $this->assertStringStartsWith('/age-check', $response['location'], "{$method} {$path} {$response['status']}");
    }

    private function app(): array
    {
        $this->setting('oidc.enabled', '1');
        $made = \OAuthClientManager::registerClient(null, 'The App', 'public', ['https://app.example.com/cb'],
            ['openid', 'offline_access'], ['isFirstParty' => true]);
        $verifier = str_repeat('v', 43);

        return ['verifier' => $verifier, 'query' => [
            'response_type' => 'code', 'client_id' => $made['clientIdentifier'],
            'redirect_uri' => 'https://app.example.com/cb', 'scope' => 'openid offline_access', 'state' => 's1',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ]];
    }

    private function json(string $method, string $path, array $data = [], string $browser = 'one'): array
    {
        $response = $this->api($method, $path, $data, $browser);
        return [$response['status'], $response['json']];
    }

    // ------------------------------------------------------------- signing in

    public function testSignInAsksOnceThenGoesWhereItWasGoing(): void
    {
        $user = $this->unasked();
        $expected = '/age-check?redirect=%2Faccount';
        $this->assertSame($expected, $this->signIn($user, '?redirect=%2Faccount')['location']);

        // Signed in, but every page waits
        foreach (['/dashboard', '/account', '/security', '/mfa/setup'] as $path) {
            $this->assertSame('/age-check?redirect=' . urlencode($path), $this->http('GET', $path)['location']);
        }
        $this->assertSame($expected, $this->http('GET', '/login?redirect=%2Faccount')['location']);
        $this->assertSame($expected, $this->http('GET', '/register?redirect=%2Faccount')['location']);

        // The page itself stays: no loop
        $page = $this->http('GET', $expected);
        $this->assertSame([200, ''], [$page['status'], $page['location']]);
        $this->assertStringContainsString('name="birth_date"', $page['body']);

        // The date is shown back first, and nothing is written yet
        $birth = $this->born(40);
        $confirm = $this->post($expected, ['birth_date' => $birth]);
        $this->assertStringContainsString((new \DateTimeImmutable($birth))->format('j F Y'), $confirm['body']);
        $this->assertNull($this->account($user)['ageStatus']);

        $this->assertSame('/account', $this->answer($birth, null, '?redirect=%2Faccount')['location']);
        $row = $this->account($user);
        $this->assertSame(['adult', null], [$row['ageStatus'], $row['childUntil']]);
        $this->assertStringNotContainsString($birth, json_encode([
            $row, $this->session(), $this->sql('SELECT * FROM tblActivityLog'),
        ]));

        // Asked once
        $this->assertSame(200, $this->http('GET', '/account')['status']);
        $this->assertSame('/dashboard', $this->http('GET', '/age-check')['location']);
    }

    public function testAChildOldEnoughCarriesOnAsAChild(): void
    {
        $user = $this->unasked();
        $this->login((int) $user['userID']);
        $birth = $this->born(15);
        $this->assertSame('/dashboard', $this->answer($birth, 'GB')['location']);
        $row = $this->account($user);
        $this->assertSame('child', $row['ageStatus']);
        $this->assertSame(((int) substr($birth, 0, 4) + 18) . '-12-31', $row['childUntil']);
        $this->assertTrue($this->signedIn());
    }

    public function testSecondFactorThenTheAgeCheck(): void
    {
        $user = $this->unasked();
        $secret = $this->enrolTotp((int) $user['userID']);
        $this->assertSame('/mfa/verify', $this->signIn($user)['location']);
        // Not signed in yet: the age page is the sign-up one and writes nothing
        $this->assertStringStartsWith('/login', $this->http('GET', '/dashboard')['location']);

        $this->post('/mfa/verify', ['code' => \TOTP::generateCode($secret), 'action' => 'verify_code']);
        $this->assertSentToAgeCheck('/dashboard');
        $this->assertSame(200, $this->http('GET', '/age-check?redirect=%2Fdashboard')['status']);
    }

    public function testAnUnconfirmedAddressDoesNotLoop(): void
    {
        $this->setting('email_verification.required', '1');
        $this->setting('email_verification.allow_login_unverified', '0');
        $user = $this->unasked(['emailVerified' => 0]);
        $this->assertStringStartsWith('/age-check', $this->signIn($user)['location']);
        $this->assertSentToAgeCheck('/verify-required');
        $this->assertSame(200, $this->http('GET', '/age-check')['status']);
        // Export and deletion stay reachable
        $this->assertSame(200, $this->http('GET', '/settings/privacy')['status']);

        $this->assertSame('/dashboard', $this->answer($this->born(40))['location']);
        $this->assertStringStartsWith('/verify-required', $this->http('GET', '/dashboard')['location']);
    }

    // ------------------------------------------------------------- every way in

    public function testEveryOtherWayInWaits(): void
    {
        $user = $this->unasked(['isSuperAdmin' => 1]);
        $this->login((int) $user['userID']);
        $app = $this->app();

        $this->assertSentToAgeCheck('/oauth/authorize-idp?' . http_build_query($app['query']));
        $this->assertSentToAgeCheck('/oauth/authorize-idp', 'POST', $app['query'] + ['decision' => 'approve']);
        $this->setting('saml.enabled', '1');
        $this->assertSentToAgeCheck('/saml/sso?resume=abc');
        $this->assertSentToAgeCheck('/checkout?tier=basic');
        $this->assertSentToAgeCheck('/checkout/process', 'POST', ['tier' => 'basic']);
        $this->assertSentToAgeCheck('/oauth/authorize?provider=google_workspace&purpose=email');
        $this->assertSentToAgeCheck('/admin/email-dashboard');
        $this->assertSentToAgeCheck('/settings/connected-apps');

        foreach ([
            ['GET', '/admin/api/email-queue-actions?action=stats'],
            ['GET', '/partners/api/oauth-client-actions?action=list'],
            ['GET', '/api/notification-actions?action=unread_count'],
            ['POST', '/api/oauth/disconnect'],
            ['POST', '/api/webauthn/register-options'],
            ['POST', '/api/webauthn/register-verify'],
        ] as [$method, $path]) {
            $response = $this->http($method, $path, $method === 'POST' ? '{}' : null);
            $this->assertSame(403, $response['status'], "{$path}: {$response['body']}");
            $this->assertStringContainsString('age check', $response['body'], $path);
        }
        // SessionManager pages treat the person as not signed in
        $this->assertStringContainsString('login', $this->http('GET', '/partners/dashboard')['location']);
        $this->assertSame(0, (int) $this->value('SELECT COUNT(*) FROM tblOAuthAuthCodes'));

        $this->assertNotSame('', $this->http('GET', '/logout')['body']);
    }

    public function testTheApiWaitsButStillSignsOut(): void
    {
        $user = $this->unasked();
        $this->login((int) $user['userID']);

        [$status, $json] = $this->json('GET', '/user/profile');
        $this->assertSame(403, $status, json_encode($json));
        [$status, $json] = $this->json('POST', '/auth/token', ['scope' => '']);
        $this->assertSame(403, $status, json_encode($json));
        $this->assertSame(0, (int) $this->value('SELECT COUNT(*) FROM tblRefreshTokens'));
        [$status] = $this->json('POST', '/auth/logout');
        $this->assertSame(200, $status);
        $this->assertFalse($this->signedIn());
    }

    public function testRefreshTokensWaitAndAreNotSpent(): void
    {
        $user = $this->user();
        $this->login((int) $user['userID']);
        $app = $this->app();
        $back = $this->http('GET', '/oauth/authorize-idp?' . http_build_query($app['query']))['location'];
        parse_str((string) parse_url($back, PHP_URL_QUERY), $sent);
        $client = ['client_id' => $app['query']['client_id']];
        $tokens = json_decode($this->http('POST', '/oauth/token', $client + [
            'grant_type' => 'authorization_code', 'code' => $sent['code'] ?? '',
            'redirect_uri' => $app['query']['redirect_uri'], 'code_verifier' => $app['verifier'],
        ])['body'], true);
        $this->assertArrayHasKey('refresh_token', $tokens, json_encode($tokens));
        [, $own] = $this->json('POST', '/auth/token', ['scope' => '']);
        $firstParty = $own['data']['refresh_token'] ?? '';
        $this->assertNotSame('', $firstParty, json_encode($own));

        $this->sql("UPDATE tblUsers SET ageStatus = NULL WHERE userID = ?", [$user['userID']]);
        $spent = fn (): int => (int) $this->value(
            "SELECT COUNT(*) FROM tblRefreshTokens WHERE rotatedAt IS NOT NULL OR revoked = 1");
        $refresh = $client + ['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token']];
        $refused = $this->http('POST', '/oauth/token', $refresh);
        $this->assertSame(400, $refused['status'], $refused['body']);
        $this->assertStringContainsString('invalid_grant', $refused['body']);
        [$status] = $this->json('POST', '/auth/refresh', ['refresh_token' => $firstParty], 'app');
        $this->assertSame(401, $status);
        $this->assertSame(0, $spent());

        $this->sql("UPDATE tblUsers SET ageStatus = 'adult' WHERE userID = ?", [$user['userID']]);
        $this->assertArrayHasKey('access_token', json_decode($this->http('POST', '/oauth/token', $refresh)['body'], true));
        [$status] = $this->json('POST', '/auth/refresh', ['refresh_token' => $firstParty], 'app');
        $this->assertSame(200, $status);
    }

    // ------------------------------------------------------------- a parent is needed

    public function testParentNeededCanOnlySignOutExportOrDelete(): void
    {
        $user = $this->unasked();
        $this->login((int) $user['userID']);
        $app = $this->app();
        $returnTo = '/oauth/authorize-idp?' . http_build_query($app['query']);
        $birth = $this->born(14);
        $page = $this->answer($birth, 'DE', '?redirect=' . urlencode($returnTo));
        $this->assertStringContainsString('name="parent_email"', $page['body']);
        $this->assertStringContainsString('/logout?csrf_token=', $page['body']);
        $this->assertStringContainsString('error=access_denied', $page['body']);
        $row = $this->account($user);
        $this->assertSame('waiting_parent', $row['ageStatus']);
        $year = (int) substr($birth, 0, 4);
        $this->assertSame([($year + 18) . '-12-31', ($year + 16) . '-12-31'], [$row['childUntil'], $row['parentUntil']]);
        // Deleted in 30 days unless a parent approves (block 5)
        $this->assertSame('age_rule', $row['deletionReason']);

        // A second answer changes nothing: the date is not asked again
        $again = $this->answer($this->born(40));
        $this->assertStringContainsString('name="parent_email"', $again['body']);
        $this->assertSame('waiting_parent', $this->account($user)['ageStatus']);
        $this->assertSentToAgeCheck('/dashboard');

        $this->assertSame(200, $this->http('GET', '/settings/privacy')['status']);
        $this->assertSentToAgeCheck('/settings/privacy', 'POST', ['action' => 'update_privacy']);
        $this->assertSame(0, (int) $this->value(
            "SELECT COUNT(*) FROM tblUserPreferences WHERE userID = ?", [$user['userID']]));

        $export = $this->post('/settings/privacy', ['action' => 'export_data', 'export_password' => self::PASSWORD]);
        $this->assertSame([200, ''], [$export['status'], $export['location']]);
        $this->assertSame(1, (int) $this->value(
            "SELECT COUNT(*) FROM tblDataExportRequests WHERE userID = ?", [$user['userID']]));

        $this->post('/settings/privacy', ['action' => 'request_deletion', 'deletion_password' => self::PASSWORD, 'confirm_deletion' => 'DELETE MY ACCOUNT']);
        // Their own request replaces the age rule's date
        $this->assertNotNull($this->account($user)['deletionRequestedAt']);
        $this->assertNull($this->account($user)['deletionReason']);

        $this->assertStringContainsString('Sign out', $this->http('GET', '/logout')['body']);
    }

    public function testParentNeededEndsAppAccessButNotTheSignIn(): void
    {
        $user = $this->user();
        $this->login((int) $user['userID']);
        $app = $this->app();
        $client = ['client_id' => $app['query']['client_id']];
        $code = function () use ($app): string {
            $back = $this->http('GET', '/oauth/authorize-idp?' . http_build_query($app['query']))['location'];
            parse_str((string) parse_url($back, PHP_URL_QUERY), $sent);
            return $sent['code'] ?? '';
        };
        $exchange = fn (string $value): array => $this->http('POST', '/oauth/token', $client + [
            'grant_type' => 'authorization_code', 'code' => $value,
            'redirect_uri' => $app['query']['redirect_uri'], 'code_verifier' => $app['verifier'],
        ]);
        $tokens = json_decode($exchange($code())['body'], true);
        $bearer = ['Authorization: Bearer ' . ($tokens['access_token'] ?? '')];
        $this->assertSame(200, $this->http('GET', '/oauth/userinfo', null, $bearer, 'app')['status']);
        $unspent = $code();
        $this->assertNotSame('', $unspent);

        $this->sql("UPDATE tblUsers SET ageStatus = NULL WHERE userID = ?", [$user['userID']]);
        sleep(1); // tokens are cut off to the second
        $this->answer($this->born(14), 'DE');
        $this->assertSame('waiting_parent', $this->account($user)['ageStatus']);

        $this->assertSame(401, $this->http('GET', '/oauth/userinfo', null, $bearer, 'app')['status']);
        $this->assertSame(400, $exchange($unspent)['status']);
        // Still signed in to SIGNula, so export and deletion still work
        $this->assertSame(200, $this->http('GET', '/settings/privacy')['status']);
        $this->assertSentToAgeCheck('/dashboard');
    }

    public function testALateAnswerCannotCloseOrHoldAnAccountAlreadyAnswered(): void
    {
        $user = $this->user();
        $this->login((int) $user['userID']);
        foreach (['refused', 'needs-parent'] as $outcome) {
            $this->assertSame('account',
                $this->http('GET', "/__age_answer?uid={$user['userID']}&outcome={$outcome}", browser: 'late')['body']);
        }
        $row = $this->account($user);
        $this->assertSame(['adult', null, null], [$row['ageStatus'], $row['deletionRequestedAt'], $row['deletionReason']]);
        $this->assertTrue($this->signedIn());
        $this->assertSame(0, (int) $this->value('SELECT COUNT(*) FROM tblEmailQueue'));
        $this->assertSame(0, (int) $this->value("SELECT COUNT(*) FROM tblActivityLog WHERE activityType LIKE 'age\\_%'"));
    }

    public function testAnAccountWithNoPasswordIsPointedToThePublicForm(): void
    {
        $note = 'href="/legal/data-request"';
        foreach (['' => 2, self::PASSWORD => 0] as $password => $notes) {
            $user = $this->user(['ageStatus' => 'waiting_parent'], (string) $password);
            $this->login((int) $user['userID'], "b{$notes}");
            $body = $this->http('GET', '/settings/privacy', browser: "b{$notes}")['body'];
            $this->assertSame($notes, substr_count($body, $note));
        }
        $form = $this->http('GET', '/legal/data-request', browser: 'visitor');
        $this->assertSame(200, $form['status']);
        $this->assertStringContainsString('name="requestType"', $form['body']);
        $verify = $this->http('GET', '/legal/data-request/verify', browser: 'visitor');
        $this->assertSame(200, $verify['status']);
    }

    // ------------------------------------------------------------- under age

    public function testUnderAgeClosesTheAccountEverywhere(): void
    {
        $user = $this->unasked();
        $this->login((int) $user['userID']);
        $this->login((int) $user['userID'], 'other');
        $this->sql("UPDATE tblUsers SET ageStatus = 'adult' WHERE userID = ?", [$user['userID']]);
        [, $own] = $this->json('POST', '/auth/token', ['scope' => '']);
        $this->assertNotEmpty($own['data']['refresh_token'] ?? null);
        $this->sql("UPDATE tblUsers SET ageStatus = NULL WHERE userID = ?", [$user['userID']]);

        // Shown back before anything happens
        $birth = $this->born(11);
        $this->assertStringContainsString('Is that right?', $this->post('/age-check', ['birth_date' => $birth])['body']);
        $this->assertNull($this->account($user)['ageStatus']);

        $page = $this->answer($birth);
        $this->assertStringContainsString('cannot keep your account open', $page['body']);

        $row = $this->account($user);
        $this->assertSame(['refused', 'age_rule', 'active'],
            [$row['ageStatus'], $row['deletionReason'], $row['accountStatus']]);
        $days = (strtotime($row['deletionScheduledFor']) - strtotime($row['deletionRequestedAt'])) / 86400;
        $this->assertEqualsWithDelta(30, $days, 1);
        $this->assertNull($row['childUntil']);

        $this->assertFalse($this->signedIn());
        $this->assertFalse($this->signedIn('other'));
        $this->assertSame(0, (int) $this->value("SELECT COUNT(*) FROM tblUserSessions WHERE isActive = TRUE"));
        $this->assertSame(0, (int) $this->value("SELECT COUNT(*) FROM tblRefreshTokens WHERE revoked = 0"));

        $mail = $this->sql("SELECT recipientEmail, bodyText FROM tblEmailQueue");
        $this->assertSame([$user['email']], array_column($mail, 'recipientEmail'));
        $this->assertStringContainsString('typed your date of birth wrongly', $mail[0]['bodyText']);
        // They cannot sign in, so it says where to ask for their data
        $this->assertStringContainsString('/legal/data-request', $mail[0]['bodyText']);
        $this->assertStringNotContainsString($birth, json_encode([
            $row, $mail, $this->sql('SELECT * FROM tblActivityLog'),
        ]));

        // It cannot sign in again, and is not told it is "suspended"
        $again = $this->signIn($user, '', 'third');
        $this->assertStringContainsString('cannot be used', $again['body']);
        $this->assertStringNotContainsString('suspended', $again['body']);
        // ...and this browser cannot start a new account at once
        $this->assertStringContainsString('cannot create an account', $this->http('GET', '/age-check')['body']);

        $this->assertFalse(\AccountManager::cancelAccountDeletion((int) $user['userID'])['success']);
        $this->assertNotNull($this->account($user)['deletionRequestedAt']);
    }

    public function testADeletionThePersonAskedForKeepsItsDateAndReason(): void
    {
        $user = $this->unasked(['deletionRequestedAt' => '2030-01-01 00:00:00',
            'deletionScheduledFor' => '2030-01-31 00:00:00', 'deletionReason' => 'mine']);
        $this->login((int) $user['userID']);
        $this->answer($this->born(11));
        $row = $this->account($user);
        $this->assertSame(['refused', 'mine', '2030-01-31 00:00:00'],
            [$row['ageStatus'], $row['deletionReason'], $row['deletionScheduledFor']]);
    }

    public function testASuperAdministratorIsNeverClosed(): void
    {
        $other = $this->user(['isSuperAdmin' => 1]);
        foreach ([[11, null], [14, 'DE']] as [$age, $country]) {
            $admin = $this->unasked(['isSuperAdmin' => 1]);
            $this->login((int) $admin['userID'], "a{$age}");
            $page = $this->answer($this->born($age), $country, '', "a{$age}");
            $this->assertStringContainsString('needs checking by a person', $page['body']);
            $row = $this->account($admin);
            $this->assertSame([null, null], [$row['ageStatus'], $row['deletionRequestedAt']]);
        }
        $this->assertContains($other['email'], array_column($this->sql("SELECT recipientEmail FROM tblEmailQueue"),
            'recipientEmail'));
        $this->assertSame(2, (int) $this->value(
            "SELECT COUNT(*) FROM tblActivityLog WHERE activityType = 'age_super_admin_review' AND severity = 'critical'"));
    }

    // ------------------------------------------------------------- off, or not ready

    public function testWithTheSwitchOffNothingChanges(): void
    {
        $this->setting('compliance.age_gate.enabled', '0');
        $user = $this->unasked();
        $this->assertSame('/dashboard', $this->signIn($user)['location']);
        $this->assertTrue($this->signedIn());
        $this->assertSame('/dashboard', $this->http('GET', '/login')['location']);
        [$status] = $this->json('GET', '/user/profile');
        $this->assertSame(200, $status);
        [, $own] = $this->json('POST', '/auth/token', ['scope' => '']);
        [$status] = $this->json('POST', '/auth/refresh', ['refresh_token' => $own['data']['refresh_token']], 'app');
        $this->assertSame(200, $status);
        $this->assertSame('/register', $this->http('GET', '/age-check', browser: 'new')['location']);
    }

    public function testSignInStillWorksBeforeTheDatabaseIsUpdated(): void
    {
        $user = $this->unasked();
        $this->db->query('ALTER TABLE tblUsers DROP COLUMN ageStatus, DROP COLUMN childUntil, DROP COLUMN parentUntil, DROP COLUMN ageDeadline');
        try {
            $this->assertSame('/dashboard', $this->signIn($user)['location']);
            $this->assertTrue($this->signedIn());
        } finally {
            \SqlScript::run($this->db, file_get_contents(PROJECT_ROOT . '/_database/migrations/064_age_rule.sql'));
            \SqlScript::run($this->db, file_get_contents(PROJECT_ROOT . '/_database/migrations/068_age_deadline.sql'));
        }
    }
}
