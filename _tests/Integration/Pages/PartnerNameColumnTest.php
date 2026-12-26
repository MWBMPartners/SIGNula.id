<?php
/**
 * 🧪 Pages that asked tblPartners for a column it does not have
 * (companyName; the column is partnerName), seen on #170.
 *
 * @package SIGNula\Tests\Integration\Pages
 */

namespace SIGNula\Tests\Integration\Pages;

require_once __DIR__ . '/PageTestCase.php';

class PartnerNameColumnTest extends PageTestCase
{
    private const NAME = 'Zed & <Sons> Ltd';

    private int $partnerID = 0;
    private int $featureID = 0;
    private int $ownerID = 0;
    private int $otherID = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ownerID = (int) $this->user()['userID'];
        $this->otherID = (int) $this->user()['userID'];
        $this->partnerID = $this->insertRecord('tblPartners', [
            'partnerName' => self::NAME, 'partnerEmail' => bin2hex(random_bytes(6)) . '@example.test', 'status' => 'active',
        ]);
        foreach ([[$this->ownerID, 'root-admin', 1], [$this->otherID, 'admin', 0]] as [$userID, $role, $root]) {
            $this->insertRecord('tblPartnerTeamMembers', [
                'partnerID' => $this->partnerID, 'userID' => $userID, 'role' => $role,
                'isRootAdmin' => $root, 'status' => 'active',
            ]);
        }
    }

    protected function tearDown(): void
    {
        $this->sql("DELETE FROM tblPartnerFeatures WHERE partnerID = ?", [$this->partnerID]);
        $this->sql("DELETE FROM tblPartnerTeamMembers WHERE partnerID = ?", [$this->partnerID]);
        $this->sql("DELETE FROM tblPartners WHERE partnerID = ?", [$this->partnerID]);
        if ($this->featureID) {
            $this->sql("DELETE FROM tblFeatureToggles WHERE featureID = ?", [$this->featureID]);
        }
        parent::tearDown();
    }

    private function superAdmin(): void
    {
        $this->login((int) $this->user(['isSuperAdmin' => 1])['userID']);
    }

    private function json(string $path): array
    {
        $response = $this->http('GET', $path);
        $this->assertSame(200, $response['status'], $path . ': ' . substr($response['body'], 0, 300));
        $json = json_decode($response['body'], true);
        $this->assertTrue($json['success'] ?? false, $path . ': ' . substr($response['body'], 0, 300));
        return $json;
    }

    public function testViewDetailsOfAUser(): void
    {
        $this->sql("INSERT INTO tblActivityLog (userID, activityType, activityCategory, severity, description, success)
            VALUES (?, 'login', 'authentication', 'info', 'Signed in', 1)", [$this->ownerID]);
        $this->superAdmin();

        $details = $this->json("/admin/api/user-actions?action=get_user&userID={$this->ownerID}");

        // Other tests leave team rows behind for user numbers that get reused
        $this->assertContains(self::NAME, array_column($details['memberships'], 'companyName'));
        $this->assertContains('success', array_column($details['recentActivity'], 'activityResult'));
    }

    public function testFeatureOverrideLists(): void
    {
        $this->featureID = $this->insertRecord('tblFeatureToggles', [
            'featureKey' => 'test_' . bin2hex(random_bytes(4)), 'featureName' => 'Test feature',
        ]);
        $this->sql("INSERT INTO tblPartnerFeatures (partnerID, featureID, isEnabled) VALUES (?, ?, 0)",
            [$this->partnerID, $this->featureID]);
        $this->superAdmin();

        $overrides = $this->json("/admin/api/feature-actions?action=get_overrides&featureID={$this->featureID}");
        $this->assertSame(self::NAME, $overrides['overrides'][0]['companyName']);
        $all = $this->json("/admin/api/feature-actions?action=get_all_partners&featureID={$this->featureID}");
        $this->assertContains(self::NAME, array_column($all['partners'], 'companyName'));
    }

    public function testAdminPagesNameThePartner(): void
    {
        $this->superAdmin();

        $page = $this->http('GET', '/admin/partners/list');

        $this->assertSame(200, $page['status']);
        $this->assertStringContainsString(htmlspecialchars(self::NAME), $page['body']);
        $this->assertSame(200, $this->http('GET', '/admin/payments/tiers')['status']);
    }

    public function testOwnerPagesNameThePartner(): void
    {
        $this->login($this->ownerID);

        foreach (['transfer-ownership', 'usage-metrics'] as $name) {
            $page = $this->http('GET', "/partners/admin/{$name}?partner={$this->partnerID}");
            $this->assertSame(200, $page['status'], $name . ': ' . substr($page['body'], 0, 300));
            $this->assertStringContainsString(htmlspecialchars(self::NAME), $page['body'], $name);
        }
    }
}
