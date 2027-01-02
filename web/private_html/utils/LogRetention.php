<?php
/**
 * ============================================================================
 * 🧹 SIGNula - Deleting old logs (#186)
 * ============================================================================
 *
 * Run by cron/maintenance.php. Database rows deleted here are gone for good,
 * so every doubt keeps the row longer. classify() says what a row is:
 *
 *  - "kept", never deleted here: privacy and admin rows, administrators'
 *    actions, anything that records consent or access being withdrawn, a data
 *    request, erasure, export, breach, age check, parent's approval, emergency
 *    recovery or a retention run, a category not listed below, and the tables
 *    tblAdminAuditLog, tblDataSubjectRequestEvents and the consent and breach
 *    tables.
 *  - "ordinary" activity (a type named in ORDINARY_TYPES, in an activity
 *    category): by the person's plan. Free 30 days, Basic 90 days, Premium,
 *    plans not named and rows with no person 1 year, Pro and Business 2 years,
 *    Platinum and Enterprise "unlimited": kept until a period is set. Someone
 *    with several plans gets the longest.
 *  - everything else, including any type nobody has classified, and
 *    tblSecurityAlerts and tblAPIKeyAudit (API key changes): 7 years. Platinum and Enterprise activity rows of any
 *    kind are never deleted sooner than their own period.
 *
 * A new activity type must be added to one of the lists below;
 * LogTypesAreClassifiedTest fails until it is.
 *
 * A missing or invalid period, or one shorter than the privacy page states,
 * deletes nothing for that group.
 *
 * Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
 *
 * @package    SIGNula
 * @subpackage Utils
 * ============================================================================
 */

// 🚫 Prevent direct access
if (!defined('SIGNULA_INIT')) {
    http_response_code(403);
    die('Direct access not permitted');
}

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'payments' . DIRECTORY_SEPARATOR . 'SubscriptionRenewals.php';

final class LogRetention
{
    /** Days an ended plan's longer retention period still applies */
    public const ENDED_PLAN_KEEP_DAYS = 30;

    /** setting => [unit, shortest accepted value (what the privacy page states)] */
    private const PERIODS = [
        'logs.activity.retention_days_free'        => ['DAY', 30],
        'logs.activity.retention_days_basic'       => ['DAY', 90],
        'logs.activity.retention_years_premium'    => ['YEAR', 1],
        'logs.activity.retention_years_pro'        => ['YEAR', 2],
        'logs.activity.retention_years_enterprise' => ['YEAR', 1],
        'logs.security.retention_years'            => ['YEAR', 7],
    ];

    /** Categories that may hold ordinary activity */
    private const ACTIVITY_CATEGORIES = [
        'account', 'api', 'system', 'other', 'organization', 'email', 'webhooks',
    ];

    /** Categories whose rows are all security logs */
    private const SECURITY_CATEGORIES = [
        'auth', 'authentication', 'security', 'api_keys', 'payment', 'billing', 'finance',
    ];

    /** Categories never deleted here */
    private const KEPT_CATEGORIES = [
        'privacy', 'admin',
    ];

    /** Evidence and administrators' actions, whatever their category (LIKE patterns) */
    private const KEPT_TYPES = [
        '%consent%', '%erasure%', '%gdpr%', 'privacy\_%', 'dsar\_%', 'breach\_%', 'age\_%', 'parent\_%',
        'break\_glass\_%', 'account\_deletion\_%', 'account\_permanently\_deleted', 'data\_export\_%',
        'cloud\_export\_%', 'retention\_%', 'cron\_compliance\_%', 'api\_access\_revoked',
        'oauth\_access\_revoked', 'email\_queue\_cancel', 'email\_queue\_retry', 'template\_created',
        'template\_updated', 'template\_deleted', 'member\_removed', 'member\_role\_changed', 'domain\_added',
        'domain\_removed', 'domain\_verified', 'organization\_created', 'org\_invitation\_sent', 'team\_%',
        'invitation\_revoked', 'discount\_code\_%', 'discount\_assignment\_removed',
        'partner\_feature\_toggled', 'partner\_usage\_%', 'partner\_payment\_test\_%',
        'partner\_tier\_deactivated', 'partner\_tier\_created', 'partner\_tier\_updated',
        'partner\_tier\_activated', 'partner\_payment\_config\_saved', 'partner\_default\_tier\_set',
        'partner\_application\_submitted',
    ];

