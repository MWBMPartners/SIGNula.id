<?php
/**
 * 🧹 Which log rows are deleted, and which never are (#186)
 *
 * Fixed dates each side of every boundary, against a real database.
 *
 * Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
 *
 * @package SIGNula\Tests\Integration\Utils
 */

namespace SIGNula\Tests\Integration\Utils;

use Database;
use LogRetention;
use SIGNula\Tests\DatabaseTestCase;

requireSource('_config/database.php');
require_once PROJECT_ROOT . '/web/private_html/utils/LogRetention.php';

class LogRetentionTest extends DatabaseTestCase
{
    private const NOW = '2026-12-28 12:00:00';

    /** label => [a second older than the period (due), exactly the period old (kept)] */
    private const AGES = [
        'free'     => ['2026-11-28 11:59:59', '2026-11-28 12:00:00'],
        'basic'    => ['2026-09-29 11:59:59', '2026-09-29 12:00:00'],
        'year'     => ['2025-12-28 11:59:59', '2025-12-28 12:00:00'],
        'two'      => ['2024-12-28 11:59:59', '2024-12-28 12:00:00'],
        'security' => ['2019-12-28 11:59:59', '2019-12-28 12:00:00'],
    ];

    private const SETTINGS = [
        'logs.activity.retention_days_free'        => '30',
        'logs.activity.retention_days_basic'       => '90',
        'logs.activity.retention_years_premium'    => '1',
        'logs.activity.retention_years_pro'        => '2',
        'logs.activity.retention_years_enterprise' => '',
        'logs.security.retention_years'            => '7',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Database::beginTransaction(); // nothing here outlives the test
        Database::query('DELETE FROM tblActivityLog');
        Database::query('DELETE FROM tblSecurityAlerts');
        Database::query('DELETE FROM tblAPIKeyAudit');
        foreach (self::SETTINGS as $key => $value) {
            $this->setting($key, $value);
        }
    }

    protected function tearDown(): void
    {
        Database::rollback();
        parent::tearDown();
    }

    private function setting(string $key, ?string $value): void
    {
        Database::query('DELETE FROM tblSettings WHERE settingKey = ?', [$key], 's');
        if ($value !== null) {
            Database::query(
                "INSERT INTO tblSettings (settingKey, settingValue, settingType, settingCategory) VALUES (?, ?, 'string', 'system')",
                [$key, $value],
                'ss'
            );
        }
    }

    /** An account on a tier the users table cannot name (pro, business, platinum) */
    private function subscriber(string $tier): int
    {
        // other tests rewrite the tier list, so make sure this one is there
        Database::query("INSERT IGNORE INTO tblSubscriptionTiers (tierName, tierSlug, features) VALUES (?, ?, '[]')", [$tier, $tier], 'ss');
        $userID = $this->user('free');
        Database::query(
            "INSERT INTO tblSubscriptions (userID, tierID, subscriptionStatus, startDate, currentPeriodStart, currentPeriodEnd)
             SELECT ?, tierID, 'active', CURDATE() - INTERVAL 40 DAY, CURDATE() - INTERVAL 10 DAY, CURDATE() + INTERVAL 20 DAY
               FROM tblSubscriptionTiers WHERE tierSlug = ?",
            [$userID, $tier],
            'is'
        );

        return $userID;
    }

    private function user(string $tier): int
    {
        $name = 'ret' . bin2hex(random_bytes(6));
        Database::query(
            'INSERT INTO tblUsers (userUUID, username, email, passwordHash, accountTier) VALUES (UUID(), ?, ?, ?, ?)',
            [$name, $name . '@example.test', 'x', $tier],
            'ssss'
        );

        return (int) Database::getLastInsertId();
    }

    private function row(?int $userID, string $category, string $type, string $when, string $label): void
    {
        Database::query(
            'INSERT INTO tblActivityLog (userID, activityType, activityCategory, description, createdAt) VALUES (?, ?, ?, ?, ?)',
            [$userID, $type, $category, $label, $when],
            'issss'
        );
    }

    /** @return string[] */
    private function left(): array
    {
        $left = array_column(Database::fetchAll('SELECT description FROM tblActivityLog'), 'description');
        sort($left);

        return $left;
    }

