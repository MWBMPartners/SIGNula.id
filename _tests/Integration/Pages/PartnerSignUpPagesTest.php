<?php
/**
 * 🧪 Partner sign-up, API keys, dashboard, team invitations and tier (#179):
 * every page works against the real database, and only for people who may act
 * for that partner.
 *
 * @package SIGNula\Tests\Integration\Pages
 */

namespace SIGNula\Tests\Integration\Pages;

require_once __DIR__ . '/PageTestCase.php';

class PartnerSignUpPagesTest extends PageTestCase
{
    protected function setUp(): void
    {
        $this->truncateTables = array_merge($this->truncateTables, [
            'tblPartners', 'tblPartnerTeamMembers', 'tblTeamInvitations', 'tblPartnerFeatures',
            'tblAPIKeys', 'tblAPIKeyUsage', 'tblAPIKeyAudit', 'tblEmailQueue', 'tblDiscountCodes',
        ]);
        parent::setUp();
    }

    private function person(string $browser, array $extra = []): array
    {
        $user = $this->user($extra);
        $this->login($user['userID'], $browser);
        return $user;
    }

    private function apply(string $browser, array $fields = []): array
    {
        return $this->post('/partners/register', $fields + [
            'company_name' => 'Acme <Ltd>', 'contact_name' => 'A Person', 'email' => 'acme@example.com',
            'website' => 'https://example.com', 'description' => 'Testing',
        ], $browser);
    }

    private function partnerOf(int $userID): int
    {
        return (int) $this->value('SELECT partnerID FROM tblPartnerTeamMembers WHERE userID = ?', [$userID]);
    }

    private function adminDo(string $action, int $partnerID, array $extra = []): array
    {
        if (empty($this->cookies['boss'])) {
            $this->person('boss', ['isSuperAdmin' => 1]);
        }
        return $this->post('/admin/partners/list', ['action' => $action, 'partner_id' => $partnerID] + $extra, 'boss');
    }

    /** An approved partner with its owner signed in as $browser */
    private function approved(string $browser, string $email): array
    {
        $owner = $this->person($browser);
        $this->apply($browser, ['email' => $email]);
        $partnerID = $this->partnerOf($owner['userID']);
        $this->adminDo('approve', $partnerID);
        return [$owner, $partnerID];
    }

    private function team(string $browser, array $fields, ?string $token = null): array
    {
        $token ??= $this->http('GET', '/__csrf', browser: $browser)['body'];
        $answer = $this->http('POST', '/partners/api/team-actions', (string) json_encode($fields + ['csrf_token' => $token]),
            ['Content-Type: application/json'], $browser);
        $answer['json'] = json_decode($answer['body'], true);
        return $answer;
    }

    private function member(int $partnerID, string $browser, string $role): array
    {
        $user = $this->person($browser);
        $this->insertRecord('tblPartnerTeamMembers', [
            'partnerID' => $partnerID, 'userID' => $user['userID'], 'role' => $role, 'status' => 'active',
        ]);
        return $user;
    }

    private function loads(string $path, string $browser, string $contains = ''): string
    {
        $page = $this->http('GET', $path, browser: $browser);
        $this->assertSame(200, $page['status'], $page['body']);
        $this->assertStringEndsWith('</html>', rtrim($page['body']));
        $this->assertDoesNotMatchRegularExpression('/(Fatal error|Warning|Notice|Deprecated)(<\/b>)?: /', $page['body']);
        $this->assertStringContainsString($contains, $page['body']);
        return $page['body'];
    }

