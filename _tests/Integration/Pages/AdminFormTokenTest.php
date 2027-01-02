<?php
/**
 * 🧪 Form token on ownership transfer, the admin partner list and the feature
 * and settings APIs; one active root admin where the database has no
 * root-admin triggers; lists in the address (#188).
 *
 * @package SIGNula\Tests\Integration\Pages
 */

namespace SIGNula\Tests\Integration\Pages;

require_once __DIR__ . '/PageTestCase.php';

class AdminFormTokenTest extends PageTestCase
{
    private const NAME = 'Token Test Ltd';

    private int $partnerID = 0;
    private int $ownerID = 0;
    private int $otherID = 0;
    private int $featureID = 0;
    private string $settingKey = '';

    /** @var array<string,string> triggers this test dropped, to put back */
    private array $dropped = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->ownerID = (int) $this->user()['userID'];
        $this->otherID = (int) $this->user()['userID'];
        $this->partnerID = $this->insertRecord('tblPartners', [
            'partnerName' => self::NAME, 'partnerEmail' => bin2hex(random_bytes(6)) . '@example.test', 'status' => 'active',
        ]);
        // Rows left by other tests for user numbers that are used again
        $this->sql("DELETE FROM tblPartnerTeamMembers WHERE userID IN (?, ?)", [$this->ownerID, $this->otherID]);
        $this->member($this->ownerID, 'root-admin', 1);
        $this->member($this->otherID, 'admin', 0);
    }

    protected function tearDown(): void
    {
        foreach ($this->dropped as $sql) {
            $this->db->query($sql);
        }
        $this->sql("DELETE FROM tblPartnerFeatures WHERE partnerID = ?", [$this->partnerID]);
        $this->sql("DELETE FROM tblPartnerTeamMembers WHERE partnerID = ?", [$this->partnerID]);
        $this->sql("DELETE FROM tblPartners WHERE partnerID = ?", [$this->partnerID]);
        $this->sql("DELETE FROM tblFeatureToggles WHERE featureID = ?", [$this->featureID]);
        $this->sql("DELETE FROM tblSettings WHERE settingKey = ?", [$this->settingKey]);
        parent::tearDown();
    }

    private function member(int $userID, string $role, int $root): void
    {
        $this->insertRecord('tblPartnerTeamMembers', [
            'partnerID' => $this->partnerID, 'userID' => $userID, 'role' => $role,
            'isRootAdmin' => $root, 'status' => 'active',
        ]);
    }

    /** As on a host that does not let the database user create triggers */
    private function dropTriggers(): void
    {
        foreach (['before_team_member_insert', 'before_team_member_update'] as $name) {
            if ($this->sql("SHOW TRIGGERS WHERE `Trigger` = '{$name}'")) {
                $this->dropped[$name] = $this->sql("SHOW CREATE TRIGGER {$name}")[0]['SQL Original Statement'];
                $this->db->query("DROP TRIGGER {$name}");
            }
        }
    }

    /** @return list<int> active root admins of the test partner */
    private function owners(): array
    {
        return array_map('intval', array_column($this->sql(
            "SELECT userID FROM tblPartnerTeamMembers WHERE partnerID = ? AND isRootAdmin = 1 AND status = 'active'",
            [$this->partnerID]), 'userID'));
    }

    private function transferFields(array $extra = []): array
    {
        return $extra + ['transfer' => '', 'newOwnerID' => (string) $this->otherID, 'confirmation' => self::NAME];
    }

    private function transferPath(): string
    {
        return "/partners/admin/transfer-ownership?partner={$this->partnerID}";
    }

    public function testTransferNeedsTheFormToken(): void
    {
        $this->dropTriggers();
        $this->login($this->ownerID);

        $page = $this->http('GET', $this->transferPath());
        $this->assertMatchesRegularExpression('/name="csrf_token" value="[0-9a-f]{32,}"/', $page['body']);

        foreach ([[], ['csrf_token' => 'wrong'], ['csrf_token' => ['a']]] as $token) {
            $refused = $this->http('POST', $this->transferPath(), $this->transferFields($token));
            $this->assertSame(403, $refused['status']);
            $this->assertSame([$this->ownerID], $this->owners());
        }

        preg_match('/name="csrf_token" value="([0-9a-f]+)"/', $page['body'], $m);
        $done = $this->http('POST', $this->transferPath(), $this->transferFields(['csrf_token' => $m[1]]));
        $this->assertStringContainsString('Ownership transferred successfully', $done['body']);
        $this->assertSame([$this->otherID], $this->owners());
    }

    public function testTransferToSomebodyOutsideTheTeamChangesNothing(): void
    {
        $this->dropTriggers();
        $this->login($this->ownerID);

        foreach (['999999999', $this->ownerID . 'abc', ['1']] as $newOwner) {
            $this->post($this->transferPath(), $this->transferFields(['newOwnerID' => $newOwner]));
            $this->assertSame([$this->ownerID], $this->owners());
        }
    }

    public function testTransferIsRefusedByTheTriggers(): void
    {
        if (!$this->sql("SHOW TRIGGERS WHERE `Trigger` = 'before_team_member_update'")) {
            $this->markTestSkipped('This database has no root-admin triggers');
        }
        $this->login($this->ownerID);

        $page = $this->post($this->transferPath(), $this->transferFields());

        $this->assertStringContainsString('Transfer failed', $page['body']);
        $this->assertSame([$this->ownerID], $this->owners());
    }

    public function testNewOwnerRemovedWhileTransferringLeavesTheOwner(): void
    {
        $this->dropTriggers();
        $this->login($this->ownerID);
        $token = $this->http('GET', '/__csrf')['body'];
        $cookies = (new \ReflectionProperty(PageTestCase::class, 'cookies'))->getValue($this)['one'];
        $curl = curl_init(self::$base . $this->transferPath());
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_USERAGENT => 'page-test',
            CURLOPT_COOKIE => implode('; ', array_map(fn ($k, $v) => "{$k}={$v}", array_keys($cookies), $cookies)),
            CURLOPT_POSTFIELDS => http_build_query($this->transferFields(['csrf_token' => $token])),
        ]);

        // The removal is made but not yet committed when the transfer arrives
        $this->db->begin_transaction();
        $this->sql("UPDATE tblPartnerTeamMembers SET status = 'removed' WHERE partnerID = ? AND userID = ?",
            [$this->partnerID, $this->otherID]);
        $multi = curl_multi_init();
        curl_multi_add_handle($multi, $curl);
        $until = microtime(true) + 2;
        do {
            curl_multi_exec($multi, $running);
            usleep(20000);
        } while (microtime(true) < $until);
        $this->assertSame(1, $running, 'The transfer should be waiting for the lock');
        $this->db->commit();
        do {
            curl_multi_exec($multi, $running);
            usleep(20000);
        } while ($running);

        $this->assertStringContainsString('not an active team member', (string) curl_multi_getcontent($curl));
        $this->assertSame([$this->ownerID], $this->owners());
    }

    public function testPartnerListNeedsTheFormToken(): void
    {
        $this->login((int) $this->user(['isSuperAdmin' => 1])['userID']);
        $this->sql("UPDATE tblPartners SET status = 'pending' WHERE partnerID = ?", [$this->partnerID]);
        $status = fn () => $this->value("SELECT status FROM tblPartners WHERE partnerID = ?", [$this->partnerID]);

        foreach (['approve' => 'active', 'suspend' => 'suspended'] as $action => $after) {
            $before = $status();
            $fields = ['action' => $action, 'partner_id' => (string) $this->partnerID];
            foreach ([$fields, $fields + ['csrf_token' => 'wrong']] as $post) {
                $this->assertSame(403, $this->http('POST', '/admin/partners/list', $post)['status']);
                $this->assertSame($before, $status(), $action);
            }
            $this->assertSame(200, $this->post('/admin/partners/list', $fields)['status']);
            $this->assertSame($after, $status(), $action);
        }
        $this->assertStringContainsString('name="csrf_token"', $this->http('GET', '/admin/partners/list')['body']);
    }

    /** @return array{int, array} */
    private function call(string $method, string $api, array $data, bool $token): array
    {
        $headers = ['Content-Type: application/json'];
        if ($token) {
            $headers[] = 'X-CSRF-Token: ' . $this->http('GET', '/__csrf')['body'];
        }
        $response = $this->http($method, "/admin/api/{$api}", json_encode($data), $headers);

        return [$response['status'], json_decode($response['body'], true) ?? []];
    }

    public function testSettingsApiNeedsTheTokenOnEveryChangingMethod(): void
    {
        $this->settingKey = 'test.token_' . bin2hex(random_bytes(4));
        $this->setting($this->settingKey, 'before');
        $id = (int) $this->value("SELECT settingID FROM tblSettings WHERE settingKey = ?", [$this->settingKey]);
        $value = fn () => $this->value("SELECT settingValue FROM tblSettings WHERE settingKey = ?", [$this->settingKey]);
        $this->login((int) $this->user(['isSuperAdmin' => 1])['userID']);

        $update = ['action' => 'update_setting', 'settingID' => $id, 'value' => 'after'];
        foreach (['POST', 'PUT', 'DELETE', 'PATCH'] as $method) {
            $this->assertSame(403, $this->call($method, 'settings-actions', $update, false)[0], $method);
            $delete = ['action' => 'delete_setting', 'settingID' => $id];
            $this->assertSame(403, $this->call($method, 'settings-actions', $delete, false)[0], $method);
            $this->assertSame('before', $value(), $method);
        }
        $this->assertSame(405, $this->http('GET', "/admin/api/settings-actions?action=delete_setting")['status']);

        [$status, $json] = $this->call('PUT', 'settings-actions', $update, true);
        $this->assertSame(200, $status);
        $this->assertTrue($json['success'] ?? false, json_encode($json));
        $this->assertSame('after', $value());
    }

    public function testFeatureApiNeedsTheTokenOnEveryChangingMethod(): void
    {
        $this->featureID = $this->insertRecord('tblFeatureToggles', [
            'featureKey' => 'test_' . bin2hex(random_bytes(4)), 'featureName' => 'Test feature',
        ]);
        $this->sql("INSERT INTO tblPartnerFeatures (partnerID, featureID, isEnabled) VALUES (?, ?, 0)",
            [$this->partnerID, $this->featureID]);
        $count = fn () => (int) $this->value("SELECT COUNT(*) FROM tblPartnerFeatures WHERE featureID = ?", [$this->featureID]);
        $this->login((int) $this->user(['isSuperAdmin' => 1])['userID']);

        $remove = ['action' => 'remove_partner_override', 'featureID' => $this->featureID, 'partnerID' => $this->partnerID];
        foreach (['POST', 'PUT', 'DELETE'] as $method) {
            $this->assertSame(403, $this->call($method, 'feature-actions', $remove, false)[0], $method);
            $this->assertSame(1, $count(), $method);
        }
        $this->assertSame(405, $this->http('GET', '/admin/api/feature-actions?action=toggle_global')['status']);

        $this->assertSame(200, $this->call('DELETE', 'feature-actions', $remove, true)[0]);
        $this->assertSame(0, $count());
    }

    public function testListsInTheAddressAreRefused(): void
    {
        $this->login((int) $this->user(['isSuperAdmin' => 1])['userID'], 'admin');
        $this->login($this->ownerID);

        $pages = ['transfer-ownership', 'index', 'team', 'tiers', 'earnings', 'usage-metrics', 'features',
            'payment-config', 'webhooks/index', 'discounts', 'credits', 'invoices'];
        foreach ($pages as $page) {
            $this->assertSame(400, $this->http('GET', "/partners/admin/{$page}?partner[]=")['status'], $page);
        }
        foreach (['settings-actions?action=list_settings&search[]=', 'settings-actions?action=get_setting&settingID[]=',
            'feature-actions?action=get_overrides&featureID[]='] as $query) {
            $this->assertSame(400, $this->http('GET', "/admin/api/{$query}", browser: 'admin')['status'], $query);
        }
    }
}