    /** One row each side of the boundary; returns the label that must stay */
    private function pair(?int $userID, string $category, string $type, string $age, string $who): string
    {
        $this->row($userID, $category, $type, self::AGES[$age][0], "{$who} due");
        $this->row($userID, $category, $type, self::AGES[$age][1], "{$who} kept");

        return "{$who} kept";
    }

    public function testEachPlanAtItsBoundaryRunTwice(): void
    {
        $kept = [
            $this->pair($this->user('free'), 'account', 'profile_updated', 'free', 'free'),
            $this->pair($this->user('basic'), 'account', 'profile_updated', 'basic', 'basic'),
            $this->pair($this->user('premium'), 'account', 'avatar_uploaded', 'year', 'premium'),
            $this->pair($this->user('admin'), 'account', 'profile_updated', 'year', 'admin tier'),
            $this->pair(null, 'system', 'notification_cleanup', 'year', 'no person'),
            $this->pair($this->subscriber('pro'), 'account', 'profile_updated', 'two', 'pro'),
            $this->pair($this->subscriber('business'), 'account', 'profile_updated', 'two', 'business'),
            $this->pair($this->user('free'), 'api', 'usage_record_denied', 'security', 'key refused'),
            $this->pair(null, 'api', 'api_key_auth_failed', 'security', 'bad key'),
            $this->pair($this->user('free'), 'email', 'email_security_spam_detected', 'security', 'e-mail security'),
            $this->pair($this->user('free'), 'other', 'primary_account_changed', 'security', 'linked account'),
            $this->pair($this->user('free'), 'account', 'never_classified', 'security', 'unknown type'),
            $this->pair($this->user('free'), 'auth', 'login_success', 'security', 'sign-in'),
            $this->pair($this->user('free'), 'account', 'email_changed', 'security', 'e-mail change'),
            $this->pair(null, 'payment', 'paypal_order_captured', 'security', 'payment'),
        ];
        // sold as unlimited: nothing of theirs goes, sign-ins included
        $enterprise = $this->user('enterprise');
        $platinum = $this->subscriber('platinum');
        foreach ([$enterprise => 'enterprise', $platinum => 'platinum'] as $userID => $who) {
            $this->row($userID, 'account', 'profile_updated', '2001-01-01 00:00:00', "{$who} old");
            $this->row($userID, 'auth', 'login_success', '2001-01-01 00:00:00', "{$who} sign-in");
            array_push($kept, "{$who} old", "{$who} sign-in");
        }

        $first = LogRetention::database(self::NOW);
        sort($kept);
        $this->assertSame($kept, $this->left());
        $this->assertSame(['activity' => 7, 'security' => 8, 'alerts' => 0, 'keyAudit' => 0], $first);

        $this->assertSame(['activity' => 0, 'security' => 0, 'alerts' => 0, 'keyAudit' => 0], LogRetention::database(self::NOW));
        $this->assertSame($kept, $this->left());

        $this->setting('logs.activity.retention_years_enterprise', '8');
        $this->assertSame(['activity' => 2, 'security' => 2, 'alerts' => 0, 'keyAudit' => 0], LogRetention::database(self::NOW));
    }

    public function testEvidenceAndUnknownCategoriesAreNeverDeleted(): void
    {
        $user = $this->user('free');
        $kept = [];
        foreach ([
            ['privacy', 'consent_grant'], ['privacy', 'retention_policy_executed'], ['admin', 'tier_updated'],
            ['security', 'age_account_closed'], ['security', 'break_glass_recovery'], ['account', 'account_deletion_requested'],
            ['account', 'account_permanently_deleted'], ['account', 'data_export_completed'], ['other', 'cloud_export_initiated'],
            ['account', 'dsar_submitted'], ['security', 'parent_approved'], ['account', 'privacy_settings_updated'],
            ['other', 'api_access_revoked'], ['auth', 'oauth_access_revoked'], ['email', 'email_queue_cancel'],
            ['organization', 'member_removed'], ['organization', 'member_role_changed'],
        ] as [$category, $type]) {
            $this->row($user, $category, $type, '2001-01-01 00:00:00', $type);
            $kept[] = $type;
        }

        $this->assertSame(['activity' => 0, 'security' => 0, 'alerts' => 0, 'keyAudit' => 0], LogRetention::database(self::NOW));
        sort($kept);
        $this->assertSame($kept, $this->left());
    }