    public function testApplying(): void
    {
        $signedOut = $this->http('GET', '/partners/register', browser: 'nobody');
        $this->assertStringStartsWith('/login', $signedOut['location']);

        $owner = $this->person('one');
        $this->loads('/partners/register', 'one', 'csrf_token');

        $this->assertSame(403, $this->apply('one', ['csrf_token' => 'wrong'])['status']);
        $this->assertStringContainsString('http or https', $this->apply('one', ['website' => 'javascript://x'])['body']);
        $this->assertSame(0, (int) $this->value('SELECT COUNT(*) FROM tblPartners'));

        $this->assertStringContainsString('pending admin approval', $this->apply('one')['body']);
        $partnerID = $this->partnerOf($owner['userID']);
        $this->assertSame(
            ['partnerName' => 'Acme <Ltd>', 'accountTier' => 'free', 'status' => 'pending'],
            $this->sql('SELECT partnerName, accountTier, status FROM tblPartners WHERE partnerID = ?', [$partnerID])[0]
        );
        $this->assertSame(
            ['role' => 'root-admin', 'isRootAdmin' => 1, 'status' => 'active'],
            $this->sql('SELECT role, isRootAdmin, status FROM tblPartnerTeamMembers WHERE userID = ?', [$owner['userID']])[0]
        );

        $this->assertStringContainsString('waiting for approval', $this->apply('one', ['email' => 'two@example.com'])['body']);
        $this->person('two');
        $this->assertStringContainsString('already exists', $this->apply('two')['body']);
        $this->person('three', ['emailVerified' => 0]);
        $this->assertStringNotContainsString('pending admin approval',
            $this->apply('three', ['email' => 'three@example.com'])['body']);
        $this->assertSame(1, (int) $this->value('SELECT COUNT(*) FROM tblPartners'));
    }

    public function testAnApplicantHasNoPartnerPowersUntilApproved(): void
    {
        $owner = $this->person('one');
        $this->apply('one');
        $partnerID = $this->partnerOf($owner['userID']);

        $this->loads('/partners/dashboard', 'one', 'Account Pending Approval');
        $this->assertSame(403, $this->http('GET', "/partners/api-keys?partner={$partnerID}")['status']);
        foreach (['index', 'team', 'oauth-clients'] as $page) {
            $answer = $this->http('GET', "/partners/admin/{$page}?partner={$partnerID}");
            $this->assertSame('/partners/register.php', $answer['location'], $page);
        }
        $this->assertSame(403, $this->http('GET', '/admin/api/tier-actions?action=get_tiers')['status']);
        $invite = $this->team('one', ['action' => 'invite', 'partnerID' => $partnerID,
            'email' => 'x@example.com', 'role' => 'developer']);
        $this->assertSame(400, $invite['status'], $invite['body']);
        $this->assertSame(0, (int) $this->value('SELECT COUNT(*) FROM tblTeamInvitations'));

        $this->adminDo('approve', $partnerID);
        $this->loads("/partners/admin/index?partner={$partnerID}", 'one', 'Acme &lt;Ltd&gt;');
        $this->loads("/partners/admin/team?partner={$partnerID}", 'one', 'Team Members');
    }

    public function testAdminChangesTheTier(): void
    {
        [, $partnerID] = $this->approved('one', 'a@example.com');
        $this->assertStringContainsString('Tier updated',
            $this->adminDo('change_tier', $partnerID, ['tier' => 'premium'])['body']);
        $this->assertSame('premium', $this->value('SELECT accountTier FROM tblPartners WHERE partnerID = ?', [$partnerID]));
        $this->assertStringContainsString('Unknown tier',
            $this->adminDo('change_tier', $partnerID, ['tier' => 'gold'])['body']);
        $this->assertSame(403, $this->adminDo('change_tier', $partnerID, ['tier' => 'free', 'csrf_token' => 'no'])['status']);
        $this->assertSame('premium', $this->value('SELECT accountTier FROM tblPartners WHERE partnerID = ?', [$partnerID]));
        $this->loads('/admin/partners/list', 'boss', 'PREMIUM');
        $this->loads('/partners/dashboard', 'one', 'Premium');
    }

