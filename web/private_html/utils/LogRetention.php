<?php
/**
 * ============================================================================
 * 🧹 SIGNula - Deleting old logs (#186)
 * ============================================================================
 *
 * Run by cron/maintenance.php. Database rows deleted here are gone for good,
 * so every doubt keeps the row:
 *
 *  - tblActivityLog, "activity" categories: by the person's plan (30 days,
 *    90 days, 1 year). Someone with several plans gets the longest. A plan the
 *    privacy page does not name, and rows with no person, get 1 year.
 *    Enterprise is "custom": kept until a period is set.
 *  - tblActivityLog, "security" categories (sign-ins, security, API keys,
 *    payments), sign-in related types filed elsewhere (SECURITY_TYPES), and
 *    tblSecurityAlerts: 7 years.
 *  - Kept, never deleted here: privacy and admin rows, anything that records
 *    consent, a data request, erasure, export, breach, age check, parent's
 *    approval, emergency recovery or a retention run, any other category, and
 *    the tables tblAdminAuditLog, tblDataSubjectRequestEvents and the consent
 *    and breach tables.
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

final class LogRetention
{
    /** setting => [unit, shortest accepted value (what the privacy page states)] */
    private const PERIODS = [
        'logs.activity.retention_days_free'        => ['DAY', 30],
        'logs.activity.retention_days_basic'       => ['DAY', 90],
        'logs.activity.retention_years_premium'    => ['YEAR', 1],
        'logs.activity.retention_years_enterprise' => ['YEAR', 1],
        'logs.security.retention_years'            => ['YEAR', 7],
    ];

    private const ACTIVITY_CATEGORIES = "'account','api','system','other','organization','email','webhooks'";

    private const SECURITY_CATEGORIES = "'auth','authentication','security','api_keys','payment','billing'";

    /** Sign-in and account security, whatever category the caller gave it */
    private const SECURITY_TYPES = [
        'login%', 'mfa%', 'password%', 'session\_%', 'email\_change%', '%oauth%',
    ];

    /** Activity types that are evidence of something, whatever their category */
    private const EVIDENCE = [
        '%consent%', '%erasure%', '%gdpr%', 'privacy\_%', 'dsar\_%', 'breach\_%', 'age\_%', 'parent\_%',
        'break\_glass\_%', 'account\_deletion\_%', 'account\_permanently\_deleted', 'data\_export\_%',
        'cloud\_export\_%', 'retention\_%', 'cron\_compliance\_%',
    ];

    private const BATCH = 1000;

    /** Stops one run going on for ever; the next run carries on */
    private const MAX_BATCHES = 500;

    /**
     * Delete the database rows whose time is up.
     *
     * @param string|null $now "Y-m-d H:i:s" on the database's clock (tests)
     * @return array{activity: int, security: int, alerts: int} Rows deleted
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

        [$free, $basic, $premium, $enterprise, $security] = array_values($cutoffs);

        $evidence = implode('', array_fill(0, count(self::EVIDENCE), ' AND a.activityType NOT LIKE ?'));
        $isSecurity = '(a.activityCategory IN (' . self::SECURITY_CATEGORIES . ')'
            . str_repeat(' OR a.activityType LIKE ?', count(self::SECURITY_TYPES)) . ')';
        $deleted = ['activity' => 0, 'security' => 0, 'alerts' => 0];

        if ($security !== null) {
            $deleted['security'] = self::batches(
                'tblActivityLog',
                'logID',
                'SELECT a.logID AS id FROM tblActivityLog a WHERE a.createdAt < ? AND a.activityCategory IN ('
                    . self::SECURITY_CATEGORIES . ',' . self::ACTIVITY_CATEGORIES . ') AND ' . $isSecurity . $evidence,
                [$security, ...self::SECURITY_TYPES, ...self::EVIDENCE]
            );
            $deleted['alerts'] = self::batches(
                'tblSecurityAlerts',
                'alertID',
                'SELECT alertID AS id FROM tblSecurityAlerts WHERE createdAt < ?',
                [$security]
            );
        }

        // Nothing younger than the shortest period can be due
        $newest = max((string) $free, (string) $basic, (string) $premium, (string) $enterprise);

        if ($newest !== '') {
            // A cutoff of NULL compares as unknown, so that plan's rows stay
            $deleted['activity'] = self::batches(
                'tblActivityLog',
                'logID',
                'SELECT a.logID AS id FROM tblActivityLog a LEFT JOIN (' . self::plans() . ') p ON p.userID = a.userID
                  WHERE a.createdAt < ? AND a.activityCategory IN (' . self::ACTIVITY_CATEGORIES . ')
                    AND NOT ' . $isSecurity . $evidence . '
                    AND a.createdAt < CASE COALESCE(p.plan, 3) WHEN 1 THEN ? WHEN 2 THEN ? WHEN 3 THEN ? ELSE ? END',
                [$newest, ...self::SECURITY_TYPES, ...self::EVIDENCE, $free, $basic, $premium, $enterprise]
            );
        }

        return $deleted;
    }

    /**
     * Each person's longest plan: 1 free, 2 basic, 3 premium or a plan the
     * privacy page does not name, 4 enterprise. Looks at the account, live
     * subscriptions, partner teams and organisations.
     */
    private static function plans(): string
    {
        $rank = static fn(string $column): string =>
            "CASE {$column} WHEN 'free' THEN 1 WHEN 'basic' THEN 2 WHEN 'enterprise' THEN 4 ELSE 3 END";
        $live = "(s.subscriptionStatus IN ('active','trial','past_due','paused','grace')
                  OR (s.subscriptionStatus = 'cancelled' AND s.endDate >= CURDATE()))";

        return "SELECT userID, MAX(plan) AS plan FROM (
                    SELECT userID, {$rank('accountTier')} AS plan FROM tblUsers
                    UNION ALL
                    SELECT s.userID, {$rank('t.tierSlug')} FROM tblSubscriptions s
                      LEFT JOIN tblSubscriptionTiers t ON t.tierID = s.tierID WHERE {$live}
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