    /** The only types deleted with the plan's period (exact names) */
    private const ORDINARY_TYPES = [
        'avatar_uploaded', 'avatar_deleted', 'avatar_provider_set', 'avatar_oauth_set', 'profile_updated',
        'profile_update', 'preferences_updated', 'notification_created', 'notification_archived',
        'notification_deleted', 'notifications_marked_read', 'notification_cleanup', 'billing_lazy_check',
        'billing_lazy_check_error', 'cron_billing_executed', 'cron_billing_error', 'cron_remittance_executed',
        'cron_remittance_error', 'email_sent', 'email_failed', 'email_dead_letter', 'email_queue_cleanup',
        'webhook_deliveries_cleanup', 'webhook_dispatch_error', 'webhook_endpoint_error',
    ];

    /** Security logs filed under an activity category (LIKE patterns). Unlisted types are treated the same */
    private const SECURITY_TYPES = [
        'login%', 'mfa%', 'password%', 'session\_%', 'email\_change%', '%oauth%', 'email\_security\_%',
        'primary\_account\_changed', 'organization\_auto\_enrolled', 'notification\_preferences\_updated',
        'api\_key\_%', 'usage\_%', 'billing\_mode\_%', 'billing\_summaries\_viewed',
        'projected\_cost\_viewed', 'webhook\_created', 'webhook\_updated', 'webhook\_deleted',
        'webhook\_endpoint\_created', 'webhook\_endpoint\_updated', 'webhook\_endpoint\_deleted',
        'webhook\_secret\_regenerated', 'webhook\_auto\_disabled', 'webhook\_endpoint\_auto\_disabled',
    ];

    /**
     * What a row of this category and type is: 'kept', 'ordinary', 'security'
     * or 'unclassified' (treated as security, never as ordinary).
     */
    public static function classify(string $category, string $type): string
    {
        $like = static function (array $patterns) use ($type): bool {
            foreach ($patterns as $pattern) {
                $regex = preg_replace(['/\\\\_/', '/%/'], ['_', '.*'], $pattern);

                if (preg_match('/^' . $regex . '$/i', $type) === 1) {
                    return true;
                }
            }

            return false;
        };
        $security = in_array($category, self::SECURITY_CATEGORIES, true);
        $activity = in_array($category, self::ACTIVITY_CATEGORIES, true);

        return match (true) {
            in_array($category, self::KEPT_CATEGORIES, true), $like(self::KEPT_TYPES) => 'kept',
            !$security && !$activity => 'unclassified',
            $security => 'security',
            in_array($type, self::ORDINARY_TYPES, true) => 'ordinary',
            $like(self::SECURITY_TYPES) => 'security',
            default => 'unclassified',
        };
    }

    private const BATCH = 1000;

    /** Stops one run going on for ever; the next run carries on */
    private const MAX_BATCHES = 500;

    /**
     * Delete the database rows whose time is up.
     *
     * @param string|null $now "Y-m-d H:i:s" on the database's clock (tests)
     * @return array{activity: int, security: int, alerts: int, keyAudit: int} Rows deleted
     */
    public static function database(?string $now = null): array
    {
        $now ??= (string) Database::fetchOne('SELECT NOW() AS t')['t'];
        $cutoffs = [];

        foreach (self::PERIODS as $key => [$unit, $shortest]) {
            $row = Database::fetchOne('SELECT settingValue FROM tblSettings WHERE settingKey = ?', [$key], 's');
            $value = (string) ($row['settingValue'] ?? '');
            $cutoffs[$key] = null;

            if (preg_match('/^[0-9]{1,4}$/', $value) === 1 && (int) $value >= $shortest) {
                $cutoffs[$key] = (string) Database::fetchOne(
                    'SELECT DATE_SUB(?, INTERVAL ' . (int) $value . " {$unit}) AS t",
                    [$now],
                    's'
                )['t'];
            }
        }

        [$free, $basic, $premium, $pro, $enterprise, $security] = array_values($cutoffs);

        $marks = static fn(array $list): string => implode(',', array_fill(0, count($list), '?'));
        $deletable = [...self::ACTIVITY_CATEGORIES, ...self::SECURITY_CATEGORIES];
        $ordinary = '(a.activityCategory IN (' . $marks(self::ACTIVITY_CATEGORIES) . ')'
            . ' AND a.activityType IN (' . $marks(self::ORDINARY_TYPES) . '))';
        $ordinaryParams = [...self::ACTIVITY_CATEGORIES, ...self::ORDINARY_TYPES];
        $kept = str_repeat(' AND a.activityType NOT LIKE ?', count(self::KEPT_TYPES));
        $from = 'SELECT a.logID AS id FROM tblActivityLog a LEFT JOIN (' . self::plans() . ') p ON p.userID = a.userID
                  WHERE a.createdAt < ?';
        // The plan paid for when the entry was made (0 none)
        $paid = self::paidPlanWhenMade();
        $deleted = ['activity' => 0, 'security' => 0, 'alerts' => 0, 'keyAudit' => 0];

        if ($security !== null) {
            // Platinum and Enterprise (5) were sold unlimited activity logging
            $deleted['security'] = self::batches(
                'tblActivityLog',
                'logID',
                $from . ' AND a.activityCategory IN (' . $marks($deletable) . ') AND NOT ' . $ordinary . $kept . '
                    AND (GREATEST(COALESCE(p.plan, 3), ' . $paid . ') < 5 OR a.createdAt < ?)',
                [$security, ...$deletable, ...$ordinaryParams, ...self::KEPT_TYPES, $enterprise]
            );
            $deleted['alerts'] = self::batches(
                'tblSecurityAlerts',
                'alertID',
                'SELECT alertID AS id FROM tblSecurityAlerts WHERE createdAt < ?',
                [$security]
            );
            $deleted['keyAudit'] = self::batches(
                'tblAPIKeyAudit',
                'auditID',
                'SELECT auditID AS id FROM tblAPIKeyAudit WHERE performedAt < ?',
                [$security]
            );
        }

        // Nothing younger than the shortest period can be due
        $newest = max((string) $free, (string) $basic, (string) $premium, (string) $pro, (string) $enterprise);

        if ($newest !== '') {
            // A cutoff of NULL compares as unknown, so that plan's rows stay
            $deleted['activity'] = self::batches(
                'tblActivityLog',
                'logID',
                $from . ' AND ' . $ordinary . $kept . '
                    AND a.createdAt < CASE COALESCE(p.plan, 3)
                        WHEN 1 THEN ? WHEN 2 THEN ? WHEN 3 THEN ? WHEN 4 THEN ? ELSE ? END
                    AND a.createdAt < CASE ' . $paid . "
                        WHEN 0 THEN '9999-12-31' WHEN 1 THEN ? WHEN 2 THEN ? WHEN 3 THEN ? WHEN 4 THEN ? ELSE ? END",
                [$newest, ...$ordinaryParams, ...self::KEPT_TYPES, $free, $basic, $premium, $pro, $enterprise,
                    $free, $basic, $premium, $pro, $enterprise]
            );
        }

        return $deleted;
    }