    public function testApiKeys(): void
    {
        [, $one] = $this->approved('one', 'a@example.com');
        [, $two] = $this->approved('two', 'b@example.com');
        $this->loads("/partners/api-keys?partner={$one}", 'one', 'No API keys yet');

        $fields = ['action' => 'generate', 'key_name' => 'Build', 'environment' => 'test', 'expires_days' => '30'];
        $this->assertSame(403, $this->post("/partners/api-keys?partner={$one}", ['csrf_token' => 'no'] + $fields)['status']);
        $made = $this->post("/partners/api-keys?partner={$one}", $fields);
        $this->assertSame(1, preg_match('/value="(sk_test_[A-Za-z0-9_-]+)"/', $made['body'], $m), $made['body']);
        $keyID = (int) $this->value('SELECT keyID FROM tblAPIKeys WHERE partnerID = ? AND keyHash = ?',
            [$one, hash('sha256', $m[1])]);
        $this->assertGreaterThan(0, $keyID);
        $this->loads("/partners/api-keys?partner={$one}", 'one', 'Build');

        // Another partner's owner can neither see nor revoke it
        $this->assertSame(403, $this->http('GET', "/partners/api-keys?partner={$one}", browser: 'two')['status']);
        $this->assertSame(403, $this->post("/partners/api-keys?partner={$one}",
            ['action' => 'revoke', 'key_id' => $keyID], 'two')['status']);
        $this->assertStringContainsString('could not be revoked', $this->post("/partners/api-keys?partner={$two}",
            ['action' => 'revoke', 'key_id' => $keyID], 'two')['body']);
        $this->assertSame(1, (int) $this->value('SELECT isActive FROM tblAPIKeys WHERE keyID = ?', [$keyID]));

        foreach (['support', 'finance'] as $role) {
            $this->member($one, $role, $role);
            $this->assertSame(403, $this->http('GET', "/partners/api-keys?partner={$one}", browser: $role)['status'], $role);
            $this->assertStringNotContainsString('Manage API Keys', $this->loads('/partners/dashboard', $role));
        }

        $this->insertRecord('tblAPIKeyUsage', ['keyID' => $keyID, 'endpoint' => '/v1/me', 'httpMethod' => 'GET',
            'statusCode' => 200, 'responseTime' => 12]);
        $this->loads("/partners/dashboard?partner={$one}", 'one', '/v1/me');
        // A partner that is not yours is never shown
        $this->assertStringNotContainsString('/v1/me', $this->loads("/partners/dashboard?partner={$one}", 'two'));

        $this->assertStringContainsString('API key revoked', $this->post("/partners/api-keys?partner={$one}",
            ['action' => 'revoke', 'key_id' => $keyID])['body']);
        $this->assertSame(0, (int) $this->value('SELECT isActive FROM tblAPIKeys WHERE keyID = ?', [$keyID]));
    }