    public function testTheLongestOfSeveralPlansCounts(): void
    {
        $subscriber = $this->subscriber('premium');
        $member = $this->user('free');
        Database::query("INSERT INTO tblPartners (partnerName, partnerEmail, contactName, accountTier) VALUES ('Ret', ?, 'R', 'basic')", ['ret' . $member . '@example.test'], 's');
        Database::query(
            "INSERT INTO tblPartnerTeamMembers (partnerID, userID, status) VALUES (?, ?, 'active')",
            [(int) Database::getLastInsertId(), $member],
            'ii'
        );
        foreach ([$subscriber => 'subscriber', $member => 'team member'] as $userID => $who) {
            $this->row($userID, 'account', 'profile_updated', '2026-11-01 00:00:00', $who);
        }

        $this->assertSame(0, LogRetention::database(self::NOW)['activity']);
    }

    public function testAnEndedPlanStillCountsForThirtyDays(): void
    {
        foreach ([['expired', 30], ['cancelled', 30], ['expired', 31]] as $i => [$status, $days]) {
            $userID = $this->subscriber('pro');
            Database::query(
                'UPDATE tblSubscriptions SET subscriptionStatus = ?, endDate = CURDATE() - INTERVAL ? DAY WHERE userID = ?',
                [$status, $days, $userID],
                'sii'
            );
            $this->row($userID, 'account', 'profile_updated', self::AGES['year'][0], "{$status} {$days}");
        }

        $this->assertSame(1, LogRetention::database(self::NOW)['activity']);
        $this->assertSame(['cancelled 30', 'expired 30'], $this->left());
    }

    public function testAnEndedPlanWithNoEndDateCountsFromItsLastChange(): void
    {
        foreach ([30, 31] as $days) {
            $userID = $this->subscriber('pro');
            Database::query(
                "UPDATE tblSubscriptions SET subscriptionStatus = 'cancelled', endDate = NULL,
                        updatedAt = NOW() - INTERVAL ? DAY WHERE userID = ?",
                [$days, $userID],
                'ii'
            );
            $this->row($userID, 'account', 'profile_updated', self::AGES['year'][0], "changed {$days}");
        }

        $this->assertSame(1, LogRetention::database(self::NOW)['activity']);
        $this->assertSame(['changed 30'], $this->left());
    }

    public function testHistoryMadeWhilePayingIsKeptForThatPlansPeriod(): void
    {
        $userID = $this->subscriber('pro');
        Database::query(
            "UPDATE tblSubscriptions SET subscriptionStatus = 'cancelled', startDate = '2025-01-01',
                    endDate = '2026-03-31', currentPeriodEnd = '2026-03-31', updatedAt = '2026-03-31' WHERE userID = ?",
            [$userID],
            'i'
        );
        $this->row($userID, 'account', 'profile_updated', '2026-03-31 23:00:00', 'last paid day');
        $this->row($userID, 'account', 'profile_updated', '2026-04-01 00:00:00', 'after it ended');
        $this->row($userID, 'account', 'profile_updated', '2024-12-27 00:00:00', 'before it began');

        $this->assertSame(2, LogRetention::database(self::NOW)['activity']);
        $this->assertSame(['last paid day'], $this->left());

        // a refunded first period was not paid for
        Database::query("UPDATE tblSubscriptions SET currentPeriodStart = '2025-01-01', cancellationReason = ? WHERE userID = ?",
            [\SubscriptionRenewals::REFUNDED_REASON, $userID], 'si');
        $this->assertSame(1, LogRetention::database(self::NOW)['activity']);
    }

