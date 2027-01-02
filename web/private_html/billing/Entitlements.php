<?php
/**
 * ============================================================================
 * 🎟️ SIGNula - What a plan allows (the one place that decides)
 * ============================================================================
 *
 * Two limits are added up here: registered apps and team members, both rows in
 * tblPlanFeatures. API speed comes from tblRateLimitConfig and activity
 * history from LogRetention, which enforce them; words() only reports those.
 *
 * Which plan a partner (customer organisation) is on: its owner's running plan
 * (SubscriptionRenewals::runningSql - no second rule here), or the plan we gave
 * it (tblPartners.accountTier), or Free - whichever allows most, limit by
 * limit. A partner's own customers are never looked at.
 *
 * A limit only ever stops something new being added. Nothing is switched off,
 * and nothing about signing in or security asks this class.
 *
 * Errors allow: a limit must not break the product. With
 * entitlements.log_only on (the default), nothing is refused; what would have
 * been is written to the activity log.
 *
 * Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
 *
 * @package    SIGNula
 * @subpackage Billing
 * ============================================================================
 */

if (basename($_SERVER['PHP_SELF'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    die('Direct access not permitted');
}

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'payments' . DIRECTORY_SEPARATOR . 'SubscriptionRenewals.php';

final class Entitlements
{
    public const APPS = 'apps.max';
    public const TEAM = 'team.members';

    /** What is counted for each limit */
    private const COUNTS = [
        self::APPS => 'SELECT COUNT(*) AS n FROM tblOAuthClients WHERE partnerID = ? AND isActive = 1 AND isFirstParty = 0',
        self::TEAM => "SELECT COUNT(*) AS n FROM tblPartnerTeamMembers WHERE partnerID = ? AND status = 'active'",
    ];

    private const NOUNS = [self::APPS => 'apps', self::TEAM => 'team members'];

    /** True when a limit actually refuses */
    public static function enforcing(): bool
    {
        return self::watching() && !self::flag('entitlements.log_only', true);
    }

    /** True when limits are looked at, whether they refuse or only log */
    private static function watching(): bool
    {
        if (!self::flag('entitlements.enforcement_enabled', false)) {
            return false;
        }
        $row = Database::fetchOne(
            "SELECT isEnabledGlobally FROM tblFeatureToggles WHERE featureKey = 'entitlement_enforcement'"
        );

        return (int) ($row['isEnabledGlobally'] ?? 0) === 1;
    }

    private static function flag(string $key, bool $default): bool
    {
        return filter_var(getSetting($key, $default), FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Hold this partner until the transaction ends, so two requests cannot
     * both take the last place. Call it first, inside a transaction.
     */
    public static function lockPartner(int $partnerID): void
    {
        Database::fetchOne('SELECT partnerID FROM tblPartners WHERE partnerID = ? FOR UPDATE', [$partnerID], 'i');
    }

    public static function used(int $partnerID, string $key): int
    {
        return (int) (Database::fetchOne(self::COUNTS[$key], [$partnerID], 'i')['n'] ?? 0);
    }

    /** @return list<array{tierID:int, tierName:string, tierSlug:string}> every plan this partner may use */
    private static function plansOf(int $partnerID): array
    {
        $running = SubscriptionRenewals::runningSql('s');

        return Database::fetchAll(
            "SELECT DISTINCT t.tierID, t.tierName, t.tierSlug FROM tblSubscriptionTiers t
              WHERE t.tierSlug = 'free'
                 OR t.tierSlug = (SELECT accountTier FROM tblPartners WHERE partnerID = ?)
                 OR t.tierID IN (SELECT s.tierID FROM tblSubscriptions s
                      JOIN tblPartnerTeamMembers m ON m.userID = s.userID AND m.isRootAdmin = 1 AND m.status <> 'removed'
                     WHERE m.partnerID = ? AND s.partnerID IS NULL AND {$running})",
            [$partnerID, $partnerID],
            'ii'
        );
    }

    /** One plan's limit. null is no limit (unlimited, or nothing recorded for it) */
    public static function tierLimit(int $tierID, string $key): ?int
    {
        $row = Database::fetchOne(
            "SELECT p.valueLimit, p.isUnlimited FROM tblPlanFeatures p
               JOIN tblFeatureCatalog c ON c.featureID = p.featureID
              WHERE p.planScope = 'global' AND p.planID = ? AND c.featureKey = ? AND p.isActive = 1
                AND (p.effectiveFrom IS NULL OR p.effectiveFrom <= CURDATE())
                AND (p.effectiveUntil IS NULL OR p.effectiveUntil >= CURDATE())
              ORDER BY p.effectiveFrom DESC, p.planFeatureID DESC LIMIT 1",
            [$tierID, $key],
            'is'
        );
        if ($row === null) {
            app_log("[Entitlements] no {$key} row for plan {$tierID}: not limited");
            return null;
        }

        return (int) $row['isUnlimited'] === 1 || $row['valueLimit'] === null ? null : (int) $row['valueLimit'];
    }

    /**
     * The limit a plan is held to. A plan on sale with nothing recorded gets
     * Free's limit, not none.
     */
    private static function heldTo(int $tierID, string $key): ?int
    {
        $free = self::standIn($tierID);
        $recorded = Database::fetchOne(
            "SELECT 1 FROM tblPlanFeatures p JOIN tblFeatureCatalog c ON c.featureID = p.featureID
              WHERE p.planScope = 'global' AND p.planID = ? AND c.featureKey = ? AND p.isActive = 1",
            [$tierID, $key],
            'is'
        );

        return self::tierLimit($recorded === null && $free !== null ? $free : $tierID, $key);
    }

    /** Free's tierID when this is another plan that is on sale, otherwise null */
    private static function standIn(int $tierID): ?int
    {
        $row = Database::fetchOne(
            "SELECT f.tierID FROM tblSubscriptionTiers t JOIN tblSubscriptionTiers f ON f.tierSlug = 'free'
              WHERE t.tierID = ? AND t.isActive = 1 AND t.tierSlug <> 'free'",
            [$tierID],
            'i'
        );

        return $row === null ? null : (int) $row['tierID'];
    }

    /** @return array{apps:?int, team:?int, perHour:?int} as recorded, for the admin's plan form; null = no limit */
    public static function recorded(int $tierID, string $tierSlug): array
    {
        return ['apps' => self::tierLimit($tierID, self::APPS), 'team' => self::tierLimit($tierID, self::TEAM),
            'perHour' => self::apiPerHour($tierSlug)];
    }

    /**
     * The admin sets a plan's limits
     *
     * @param array $limits any of apps, team (blank = no limit) and perHour (blank = left as it is)
     */
    public static function record(int $tierID, string $tierSlug, array $limits): void
    {
        foreach (['apps' => self::APPS, 'team' => self::TEAM] as $name => $key) {
            if (!array_key_exists($name, $limits)) {
                continue;
            }
            $n = self::wholeNumber($limits[$name]);
            $feature = Database::fetchOne('SELECT featureID FROM tblFeatureCatalog WHERE featureKey = ?', [$key], 's');
            if ($feature === null) {
                continue;
            }
            Database::query("DELETE FROM tblPlanFeatures WHERE planScope = 'global' AND planID = ? AND featureID = ?",
                [$tierID, (int) $feature['featureID']], 'ii');
            Database::query("INSERT INTO tblPlanFeatures (planScope, planID, featureID, valueLimit, isUnlimited, effectiveFrom)
                 VALUES ('global', ?, ?, ?, ?, '2026-01-01')",
                [$tierID, (int) $feature['featureID'], $n, $n === null ? 1 : 0], 'iiii');
        }

        $perHour = self::wholeNumber($limits['perHour'] ?? null);
        if ($perHour === null) {
            return;
        }
        $values = [$perHour, max(1, (int) ceil($perHour / 20)), max(1, (int) ceil($perHour / 100)), $tierSlug];
        $where = "identifierType = 'api_key' AND endpoint = 'global' AND tier = ?";
        if (Database::fetchOne("SELECT 1 FROM tblRateLimitConfig WHERE {$where}", [$tierSlug], 's') === null) {
            Database::query("INSERT INTO tblRateLimitConfig
                 (requestsPerHour, requestsPerMinute, burstLimit, tier, identifierType, endpoint, burstWindow, description)
                 VALUES (?, ?, ?, ?, 'api_key', 'global', 10, 'API keys, by plan')", $values, 'iiis');
        } else {
            Database::query("UPDATE tblRateLimitConfig SET requestsPerHour = ?, requestsPerMinute = ?, burstLimit = ?
                 WHERE {$where}", $values, 'iiis');
        }
    }

    private static function wholeNumber(mixed $value): ?int
    {
        return is_numeric($value) ? max(0, (int) $value) : null;
    }

    /** Whether every limit a plan is sold with is recorded for it */
    public static function hasLimits(int $tierID, string $tierSlug): bool
    {
        $rows = Database::fetchOne(
            "SELECT COUNT(DISTINCT c.featureKey) AS n FROM tblPlanFeatures p JOIN tblFeatureCatalog c ON c.featureID = p.featureID
              WHERE p.planScope = 'global' AND p.planID = ? AND p.isActive = 1 AND c.featureKey IN (?, ?)",
            [$tierID, self::APPS, self::TEAM],
            'iss'
        );

        return (int) ($rows['n'] ?? 0) === 2 && self::apiPerHour($tierSlug) !== null;
    }

    /** @return array{limit:?int, tierName:string} the most any of the partner's plans allows */
    public static function partnerLimit(int $partnerID, string $key): array
    {
        $best = null;
        foreach (self::plansOf($partnerID) as $plan) {
            $limit = self::heldTo((int) $plan['tierID'], $key);
            if ($best === null || $limit === null || ($best['limit'] !== null && $limit > $best['limit'])) {
                $best = ['limit' => $limit, 'tierName' => (string) $plan['tierName']];
            }
        }

        return $best ?? ['limit' => null, 'tierName' => ''];
    }

    /**
     * May this partner add one more? null: yes. Otherwise the sentence to show
     * the person asking, and nothing is to be added.
     */
    public static function refusal(int $partnerID, string $key, ?int $actingUserID = null): ?string
    {
        try {
            if (!self::watching()) {
                return null;
            }
            ['limit' => $limit, 'tierName' => $plan] = self::partnerLimit($partnerID, $key);
            if ($limit === null) {
                return null;
            }
            $used = self::used($partnerID, $key);
            if ($used < $limit) {
                return null;
            }
            $enforced = self::enforcing();
            ActivityLogger::log(
                $actingUserID,
                $enforced ? 'entitlement_denied' : 'entitlement_would_deny',
                'billing',
                'notice',
                ($enforced ? '' : '[watching only] ') . "Plan limit reached: {$key}, partner {$partnerID}",
                ['partnerID' => $partnerID, 'feature' => $key, 'limit' => $limit, 'used' => $used, 'plan' => $plan]
            );
            if (!$enforced) {
                return null;
            }
            $noun = self::NOUNS[$key];
            $keeps = $key === self::APPS ? 'Your apps keep working.' : 'Your team keeps working.';
            $sentence = "Your {$plan} plan includes {$limit} {$noun} and you have {$used}. {$keeps} "
                . 'To add another, remove one or change plan.';
            $owner = self::owner($partnerID);
            if ($owner !== null && $actingUserID !== null && (int) $owner['userID'] !== $actingUserID) {
                $sentence .= " Ask {$owner['name']}, who manages the plan.";
            }

            return $sentence;
        } catch (\Throwable $e) {
            app_log('[Entitlements] could not check ' . $key . ' for partner ' . $partnerID . ', allowed: ' . $e->getMessage());
            return null;
        }
    }

    private static function owner(int $partnerID): ?array
    {
        return Database::fetchOne(
            "SELECT u.userID, COALESCE(NULLIF(u.displayName, ''), u.username) AS name
               FROM tblPartnerTeamMembers m JOIN tblUsers u ON u.userID = m.userID
              WHERE m.partnerID = ? AND m.isRootAdmin = 1 AND m.status <> 'removed'
              ORDER BY m.memberID LIMIT 1",
            [$partnerID],
            'i'
        );
    }

    /** @return list<array{partnerID:int, partnerName:string}> partners this person owns */
    private static function ownedBy(int $userID): array
    {
        return Database::fetchAll(
            "SELECT p.partnerID, p.partnerName FROM tblPartnerTeamMembers m JOIN tblPartners p ON p.partnerID = m.partnerID
              WHERE m.userID = ? AND m.isRootAdmin = 1 AND m.status <> 'removed' ORDER BY p.partnerID",
            [$userID],
            'i'
        );
    }

    /** @return list<string> "Acme: apps 3 of 5, team 4 of 10" for each partner this person owns */
    public static function usage(int $userID): array
    {
        $lines = [];
        try {
            foreach (self::ownedBy($userID) as $partner) {
                $parts = [];
                foreach ([self::APPS => 'apps', self::TEAM => 'team'] as $key => $noun) {
                    $limit = self::partnerLimit((int) $partner['partnerID'], $key)['limit'];
                    $used = self::used((int) $partner['partnerID'], $key);
                    $parts[] = $noun . ' ' . $used . ($limit === null ? '' : ' of ' . $limit);
                }
                $lines[] = $partner['partnerName'] . ': ' . implode(', ', $parts);
            }
        } catch (\Throwable $e) {
            app_log('[Entitlements] usage not read for ' . $userID . ': ' . $e->getMessage());
        }

        return $lines;
    }

    /**
     * What to tell somebody before (or when) their plan gets smaller: what is
     * then above a limit, how fast their API keys are, and what happens to
     * activity history.
     *
     * @param int      $fromTierID the plan they are leaving
     * @param int|null $toTierID   the plan they go to; null is Free
     * @return list<string>
     */
    public static function afterwards(int $userID, int $fromTierID, ?int $toTierID = null): array
    {
        try {
            $tiers = array_column(Database::fetchAll('SELECT tierID, tierName, tierSlug FROM tblSubscriptionTiers'), null, 'tierID');
            $free = array_column($tiers, 'tierID', 'tierSlug')['free'] ?? 0;
            $from = $tiers[$fromTierID] ?? null;
            $to = $tiers[$toTierID ?? $free] ?? null;
            if ($from === null || $to === null) {
                return [];
            }
            $lines = [];
            foreach (self::ownedBy($userID) as $partner) {
                $partnerID = (int) $partner['partnerID'];
                // A plan we gave the partner still counts afterwards
                $given = (int) (Database::fetchOne(
                    'SELECT t.tierID FROM tblPartners p JOIN tblSubscriptionTiers t ON t.tierSlug = p.accountTier
                      WHERE p.partnerID = ?', [$partnerID], 'i')['tierID'] ?? $free);
                if (self::enforcing()) {
                    foreach ([self::APPS => 'apps', self::TEAM => 'team members'] as $key => $noun) {
                        $limit = self::larger(self::heldTo((int) $to['tierID'], $key), self::heldTo($given, $key));
                        $used = self::used($partnerID, $key);
                        if ($limit !== null && $used > $limit) {
                            $lines[] = "{$partner['partnerName']} has {$used} {$noun} and the {$to['tierName']} plan includes "
                                . "{$limit}. They all keep working, but none can be added.";
                        }
                    }
                }
                $now = self::apiPlan($partnerID)['perHour'];
                $then = self::larger(
                    self::apiPerHour((string) $to['tierSlug']),
                    self::apiPerHour((string) ($tiers[$given]['tierSlug'] ?? 'free'))
                );
                if ($then !== null && ($now === null || $then < $now)) {
                    $lines[] = "API keys of {$partner['partnerName']} are then limited to " . number_format($then)
                        . ' requests an hour. Slow down before then, or requests are refused.';
                }
            }
            $kept = self::history((string) $from['tierSlug']);
            $next = self::history((string) $to['tierSlug']);
            // Only going down: going up, everything still held is kept for the longer time
            $rank = static fn (string $slug): int => (int) array_search($slug,
                ['free', 'basic', 'starter', 'premium', 'business', 'pro', 'platinum', 'enterprise'], true);
            if ($kept !== null && $next !== null && $kept !== $next
                && $rank((string) $to['tierSlug']) < $rank((string) $from['tierSlug'])) {
                $lines[] = "Activity history recorded while you paid for {$from['tierName']} is still kept for {$kept}. "
                    . "History recorded afterwards is kept for {$next}.";
            }

            return $lines;
        } catch (\Throwable $e) {
            app_log('[Entitlements] could not say what changes for ' . $userID . ': ' . $e->getMessage());
            return [];
        }
    }

    private static function larger(?int $a, ?int $b): ?int
    {
        return $a === null || $b === null ? null : max($a, $b);
    }

    /** API requests an hour for a plan name, null when the limiter has no row for it */
    public static function apiPerHour(string $tierSlug): ?int
    {
        $row = Database::fetchOne(
            "SELECT requestsPerHour FROM tblRateLimitConfig
              WHERE identifierType = 'api_key' AND endpoint = 'global' AND tier = ? AND isActive = 1",
            [$tierSlug],
            's'
        );

        return $row === null ? null : (int) $row['requestsPerHour'];
    }

    /** @return array{slug:string, tierName:string, perHour:?int} the fastest plan this partner may use */
    public static function apiPlan(int $partnerID): array
    {
        $best = null;
        foreach (self::plansOf($partnerID) as $plan) {
            $perHour = self::apiPerHour((string) $plan['tierSlug']);
            // The same stand-in for a plan on sale with no speed recorded
            if ($perHour === null && self::standIn((int) $plan['tierID']) !== null && self::apiPerHour('free') !== null) {
                $plan = ['tierSlug' => 'free', 'tierName' => $plan['tierName']] + $plan;
                $perHour = self::apiPerHour('free');
            }
            if ($best === null || $perHour === null || ($best['perHour'] !== null && $perHour > $best['perHour'])) {
                $best = ['slug' => (string) $plan['tierSlug'], 'tierName' => (string) $plan['tierName'], 'perHour' => $perHour];
            }
        }

        return $best ?? ['slug' => 'free', 'tierName' => 'Free', 'perHour' => null];
    }

    /**
     * What a plan includes, in words, from the same rows that are enforced.
     * A limit with nothing recorded is not claimed.
     *
     * @return list<string>
     */
    public static function words(int $tierID): array
    {
        $tier = Database::fetchOne('SELECT tierSlug FROM tblSubscriptionTiers WHERE tierID = ?', [$tierID], 'i');
        if ($tier === null) {
            return [];
        }
        $slug = (string) $tier['tierSlug'];
        $lines = [];
        foreach ([self::APPS => 'registered apps', self::TEAM => 'team members'] as $key => $noun) {
            $limit = self::tierLimit($tierID, $key);
            if ($limit !== null) {
                $lines[] = number_format($limit) . ' ' . $noun;
            }
        }
        $perHour = self::apiPerHour($slug);
        if ($perHour !== null) {
            $lines[] = number_format($perHour) . ' API requests an hour';
        }
        $history = self::history($slug);
        if ($history !== null) {
            $lines[] = $history . ' of activity history';
        }
        $lines[] = 'E-mail support';

        return $lines;
    }

    /** How long ordinary activity is kept on a plan, e.g. "90 days"; null if not stated */
    private static function history(string $slug): ?string
    {
        [$setting, $unit] = match ($slug) {
            'free'               => ['logs.activity.retention_days_free', 'day'],
            'basic'              => ['logs.activity.retention_days_basic', 'day'],
            'premium', 'starter' => ['logs.activity.retention_years_premium', 'year'],
            'pro', 'business'    => ['logs.activity.retention_years_pro', 'year'],
            default              => [null, ''],
        };
        $value = $setting === null ? 0 : (int) getSetting($setting, 0);

        return $value > 0 ? $value . ' ' . $unit . ($value === 1 ? '' : 's') : null;
    }
}