    /**
     * Each person's longest plan, matching the pricing page: 1 free, 2 basic,
     * 3 premium or a plan not named, 4 pro or business, 5 platinum or
     * enterprise. Looks at the account, live subscriptions, partner teams and
     * organisations.
     */
    private static function plans(): string
    {
        $rank = self::rank(...);
        // A plan that has ended still counts for a while, so a late payment or a
        // new purchase finds the history still there. A paused plan does not:
        // it has the Free limits (what was paid for is still kept, below)
        $live = "(s.subscriptionStatus IN ('active','trial','past_due','grace')
                  OR (s.subscriptionStatus IN ('cancelled','expired')
                      AND COALESCE(s.endDate, DATE(s.updatedAt)) >= DATE_SUB(CURDATE(), INTERVAL " . self::ENDED_PLAN_KEEP_DAYS . " DAY)))";

        return "SELECT userID, MAX(plan) AS plan FROM (
                    SELECT userID, {$rank('accountTier')} AS plan FROM tblUsers
                    UNION ALL
                    SELECT s.userID, {$rank('t.tierSlug')} FROM tblSubscriptions s
                      LEFT JOIN tblSubscriptionTiers t ON t.tierID = s.tierID WHERE {$live}
                    UNION ALL
                    -- the owner's plan covers the partner's team
                    SELECT m.userID, {$rank('t.tierSlug')} FROM tblPartnerTeamMembers m
                      JOIN tblPartnerTeamMembers o ON o.partnerID = m.partnerID AND o.isRootAdmin = 1
                      JOIN tblSubscriptions s ON s.userID = o.userID AND s.partnerID IS NULL
                      JOIN tblSubscriptionTiers t ON t.tierID = s.tierID
                     WHERE m.status <> 'removed' AND {$live}
                    UNION ALL
                    SELECT m.userID, {$rank('p.accountTier')} FROM tblPartnerTeamMembers m
                      JOIN tblPartners p ON p.partnerID = m.partnerID WHERE m.status <> 'removed'
                    UNION ALL
                    SELECT m.userID, {$rank('p.suspendedTier')} FROM tblPartnerTeamMembers m
                      JOIN tblPartners p ON p.partnerID = m.partnerID
                     WHERE m.status <> 'removed' AND p.suspendedTier IS NOT NULL
                    UNION ALL
                    SELECT m.userID, {$rank('o.subscriptionTier')} FROM tblOrganizationMembers m
                      JOIN tblOrganizations o ON o.organizationID = m.organizationID WHERE m.status <> 'left'
                ) every_plan GROUP BY userID";
    }

    private static function rank(string $column): string
    {
        return "CASE {$column} WHEN 'free' THEN 1 WHEN 'basic' THEN 2 WHEN 'pro' THEN 4 WHEN 'business' THEN 4
            WHEN 'platinum' THEN 5 WHEN 'enterprise' THEN 5 ELSE 3 END";
    }

    /**
     * History recorded while a plan was paid for is kept for that plan's
     * period, after the plan has ended too. This is the best plan - the
     * person's own, or their partner owner's - that covered the entry's date;
     * 0 when none did. An unpaid trial was not paid for. A refund or withdrawal
     * takes away only what was given back: the current period (refund), or from
     * the start of the window withdrawn from. Earlier paid time is kept.
     */
    private static function paidPlanWhenMade(): string
    {
        $notPaid = implode(', ', array_map(static fn(string $reason): string => "'" . $reason . "'", [
            SubscriptionRenewals::REFUNDED_REASON,
            SubscriptionRenewals::WITHDRAWN_REASON,
        ]));

        $theirs = "(s.userID = a.userID OR s.userID IN (SELECT o.userID FROM tblPartnerTeamMembers m
                      JOIN tblPartnerTeamMembers o ON o.partnerID = m.partnerID AND o.isRootAdmin = 1
                     WHERE m.userID = a.userID AND m.status <> 'removed'))
              AND s.subscriptionStatus <> 'pending'
              AND (COALESCE(s.cancellationReason, '') NOT IN ({$notPaid})
                   OR a.createdAt < COALESCE((SELECT CASE w.windowKind WHEN 'initial' THEN s.startDate
                            ELSE GREATEST(w.windowStart, s.currentPeriodStart) + INTERVAL 1 DAY END
                          FROM tblWithdrawals w WHERE w.subscriptionID = s.subscriptionID
                         ORDER BY w.withdrawalID DESC LIMIT 1),
                         s.currentPeriodStart + INTERVAL IF(DATE(s.currentPeriodStart) > DATE(s.startDate), 1, 0) DAY,
                         '9999-12-31'))
              AND (s.trialEndsAt IS NULL OR EXISTS (SELECT 1 FROM tblPayments pay
                    WHERE pay.subscriptionID = s.subscriptionID AND pay.status IN ('completed', 'partially_refunded')))
              AND a.createdAt >= s.startDate";

        // The second half: the plan paid for before a change to another one
        return "GREATEST(COALESCE((SELECT MAX(" . self::rank('t.tierSlug') . ")
                  FROM tblSubscriptions s JOIN tblSubscriptionTiers t ON t.tierID = s.tierID
                 WHERE {$theirs}
                   AND (s.subscriptionStatus IN ('active','trial','past_due','grace')
                        OR a.createdAt < COALESCE(s.endDate, s.currentPeriodEnd, DATE(s.updatedAt)) + INTERVAL 1 DAY)
               ), 0), COALESCE((SELECT MAX(" . self::rank('t.tierSlug') . ")
                  FROM tblPlanChanges c JOIN tblSubscriptions s ON s.subscriptionID = c.subscriptionID
                  JOIN tblSubscriptionTiers t ON t.tierID = c.fromTierID
                 WHERE {$theirs} AND c.status = 'applied' AND a.createdAt < c.effectiveAt), 0))";
    }

    /** Delete the rows a query picks, a batch at a time */
    private static function batches(string $table, string $column, string $select, array $params): int
    {
        $total = 0;

        for ($i = 0; $i < self::MAX_BATCHES; $i++) {
            $ids = array_column(Database::fetchAll($select . ' LIMIT ' . self::BATCH, $params, str_repeat('s', count($params))), 'id');

            if ($ids === []) {
                break;
            }

            Database::query("DELETE FROM {$table} WHERE {$column} IN (" . implode(',', array_map('intval', $ids)) . ')');
            $total += Database::getAffectedRows();
        }

        return $total;
    }

    /**
     * Delete dated log files (LogScrubber::datedFile) whose day is more than
     * a year ago. Only names of exactly that shape are touched, so the undated
     * files written before the rule are kept.
     *
     * @return int Files deleted
     */
    public static function files(string $directory, ?\DateTimeImmutable $today = null): int
    {
        $cutoff = ($today ?? new \DateTimeImmutable('today'))->modify('-1 year')->format('Y-m-d');
        $deleted = 0;

        foreach (glob($directory . DIRECTORY_SEPARATOR . '*.log') ?: [] as $path) {
            if (preg_match('/^(?:php_errors|database_errors)-(\d{4}-\d{2}-\d{2})\.log$/', basename($path), $m) === 1
                && $m[1] < $cutoff && is_file($path) && !is_link($path) && unlink($path)) {
                $deleted++;
            }
        }

        return $deleted;
    }
}