    public function testAChangeToASmallerPlanKeepsWhatWasRecordedBefore(): void
    {
        $userID = $this->subscriber('pro');
        Database::query("UPDATE tblSubscriptions SET startDate = '2025-01-01' WHERE userID = ?", [$userID], 'i');
        Database::query(
            "INSERT INTO tblPlanChanges (subscriptionID, userID, fromTierID, toTierID, fromCycle, toCycle, fromPrice, price,
                 currency, choiceID, effectiveAt, status, askedAt)
             SELECT s.subscriptionID, s.userID, s.tierID, b.tierID, 'monthly', 'monthly', 49.99, 9.99, 'GBP', 1,
                    '2026-03-31 00:00:00', 'applied', '2026-03-01 00:00:00'
               FROM tblSubscriptions s JOIN tblSubscriptionTiers b ON b.tierSlug = 'basic' WHERE s.userID = ?",
            [$userID],
            'i'
        );
        Database::query("UPDATE tblSubscriptions s JOIN tblSubscriptionTiers b ON b.tierSlug = 'basic' SET s.tierID = b.tierID WHERE s.userID = ?", [$userID], 'i');
        $this->row($userID, 'account', 'profile_updated', '2026-03-01 00:00:00', 'on pro');
        $this->row($userID, 'account', 'profile_updated', '2026-05-01 00:00:00', 'on basic');