    public function testASuspendedPartnersKeyStops(): void
    {
        [, $partnerID] = $this->approved('one', 'a@example.com');
        $made = $this->post("/partners/api-keys?partner={$partnerID}",
            ['action' => 'generate', 'key_name' => 'K', 'environment' => 'live', 'expires_days' => '365']);
        preg_match('/value="(sk_live_[A-Za-z0-9_-]+)"/', $made['body'], $m);
        $driver = self::$web . '/public_html/key_driver.php';
        file_put_contents($driver, '<?php require_once dirname(__DIR__) . "/_config/config.php";'
            . ' require_once dirname(__DIR__) . "/_backend/APIKeyManager.php";'
            . ' echo (new APIKeyManager(Database::getInstance()))->validateKey($_GET["k"]) ? "ok" : "no";');

        $this->assertSame('ok', $this->http('GET', "/key_driver?k={$m[1]}", browser: 'k')['body']);
        $this->adminDo('suspend', $partnerID);
        $this->assertSame('no', $this->http('GET', "/key_driver?k={$m[1]}", browser: 'k')['body']);
        $this->assertSame(403, $this->http('GET', "/partners/api-keys?partner={$partnerID}")['status']);

        // The usage API says the same, however the key is sent
        $this->approved('two', 'b@example.com');
        $twoID = $this->partnerOf((int) $this->value("SELECT userID FROM tblPartnerTeamMembers
            ORDER BY partnerID DESC LIMIT 1"));
        $other = $this->post("/partners/api-keys?partner={$twoID}",
            ['action' => 'generate', 'key_name' => 'K2', 'environment' => 'live', 'expires_days' => '365'], 'two');
        preg_match('/value="(sk_live_[A-Za-z0-9_-]+)"/', $other['body'], $active);
        $this->assertSame(401, $this->usage('', ["X-API-Key: {$m[1]}"]));
        $this->assertSame(401, $this->usage("?api_key={$m[1]}", ["Authorization: Bearer {$active[1]}"]));
        $this->assertNotSame(401, $this->usage('', ["X-API-Key: {$active[1]}"]));

        // And the list offers the way back
        $list = $this->loads('/admin/partners/list', 'boss', 'Reinstate');
        $this->assertStringContainsString('value="approve"', $list);
        $this->adminDo('approve', $partnerID);
        $this->assertSame('ok', $this->http('GET', "/key_driver?k={$m[1]}", browser: 'k')['body']);
    }

    private function usage(string $query, array $headers): int
    {
        return $this->http('POST', "/api/v1/usage/record{$query}", '{}',
            array_merge(['Content-Type: application/json'], $headers), 'usage')['status'];
    }

    public function testEveryStatusButActiveCanBeMadeActive(): void
    {
        [, $partnerID] = $this->approved('one', 'a@example.com');
        $this->assertStringNotContainsString('value="approve"', $this->loads('/admin/partners/list', 'boss'));
        foreach (['pending' => 'Approve', 'suspended' => 'Reinstate', 'rejected' => 'Reinstate'] as $status => $label) {
            $this->sql('UPDATE tblPartners SET status = ? WHERE partnerID = ?', [$status, $partnerID]);
            $list = $this->loads('/admin/partners/list', 'boss', 'value="approve"');
            $this->assertMatchesRegularExpression("#</i>{$label}\s*</button>#", $list, $status);
        }
    }

    public function testRulesAboutWhoMayActForAPartner(): void
    {
        [, $partnerID] = $this->approved('one', 'a@example.com');
        [, $other] = $this->approved('two', 'b@example.com');
        $this->member($partnerID, 'dev', 'developer');
        $this->member($partnerID, 'adm', 'admin');

        // Only the invited address can use an invitation link
        $this->assertTrue($this->team('one', ['action' => 'invite', 'partnerID' => $partnerID,
            'email' => 'invited@example.com', 'role' => 'admin'])['json']['success'] ?? false);
        $token = $this->invitationToken('invited@example.com');
        $stranger = $this->person('stranger');
        $this->assertStringContainsString('This invitation was sent to', $this->post(
            "/partners/accept-invite?token={$token}", ['accept' => '1'], 'stranger')['body']);
        $this->assertSame(0, $this->partnerOf($stranger['userID']));

        // Feature switches: the partner's own administrators only
        $featureID = (int) $this->value('SELECT featureID FROM tblFeatureToggles
            WHERE canPartnersToggle = 1 AND isEnabledGlobally = 1 LIMIT 1');
        foreach (['dev', 'two'] as $browser) {
            $token = $this->http('GET', '/__csrf', browser: $browser)['body'];
            $this->http('POST', '/partners/api/partner-feature-actions', (string) json_encode([
                'action' => 'toggle_feature', 'partnerID' => $partnerID, 'featureID' => $featureID,
                'enabled' => false, 'csrf_token' => $token,
            ]), ['Content-Type: application/json'], $browser);
        }
        $this->assertSame(0, (int) $this->value('SELECT COUNT(*) FROM tblPartnerFeatures'));

        // The admin-only interfaces: by role, not by mere membership
        $tiers = '/admin/api/tier-actions?action=get_tiers';
        $this->assertSame(403, $this->http('GET', $tiers, browser: 'dev')['status']);
        $this->assertNotSame(403, $this->http('GET', $tiers, browser: 'adm')['status']);
    }

    public function testASuspendedPartnersOwnerCannotManageOAuthClients(): void
    {
        [, $partnerID] = $this->approved('one', 'a@example.com');
        $list = "/partners/api/oauth-client-actions?action=list_clients&partnerID={$partnerID}";
        $this->assertSame(200, $this->http('GET', $list)['status']);
        foreach (['pending', 'suspended', 'rejected'] as $status) {
            $this->sql('UPDATE tblPartners SET status = ? WHERE partnerID = ?', [$status, $partnerID]);
            $this->assertSame(403, $this->http('GET', $list)['status'], $status);
        }
    }

    public function testTheInvitationLinkDoesNotComeFromTheRequest(): void
    {
        [, $partnerID] = $this->approved('one', 'a@example.com');
        $this->setting('site.url', 'https://configured.example');
        $token = $this->http('GET', '/__csrf')['body'];
        $answer = $this->http('POST', '/partners/api/team-actions', (string) json_encode([
            'action' => 'invite', 'partnerID' => $partnerID, 'email' => 'h@example.com', 'role' => 'developer',
            'csrf_token' => $token,
        ]), ['Content-Type: application/json', 'Host: elsewhere.example', 'X-Forwarded-Host: elsewhere.example']);
        $this->assertTrue(json_decode($answer['body'], true)['success'] ?? false, $answer['body']);
        $mail = (string) $this->value("SELECT CONCAT(bodyText, bodyHtml) FROM tblEmailQueue
            WHERE recipientEmail = 'h@example.com'");
        $this->assertStringContainsString('https://configured.example/partners/accept-invite?token=', $mail);
        $this->assertStringNotContainsString('elsewhere.example', $mail);
    }

    public function testPagesForAPartnersAdministrators(): void
    {
        [, $partnerID] = $this->approved('one', 'a@example.com');
        $discountID = $this->insertRecord('tblDiscountCodes', ['partnerID' => $partnerID, 'code' => 'PARTNERTEN',
            'discountValue' => 10, 'validUntil' => '2099-01-01 00:00:00']);

        $this->loads("/partners/admin/discounts?partner={$partnerID}", 'one', 'cannot be created or changed here yet');
        foreach (["get_discounts", "get_discount&codeID={$discountID}", "get_assignments&codeID={$discountID}"] as $get) {
            $answer = $this->http('GET', "/partners/api/discount-actions?action={$get}&partnerID={$partnerID}");
            $this->assertTrue(json_decode($answer['body'], true)['success'] ?? false, $answer['body']);
        }
        $token = $this->http('GET', '/__csrf')['body'];
        $made = $this->http('POST', '/partners/api/discount-actions', (string) json_encode(['action' => 'create_discount',
            'partnerID' => $partnerID, 'code' => 'FREE', 'csrf_token' => $token]), ['Content-Type: application/json']);
        $this->assertSame(503, $made['status'], $made['body']);

        $saved = $this->http('POST', '/partners/api/earnings-actions', (string) json_encode([
            'action' => 'save_payout_preferences', 'partnerID' => $partnerID, 'payoutEmail' => 'pay@example.com',
            'payoutMethod' => 'bank_transfer', 'csrf_token' => $this->http('GET', '/__csrf')['body']]),
            ['Content-Type: application/json']);
        $this->assertTrue(json_decode($saved['body'], true)['success'] ?? false, $saved['body']);
        $this->assertSame('bank_transfer', $this->value('SELECT payoutMethod FROM tblPartners WHERE partnerID = ?', [$partnerID]));

        $this->assertStringNotContainsString('No description available',
            $this->loads("/partners/admin/features?partner={$partnerID}", 'one'));

        $home = $this->loads("/partners/admin/index?partner={$partnerID}", 'one');
        preg_match_all('/<a href="([^"#]+)"/', $home, $links);
        foreach ($links[1] as $link) {
            $path = str_starts_with($link, '../') ? '/partners/' . substr($link, 3) : "/partners/admin/{$link}";
            $this->assertNotSame(404, $this->http('GET', str_replace('.php', '', $path))['status'], $link);
        }
    }

    private function invitationToken(string $email): string
    {
        $body = (string) $this->value('SELECT bodyText FROM tblEmailQueue WHERE recipientEmail = ?
            ORDER BY emailID DESC LIMIT 1', [$email]);
        $this->assertSame(1, preg_match('#/partners/accept-invite\?token=([0-9a-f]{64})#', $body, $m), $body);
        return $m[1];
    }

    public function testInviteAcceptRemove(): void
    {
        [, $partnerID] = $this->approved('one', 'a@example.com');
        [, $other] = $this->approved('two', 'b@example.com');
        $invite = ['action' => 'invite', 'partnerID' => $partnerID, 'email' => "o'new@example.com", 'role' => 'developer'];

        $this->assertSame(403, $this->team('one', $invite, 'wrong')['status']);
        $this->assertSame(400, $this->team('two', $invite)['status']);
        $sent = $this->team('one', $invite);
        $this->assertTrue($sent['json']['success'] ?? false, $sent['body']);
        $this->assertArrayNotHasKey('inviteLink', $sent['json']);
        $this->loads("/partners/admin/team?partner={$partnerID}", 'one', 'o&#039;new@example.com');
        $token = $this->invitationToken("o'new@example.com");

        // An address nobody has confirmed cannot accept
        $joiner = $this->person('new', ['email' => "o'new@example.com", 'emailVerified' => 0]);
        $this->post("/partners/accept-invite?token={$token}", ['accept' => '1'], 'new');
        $this->assertSame(0, $this->partnerOf($joiner['userID']));
        $this->sql('UPDATE tblUsers SET emailVerified = 1 WHERE userID = ?', [$joiner['userID']]);
        $this->login($joiner['userID'], 'new');
        $this->assertStringContainsString('Welcome', $this->post("/partners/accept-invite?token={$token}",
            ['accept' => '1'], 'new')['body']);
        $this->loads("/partners/dashboard?partner={$partnerID}", 'new', 'Acme &lt;Ltd&gt;');
        $this->loads("/partners/admin/team?partner={$partnerID}", 'one', "o&#039;new@example.com");
        // A developer may not run the team
        $this->assertSame(400, $this->team('new', ['email' => 'y@example.com'] + $invite)['status']);

        $memberID = (int) $this->value('SELECT memberID FROM tblPartnerTeamMembers WHERE userID = ?', [$joiner['userID']]);
        foreach (['update_role', 'remove'] as $action) {
            $this->assertSame(400, $this->team('two', ['action' => $action, 'memberID' => $memberID,
                'role' => 'admin'])['status'], $action);
        }
        $done = $this->team('one', ['action' => 'update_role', 'memberID' => $memberID, 'role' => 'admin']);
        $this->assertTrue($done['json']['success'] ?? false, $done['body']);

        // Invitations the member sent are withdrawn with them
        $this->assertTrue($this->team('new', ['email' => 'z@example.com'] + $invite)['json']['success'] ?? false);
        $done = $this->team('one', ['action' => 'remove', 'memberID' => $memberID]);
        $this->assertTrue($done['json']['success'] ?? false, $done['body']);
        $this->assertSame('removed', $this->value('SELECT status FROM tblPartnerTeamMembers WHERE memberID = ?', [$memberID]));
        $this->assertSame('revoked', $this->value("SELECT status FROM tblTeamInvitations WHERE email = 'z@example.com'"));

        // Withdrawing
        $this->assertTrue($this->team('one', ['email' => 'w@example.com'] + $invite)['json']['success'] ?? false);
        $id = (int) $this->value("SELECT invitationID FROM tblTeamInvitations WHERE email = 'w@example.com'");
        $this->assertSame(400, $this->team('two', ['action' => 'revoke', 'invitationID' => $id])['status']);
        $done = $this->team('one', ['action' => 'revoke', 'invitationID' => $id]);
        $this->assertTrue($done['json']['success'] ?? false, $done['body']);
        $this->assertSame('revoked', $this->value('SELECT status FROM tblTeamInvitations WHERE invitationID = ?', [$id]));
    }

    public function testTurningAFeatureOff(): void
    {
        [, $partnerID] = $this->approved('one', 'a@example.com');
        $featureID = (int) $this->value('SELECT featureID FROM tblFeatureToggles
            WHERE canPartnersToggle = 1 AND isEnabledGlobally = 1 LIMIT 1');
        $this->assertGreaterThan(0, $featureID);
        $token = $this->http('GET', '/__csrf')['body'];
        $answer = $this->http('POST', '/partners/api/partner-feature-actions', (string) json_encode([
            'action' => 'toggle_feature', 'partnerID' => $partnerID, 'featureID' => $featureID,
            'enabled' => false, 'csrf_token' => $token,
        ]), ['Content-Type: application/json']);
        $this->assertTrue(json_decode($answer['body'], true)['success'] ?? false, $answer['body']);
        $this->assertSame(0, (int) $this->value('SELECT isEnabled FROM tblPartnerFeatures WHERE partnerID = ?', [$partnerID]));
    }
}
