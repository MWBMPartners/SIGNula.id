<?php
/**
 * 🎟️ Which plan a partner is on, and what it allows
 *
 * Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
 *
 * @package SIGNula\Tests\Integration\Billing
 */

namespace SIGNula\Tests\Integration\Billing;

use Database;
use Entitlements;
use SIGNula\Tests\DatabaseTestCase;

requireSource('_config/database.php');
requireSource('private_html/utils/ActivityLogger.php');
requireSource('private_html/api/RateLimitMiddleware.php');
requireSource('private_html/api/APIKeyManager.php');
requireSource('private_html/auth/OAuthClientManager.php');
require_once PROJECT_ROOT . '/web/private_html/billing/Entitlements.php';

class EntitlementsPlanTest extends DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Database::beginTransaction(); // nothing here outlives the test
        setTestSetting('entitlements.enforcement_enabled', true);
        setTestSetting('entitlements.log_only', false);
    }

    protected function tearDown(): void
    {
        Database::rollback();
        parent::tearDown();
    }

    private function user(): int
    {
        $name = 'ent' . bin2hex(random_bytes(6));
        Database::query(
            "INSERT INTO tblUsers (userUUID, username, email, passwordHash, displayName) VALUES (UUID(), ?, ?, 'x', 'Olive Owner')",
            [$name, $name . '@example.test'],
            'ss'
        );

        return (int) Database::getLastInsertId();
    }

    /** @return array{int,int} a partner and its owner */
    private function partner(string $given = 'free'): array
    {
        $owner = $this->user();
        Database::query(
            "INSERT INTO tblPartners (partnerName, partnerEmail, contactName, accountTier, status) VALUES ('Ent', ?, 'E', ?, 'active')",
            [$owner . '@example.test', $given],
            'ss'
        );
        $partnerID = (int) Database::getLastInsertId();
        $this->member($partnerID, $owner, 1);

        return [$partnerID, $owner];
    }

    private function member(int $partnerID, int $userID, int $isOwner = 0): void
    {
        Database::query(
            "INSERT INTO tblPartnerTeamMembers (partnerID, userID, isRootAdmin, status) VALUES (?, ?, ?, 'active')",
            [$partnerID, $userID, $isOwner],
            'iii'
        );
    }

    private function plan(int $userID, string $slug, string $status = 'active', int $autoRenew = 1, int $daysLeft = 20): void
    {
        Database::query(
            "INSERT INTO tblSubscriptions (userID, tierID, subscriptionStatus, autoRenew, paymentMethod, startDate, currentPeriodStart, currentPeriodEnd)
             SELECT ?, tierID, ?, ?, 'manual', CURDATE() - INTERVAL 40 DAY, CURDATE() - INTERVAL 30 DAY, CURDATE() + INTERVAL ? DAY
               FROM tblSubscriptionTiers WHERE tierSlug = ?",
            [$userID, $status, $autoRenew, $daysLeft, $slug],
            'isiis'
        );
    }

    private function apps(int $partnerID): ?int
    {
        return Entitlements::partnerLimit($partnerID, Entitlements::APPS)['limit'];
    }

    public function testEachPlanAllowsWhatWasDecided(): void
    {
        $expected = [
            'free' => [2, 5, 1000], 'basic' => [5, 10, 10000],
            'premium' => [10, 25, 50000], 'pro' => [20, 50, 75000],
        ];
        foreach ($expected as $slug => [$apps, $team, $perHour]) {
            [$partnerID, $owner] = $this->partner();
            $slug === 'free' || $this->plan($owner, $slug);
            $this->assertSame($apps, $this->apps($partnerID), $slug);
            $this->assertSame($team, Entitlements::partnerLimit($partnerID, Entitlements::TEAM)['limit'], $slug);
            $this->assertSame($perHour, Entitlements::apiPlan($partnerID)['perHour'], $slug);
        }
        $tiers = array_column(Database::fetchAll('SELECT tierSlug, tierID FROM tblSubscriptionTiers'), 'tierID', 'tierSlug');
        $this->assertSame(
            ['10 registered apps', '25 team members', '50,000 API requests an hour', '1 year of activity history', 'E-mail support'],
            $this->wordsOf((int) $tiers['premium'])
        );
    }

    private function wordsOf(int $tierID): array
    {
        setTestSetting('logs.activity.retention_years_premium', '1');

        return Entitlements::words($tierID);
    }

    public function testOnlyARunningPlanCounts(): void
    {
        // status, renews, days left => apps allowed (5 Basic, 2 Free)
        foreach ([
            ['active', 1, 20, 5], ['trial', 1, 20, 5], ['past_due', 1, -7, 5], ['active', 1, -7, 5], ['active', 1, -8, 2],
            ['active', 0, 0, 5], ['active', 0, -1, 2], ['paused', 1, 20, 2], ['pending', 1, 20, 2],
            ['cancelled', 0, 20, 2], ['expired', 0, -30, 2],
        ] as [$status, $renews, $days, $allowed]) {
            [$partnerID, $owner] = $this->partner();
            $this->plan($owner, 'basic', $status, $renews, $days);
            $this->assertSame($allowed, $this->apps($partnerID), "{$status} {$renews} {$days}");
        }
    }

    public function testTheOwnersPlanCountsAndOtherPeoplesDoNot(): void
    {
        [$partnerID] = $this->partner();
        $developer = $this->user();
        $this->member($partnerID, $developer);
        $this->plan($developer, 'pro');
        $this->plan($this->user(), 'pro'); // a customer of theirs
        $this->assertSame(2, $this->apps($partnerID));
    }

    public function testTheMostGenerousPlanWins(): void
    {
        [$given] = $this->partner('basic');
        $this->assertSame(5, $this->apps($given));

        [$partnerID, $owner] = $this->partner('premium');
        $this->plan($owner, 'basic');
        $this->assertSame(10, $this->apps($partnerID));
        $this->plan($owner, 'pro');
        $this->assertSame(20, $this->apps($partnerID));

        [$unlimited] = $this->partner('enterprise');
        $this->assertNull($this->apps($unlimited));
    }

    public function testRefusesOnlyAtTheLimit(): void
    {
        [$partnerID, $owner] = $this->partner();
        foreach (range(1, 3) as $i) {
            $this->member($partnerID, $this->user());
        }
        $this->assertNull(Entitlements::refusal($partnerID, Entitlements::TEAM, $owner), '4 of 5');

        $this->member($partnerID, $other = $this->user());
        $this->assertSame(
            'Your Free plan includes 5 team members and you have 5. Your team keeps working. To add another, remove one or change plan.',
            Entitlements::refusal($partnerID, Entitlements::TEAM, $owner)
        );
        $this->assertStringEndsWith('Ask Olive Owner, who manages the plan.', Entitlements::refusal($partnerID, Entitlements::TEAM, $other));
    }

    public function testWatchingOnlyAndSwitchedOffRefuseNothing(): void
    {
        [$partnerID] = $this->partner();
        foreach (range(1, 4) as $i) {
            $this->member($partnerID, $this->user());
        }
        $count = static fn (): int => (int) Database::fetchOne(
            "SELECT COUNT(*) AS n FROM tblActivityLog WHERE activityType = 'entitlement_would_deny'")['n'];

        setTestSetting('entitlements.log_only', true);
        $before = $count();
        $this->assertNull(Entitlements::refusal($partnerID, Entitlements::TEAM));
        $this->assertSame($before + 1, $count());

        setTestSetting('entitlements.log_only', false);
        Database::query("UPDATE tblFeatureToggles SET isEnabledGlobally = 0 WHERE featureKey = 'entitlement_enforcement'");
        $this->assertNull(Entitlements::refusal($partnerID, Entitlements::TEAM));
        $this->assertFalse(Entitlements::enforcing());
    }

    public function testAPlanOnSaleWithNothingRecordedIsHeldToFree(): void
    {
        $slug = 'bare' . bin2hex(random_bytes(4));
        Database::query("INSERT INTO tblSubscriptionTiers (tierName, tierSlug, features, isActive) VALUES (?, ?, '[]', 1)",
            [$slug, $slug], 'ss');
        try {
            [$partnerID, $owner] = $this->partner();
            $this->plan($owner, $slug);
            $this->assertSame(2, $this->apps($partnerID));
            $this->assertSame(1000, Entitlements::apiPlan($partnerID)['perHour']);

            // off sale: as before, nothing recorded is no limit
            Database::query('UPDATE tblSubscriptionTiers SET isActive = 0 WHERE tierSlug = ?', [$slug], 's');
            $this->assertNull($this->apps($partnerID));
        } finally {
            Database::query('DELETE s FROM tblSubscriptions s JOIN tblSubscriptionTiers t ON t.tierID = s.tierID WHERE t.tierSlug = ?', [$slug], 's');
            Database::query('DELETE FROM tblSubscriptionTiers WHERE tierSlug = ?', [$slug], 's');
        }
    }

    public function testAMissingRowOrABrokenLookUpAllows(): void
    {
        [$partnerID] = $this->partner();
        Database::query('DELETE FROM tblPlanFeatures');
        $this->assertNull($this->apps($partnerID));
        $this->assertNull(Entitlements::refusal($partnerID, Entitlements::APPS));

        // no such limit: the count cannot be made
        $this->assertNull(Entitlements::refusal($partnerID, 'no.such.limit'));
    }

    public function testApiKeysRunAtThePlanOwnersSpeed(): void
    {
        [$partnerID, $owner] = $this->partner();
        $this->plan($owner, 'pro');
        $middleware = new \RateLimitMiddleware(\Database::getInstance());
        $tier = new \ReflectionMethod($middleware, 'planTier');
        $this->assertSame('pro', $tier->invoke($middleware, ['partnerID' => $partnerID, 'accountTier' => 'free']));

        // and the limiter asks it for a request made with a key
        $key = (new \APIKeyManager(Database::getInstance()))->generateKey($partnerID, 'Speed', 'test');
        $this->assertIsArray($key);
        $_SERVER['HTTP_X_API_KEY'] = $key['key'];
        try {
            $this->assertSame('pro', (new \ReflectionMethod($middleware, 'getTier'))->invoke($middleware, 'api_key'));
        } finally {
            unset($_SERVER['HTTP_X_API_KEY']);
        }
    }

    public function testOurOwnAppsAreRegisteredPastTheLimit(): void
    {
        Database::rollback(); // registering commits its own work
        setTestSetting('entitlements.log_only', false);
        [$partnerID] = $this->partner();
        $register = fn (array $opts): array|false => \OAuthClientManager::registerClient($partnerID, 'App', 'public',
            ['https://example.com/cb'], ['openid'], $opts);
        try {
            $this->assertIsArray($register([]));
            $this->assertIsArray($register([]));
            $this->assertFalse($register([]));
            $this->assertIsArray($register(['isFirstParty' => true]));
        } finally {
            foreach (['tblOAuthClients', 'tblPartnerTeamMembers', 'tblPartners'] as $table) {
                Database::query("DELETE FROM {$table} WHERE partnerID = ?", [$partnerID], 'i');
            }
            Database::beginTransaction(); // for tearDown
        }
    }

    public function testSaysWhatASmallerPlanMeans(): void
    {
        setTestSetting('logs.activity.retention_days_free', '30');
        setTestSetting('logs.activity.retention_years_pro', '2');
        [$partnerID, $owner] = $this->partner();
        $this->plan($owner, 'pro');
        foreach (range(1, 5) as $i) {
            $this->member($partnerID, $this->user());
        }
        $tiers = array_column(Database::fetchAll('SELECT tierSlug, tierID FROM tblSubscriptionTiers'), 'tierID', 'tierSlug');
        $lines = Entitlements::afterwards($owner, (int) $tiers['pro']);
        $this->assertSame([
            'Ent has 6 team members and the Free plan includes 5. They all keep working, but none can be added.',
            'API keys of Ent are then limited to 1,000 requests an hour. Slow down before then, or requests are refused.',
            'Activity history recorded while you paid for Pro is still kept for 2 years. History recorded afterwards is kept for 30 days.',
        ], $lines);
    }

    public function testGoingUpSaysNothingAboutOlderHistory(): void
    {
        setTestSetting('logs.activity.retention_days_basic', '90');
        setTestSetting('logs.activity.retention_years_pro', '2');
        [, $owner] = $this->partner();
        $tiers = array_column(Database::fetchAll('SELECT tierSlug, tierID FROM tblSubscriptionTiers'), 'tierID', 'tierSlug');
        $this->assertSame([], Entitlements::afterwards($owner, (int) $tiers['basic'], (int) $tiers['pro']));
    }

    /** Signing in, tokens, MFA, export and deletion must never ask about a plan */
    public function testOnlyThePlacesThatAddThingsAskAboutPlans(): void
    {
        $asks = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(PROJECT_ROOT . '/web'));
        foreach ($files as $file) {
            if ($file->getExtension() === 'php' && preg_match('/Entitlements::|Entitlements\.php/', (string) file_get_contents($file->getPathname()))) {
                $asks[] = substr($file->getPathname(), strlen(PROJECT_ROOT . '/web/'));
            }
        }
        sort($asks);
        $this->assertSame([
            'private_html/api/RateLimitMiddleware.php',
            'private_html/auth/OAuthClientManager.php',
            'private_html/payments/BillingSetup.php', // are they enforced, and recorded for each plan on sale
            'private_html/payments/PlanChanges.php',
            'private_html/payments/PlanNotices.php',
            'public_html/SIGNula.com/pricing.php', // words() only
            'public_html/admin/payments/tiers.php', // what the admin records for a plan
            'public_html/checkout/index.php', // words() only
            'public_html/partners/accept-invite.php',
            'public_html/partners/admin/index.php',
            'public_html/partners/admin/team.php',
            'public_html/partners/api/team-actions.php',
            'public_html/pricing/index.php', // words() only
            'public_html/settings/billing.php',
        ], $asks);
    }
}