        $this->assertSame(1, LogRetention::database(self::NOW)['activity']);
        $this->assertSame(['on pro'], $this->left());
    }

    public function testAPausedPlanKeepsOnlyWhatWasPaidFor(): void
    {
        $userID = $this->subscriber('pro');
        Database::query(
            "UPDATE tblSubscriptions SET subscriptionStatus = 'paused', startDate = '2025-01-01',
                    currentPeriodEnd = '2026-03-31' WHERE userID = ?",
            [$userID],
            'i'
        );
        $this->row($userID, 'account', 'profile_updated', '2026-03-01 00:00:00', 'paid');
        $this->row($userID, 'account', 'profile_updated', '2026-05-01 00:00:00', 'paused');

        $this->assertSame(1, LogRetention::database(self::NOW)['activity']);
        $this->assertSame(['paid'], $this->left());
    }

    public function testTheOwnersPlanCoversTheTeam(): void
    {
        $owner = $this->subscriber('pro');
        $member = $this->user('free');
        Database::query("INSERT INTO tblPartners (partnerName, partnerEmail, contactName) VALUES ('Ret', ?, 'R')", ['ret' . $member . '@example.test'], 's');
        $partnerID = (int) Database::getLastInsertId();
        foreach ([$owner => 1, $member => 0] as $userID => $isOwner) {
            Database::query(
                "INSERT INTO tblPartnerTeamMembers (partnerID, userID, isRootAdmin, status) VALUES (?, ?, ?, 'active')",
                [$partnerID, $userID, $isOwner],
                'iii'
            );
        }
        $this->row($member, 'account', 'profile_updated', self::AGES['year'][0], 'member');

        $this->assertSame(0, LogRetention::database(self::NOW)['activity']);
    }

    public function testSecurityAlertsAfterSevenYears(): void
    {
        foreach (self::AGES['security'] as $when) {
            Database::query(
                "INSERT INTO tblSecurityAlerts (alertType, description, createdAt) VALUES ('x', 'x', ?)",
                [$when],
                's'
            );
        }

        $this->assertSame(1, LogRetention::database(self::NOW)['alerts']);
        $this->assertSame(0, LogRetention::database(self::NOW)['alerts']);
    }

    public function testApiKeyAuditAfterSevenYearsAndNeverSooner(): void
    {
        $insert = static fn (string $when) => Database::query(
            "INSERT INTO tblAPIKeyAudit (action, performedAt) VALUES ('key_revoked', ?)",
            [$when],
            's'
        );
        $left = static fn (): array => array_column(
            Database::fetchAll('SELECT performedAt FROM tblAPIKeyAudit ORDER BY performedAt'), 'performedAt');
        foreach (self::AGES['security'] as $when) {
            $insert($when);
        }

        // a shorter period than the privacy page states deletes nothing
        $this->setting('logs.security.retention_years', '6');
        $this->assertSame(0, LogRetention::database(self::NOW)['keyAudit']);
        $this->assertCount(2, $left());

        $this->setting('logs.security.retention_years', '7');
        $this->assertSame(1, LogRetention::database(self::NOW)['keyAudit']);
        $this->assertSame([self::AGES['security'][1]], $left());
        $this->assertSame(0, LogRetention::database(self::NOW)['keyAudit']);
    }

    public function testMissingOrInvalidSettingsDeleteNothing(): void
    {
        $user = $this->user('free');
        $this->row($user, 'account', 'profile_updated', '2001-01-01 00:00:00', 'activity');
        $this->row($user, 'auth', 'login_success', '2001-01-01 00:00:00', 'security');
        Database::query("INSERT INTO tblAPIKeyAudit (action, performedAt) VALUES ('key_revoked', '2001-01-01')");

        foreach ([null, '', '0', '-1', 'abc', '29', '6 '] as $value) {
            foreach (array_keys(self::SETTINGS) as $key) {
                $this->setting($key, $value === '29' && $key !== 'logs.activity.retention_days_free' ? '0' : $value);
            }
            $this->assertSame(
                ['activity' => 0, 'security' => 0, 'alerts' => 0, 'keyAudit' => 0],
                LogRetention::database(self::NOW),
                var_export($value, true)
            );
        }
    }

    /** A Pro plan since 2025 that ended long ago, for the reason given */
    private function ended(string $reason, string $periodStart, ?string $window = null, ?string $kind = 'renewal'): int
    {
        $userID = $this->subscriber('pro');
        Database::query(
            "UPDATE tblSubscriptions SET subscriptionStatus = 'cancelled', cancellationReason = ?, startDate = '2025-01-01',
                    currentPeriodStart = ?, currentPeriodEnd = '2026-10-31', endDate = '2026-10-10' WHERE userID = ?",
            [$reason, $periodStart, $userID],
            'ssi'
        );
        if ($window !== null) {
            Database::query(
                "INSERT INTO tblWithdrawals (reference, userID, subscriptionID, windowKind, windowStart, name, email,
                     statement, receivedAt)
                 SELECT CONCAT('W-T', s.subscriptionID), s.userID, s.subscriptionID, ?, ?, 'R', 'r@example.test', 'x', NOW()
                   FROM tblSubscriptions s WHERE s.userID = ?",
                [$kind, $window, $userID],
                'ssi'
            );
        }

        return $userID;
    }

    /** One entry in paid time that stands and one in the time given back */
    private function assertOnlyTheReturnedTimeGoes(int $userID, string $keptDay, string $goneDay): void
    {
        $this->row($userID, 'account', 'profile_updated', "{$keptDay} 12:00:00", 'paid');
        $this->row($userID, 'account', 'profile_updated', "{$goneDay} 12:00:00", 'given back');
        LogRetention::database(self::NOW);
        $this->assertSame(['paid'], $this->left());
    }

    public function testRefundingTheLatestPeriodKeepsWhatEarlierOnesPaidFor(): void
    {
        $userID = $this->ended(\SubscriptionRenewals::REFUNDED_REASON, '2026-10-01');
        $this->assertOnlyTheReturnedTimeGoes($userID, '2026-01-15', '2026-10-05');
    }

    public function testAnEntryOnTheRenewalDayBeforeRenewalIsKept(): void
    {
        $this->assertOnlyTheReturnedTimeGoes(
            $this->ended(\SubscriptionRenewals::REFUNDED_REASON, '2026-10-01'), '2026-10-01', '2026-10-02');
    }

    public function testAnEntryOnTheRenewalDayIsKeptWhenThatRenewalIsWithdrawnFrom(): void
    {
        $this->assertOnlyTheReturnedTimeGoes(
            $this->ended(\SubscriptionRenewals::WITHDRAWN_REASON, '2026-01-01', '2026-01-01'), '2026-01-01', '2026-01-02');
    }

    public function testARefundedFirstPurchaseKeepsNothingFromItsFirstDay(): void
    {
        $userID = $this->ended(\SubscriptionRenewals::REFUNDED_REASON, '2025-01-01');
        $this->row($userID, 'account', 'profile_updated', '2025-01-01 12:00:00', 'given back');
        LogRetention::database(self::NOW);
        $this->assertSame([], $this->left());
    }

    public function testWithdrawingFromAYearlyRenewalKeepsTheFirstYear(): void
    {
        $userID = $this->ended(\SubscriptionRenewals::WITHDRAWN_REASON, '2026-01-01', '2026-01-01');
        $this->assertOnlyTheReturnedTimeGoes($userID, '2025-06-01', '2026-01-05');
    }

    public function testWithdrawingFromAPlanChangeKeepsTheEarlierPlan(): void
    {
        $userID = $this->ended(\SubscriptionRenewals::WITHDRAWN_REASON, '2026-03-31', '2026-03-31');
        Database::query(
            "INSERT INTO tblPlanChanges (subscriptionID, userID, fromTierID, toTierID, fromCycle, toCycle, fromPrice, price,
                 currency, choiceID, effectiveAt, status, askedAt)
             SELECT s.subscriptionID, s.userID, s.tierID, b.tierID, 'monthly', 'monthly', 49.99, 9.99, 'GBP', 1,
                    '2026-03-31 00:00:00', 'applied', '2026-03-01 00:00:00'
               FROM tblSubscriptions s JOIN tblSubscriptionTiers b ON b.tierSlug = 'basic' WHERE s.userID = ?",
            [$userID],
            'i'
        );
        Database::query("UPDATE tblSubscriptions s JOIN tblSubscriptionTiers b ON b.tierSlug = 'basic' SET s.tierID = b.tierID
             WHERE s.userID = ?", [$userID], 'i');
        $this->assertOnlyTheReturnedTimeGoes($userID, '2026-01-15', '2026-04-05');
    }

    public function testWithdrawingFromTheFirstPurchaseKeepsNothing(): void
    {
        $userID = $this->ended(\SubscriptionRenewals::WITHDRAWN_REASON, '2026-10-01', '2025-01-01', 'initial');
        $this->row($userID, 'account', 'profile_updated', '2026-01-15 12:00:00', 'given back');
        LogRetention::database(self::NOW);
        $this->assertSame([], $this->left());
    }

    public function testATrialNobodyPaidForKeepsNothing(): void
    {
        $userID = $this->ended('Cancelled', '2026-10-01');
        Database::query("UPDATE tblSubscriptions SET trialEndsAt = '2025-01-15' WHERE userID = ?", [$userID], 'i');
        $this->row($userID, 'account', 'profile_updated', '2025-01-10 12:00:00', 'trial');
        LogRetention::database(self::NOW);
        $this->assertSame([], $this->left());
    }

    public function testTheTeamKeepsWhatTheOwnersOldPlanPaidFor(): void
    {
        $owner = $this->ended('Cancelled', '2026-10-01');
        $member = $this->user('free');
        Database::query("INSERT INTO tblPartners (partnerName, partnerEmail, contactName) VALUES ('Ret', ?, 'R')",
            ['old' . $member . '@example.test'], 's');
        $partnerID = (int) Database::getLastInsertId();
        foreach ([$owner => 1, $member => 0] as $userID => $isOwner) {
            Database::query("INSERT INTO tblPartnerTeamMembers (partnerID, userID, isRootAdmin, status) VALUES (?, ?, ?, 'active')",
                [$partnerID, $userID, $isOwner], 'iii');
        }
        $this->row($member, 'account', 'profile_updated', '2026-01-15 12:00:00', 'member');
        LogRetention::database(self::NOW);
        $this->assertSame(['member'], $this->left());
    }

    public function testSecurityLogsRecordedOnAnUnlimitedPlanAreKept(): void
    {
        $userID = $this->ended('Cancelled', '2026-10-01');
        Database::query("INSERT IGNORE INTO tblSubscriptionTiers (tierName, tierSlug, features) VALUES ('platinum', 'platinum', '[]')");
        Database::query("UPDATE tblSubscriptions s JOIN tblSubscriptionTiers t ON t.tierSlug = 'platinum'
             SET s.tierID = t.tierID, s.startDate = '2018-01-01' WHERE s.userID = ?", [$userID], 'i');
        $this->row($userID, 'auth', 'login', '2019-06-01 12:00:00', 'kept');
        LogRetention::database(self::NOW);
        $this->assertSame(['kept'], $this->left());
    }
}
