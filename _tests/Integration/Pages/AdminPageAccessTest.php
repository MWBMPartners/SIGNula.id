<?php
/**
 * 🧪 Platform admin pages are for global admins (isSuperAdmin) only; being on a
 * partner's team does not open them.
 *
 * @package SIGNula\Tests\Integration\Pages
 */

namespace SIGNula\Tests\Integration\Pages;

require_once __DIR__ . '/PageTestCase.php';

class AdminPageAccessTest extends PageTestCase
{
    private const PAGES = [
        '/admin/', '/admin/partners/list', '/admin/security/rate-limits', '/admin/system/health',
        '/admin/email-config', '/admin/email-dashboard', '/admin/email-webhooks',
    ];

    private int $partnerID = 0;

    protected function tearDown(): void
    {
        if ($this->partnerID) {
            $this->sql("DELETE FROM tblPartnerTeamMembers WHERE partnerID = ?", [$this->partnerID]);
            $this->sql("DELETE FROM tblPartners WHERE partnerID = ?", [$this->partnerID]);
            $this->partnerID = 0;
        }
        parent::tearDown();
    }

    private function signInPartnerOwner(): int
    {
        $user = $this->user();
        $this->partnerID = $this->insertRecord('tblPartners', [
            'partnerName' => 'Test partner', 'partnerEmail' => bin2hex(random_bytes(6)) . '@example.test',
        ]);
        $this->insertRecord('tblPartnerTeamMembers', [
            'partnerID' => $this->partnerID, 'userID' => $user['userID'],
            'role' => 'root-admin', 'isRootAdmin' => 1, 'status' => 'active',
        ]);
        $this->login($user['userID']);
        return (int) $user['userID'];
    }

    public function testPartnerTeamMemberIsRefused(): void
    {
        $this->signInPartnerOwner();

        foreach (self::PAGES as $page) {
            $this->assertSame(403, $this->http('GET', $page)['status'], $page);
        }
    }

    public function testGlobalAdminIsNotRefused(): void
    {
        $this->login($this->user(['isSuperAdmin' => 1])['userID']);

        foreach (self::PAGES as $page) {
            $this->assertNotSame(403, $this->http('GET', $page)['status'], $page);
        }
    }

    public function testOldMigrationPageChangesNothing(): void
    {
        $userID = $this->signInPartnerOwner();

        $response = $this->post('/admin/system/admin-migration', ['migrate' => '1', 'users' => [$userID]]);

        $this->assertSame(302, $response['status']);
        $this->assertStringContainsString('/admin/users/', $response['location']);
        $this->assertSame(0, (int) $this->value("SELECT isSuperAdmin FROM tblUsers WHERE userID = ?", [$userID]));
        $this->assertSame(403, $this->http('GET', '/admin/users/')['status']);
    }
}
