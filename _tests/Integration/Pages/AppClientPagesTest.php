<?php
/**
 * 🧪 Which apps share a user ID, as set through the two client pages.
 *
 * @package SIGNula\Tests\Integration\Pages
 */

namespace SIGNula\Tests\Integration\Pages;

require_once __DIR__ . '/PageTestCase.php';

requireSource('private_html/auth/OAuthClientManager.php');

class AppClientPagesTest extends PageTestCase
{
    private function client(string $name): ?array
    {
        $rows = $this->sql("SELECT * FROM tblOAuthClients WHERE clientName = ?", [$name]);
        return $rows ? $rows[0] : null;
    }

    private function subject(string $name): string
    {
        return \OAuthClientManager::computeSubject(4242, $this->client($name));
    }

    public function testAdminPageJoinsAPhoneAppToItsWebApp(): void
    {
        $admin = $this->user(['isSuperAdmin' => 1]);
        $this->login((int) $admin['userID']);
        $run = bin2hex(random_bytes(4));
        $register = fn (string $name, string $uri, array $more = []) => $this->post('/admin/oauth-clients', [
            'action' => 'register', 'client_name' => $name, 'client_type' => 'public', 'redirect_live' => $uri,
        ] + $more);

        $register("Web {$run}", "https://{$run}.example.com/cb");
        $this->assertNotNull($this->client("Web {$run}"));
        $before = $this->subject("Web {$run}");

        $page = $this->http('GET', '/admin/oauth-clients')['body'];
        $this->assertStringContainsString('name="same_app_as"', $page);
        $register("Phone {$run}", "com.example.p{$run}:/cb", ['same_app_as' => $this->client("Web {$run}")['clientID']]);

        $this->assertSame($before, $this->subject("Phone {$run}"));
        $this->assertSame($before, $this->subject("Web {$run}"));
        $this->assertStringContainsString("Same user IDs as: Web {$run}", $this->http('GET', '/admin/oauth-clients')['body']);
    }

    public function testAnAppCanBeRegisteredAsNotFirstParty(): void
    {
        $this->login((int) $this->user(['isSuperAdmin' => 1])['userID']);
        $run = bin2hex(random_bytes(4));
        $register = fn (string $name, array $more) => $this->post('/admin/oauth-clients', [
            'action' => 'register', 'client_name' => $name, 'client_type' => 'public',
            'redirect_live' => 'https://' . md5($name) . '.example.com/cb',
        ] + $more);

        $this->assertMatchesRegularExpression('/name="is_first_party" value="1" id="fp_new" checked/',
            $this->http('GET', '/admin/oauth-clients')['body']);
        $register("Ours {$run}", ['is_first_party' => '1']);
        $register("Theirs {$run}", []); // the box unticked

        $this->assertSame(1, (int) $this->client("Ours {$run}")['isFirstParty']);
        $this->assertSame(0, (int) $this->client("Theirs {$run}")['isFirstParty']);
    }

    public function testAPartnerAdministratorCannotChooseSectorPublicOrGrouping(): void
    {
        $run = bin2hex(random_bytes(4));
        $partnerID = (int) $this->insertRecord('tblPartners', [
            'partnerName' => "P {$run}", 'partnerEmail' => "{$run}@example.test", 'accountTier' => 'premium',
        ]);
        $member = $this->user();
        $this->insertRecord('tblPartnerTeamMembers', [
            'partnerID' => $partnerID, 'userID' => $member['userID'], 'role' => 'admin', 'status' => 'active',
        ]);
        $this->login((int) $member['userID']);
        $register = fn (string $name, array $more = []) => $this->post("/partners/admin/oauth-clients?partner={$partnerID}", [
            'action' => 'register', 'client_name' => $name, 'client_type' => 'public',
            'redirect_uris' => 'https://shared.example.com/cb',
        ] + $more);

        $register("First {$run}");
        $first = $this->client("First {$run}");
        $this->assertNotNull($first);
        $this->assertNull($first['sectorIdentifier'], 'the redirect host does not group apps');

        $page = $this->http('GET', "/partners/admin/oauth-clients?partner={$partnerID}")['body'];
        foreach (['name="sector_identifier"', 'name="subject_type"', 'name="same_app_as"'] as $field) {
            $this->assertStringNotContainsString($field, $page);
        }
        foreach ([['sector_identifier' => 'other.example.com'], ['subject_type' => 'public'], ['same_app_as' => $first['clientID']]] as $i => $forged) {
            $this->assertSame(200, $register("Forged {$i} {$run}", $forged)['status']);
            $this->assertNull($this->client("Forged {$i} {$run}"), json_encode($forged));
        }
    }
}
