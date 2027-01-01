<?php
/**
 * ============================================================================
 * 📅 SIGNula - Is a plan running, in its grace period, or over? (#220)
 * ============================================================================
 *
 * The one place that decides this. Everything that reads a plan, and the jobs
 * that end plans, ask here rather than keeping their own copy of the rule.
 *
 * For a paid plan (status active, trial, past_due or grace):
 *   - running: its paid period (or trial) has not ended yet. The end date is
 *              the last day of a paid period; a trial ends at its own time.
 *   - grace:   the end has passed, the plan renews (autoRenew = 1) and no more
 *              than GRACE_DAYS have gone by. This covers a failed renewal
 *              payment, and a renewal notice that is merely late.
 *   - over:    everything else: it will not renew and the end has passed, or
 *              the grace days are used up.
 * A free plan never ends. Any other status (pending, paused, cancelled,
 * expired) is not running.
 *
 * All dates and times are UTC: config.php sets PHP to UTC and database.php sets
 * the connection to +00:00, so CURDATE() and NOW() below are UTC too.
 *
 * Nothing here talks to a payment provider or deletes anything.
 *
 * Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
 *
 * @package    SIGNula
 * @subpackage Payments
 * ============================================================================
 */

if (!defined('SIGNULA_INIT')) {
    http_response_code(403);
    die('Direct access not permitted');
}

class SubscriptionRenewals
{
    /** Days a renewing plan stays on after its end date while unpaid (owner's decision) */
    public const GRACE_DAYS = 7;

    /** Left on a renewing plan ended here, so a late payment can bring it back */
    public const ENDED_REASON = 'Paid time ended with no renewal payment';

    /**
     * Left on a plan whose renewal was stopped: a payment taken before the stop
     * still gives its period, without turning renewal back on
     */
    public const STOPPED_REASON = 'Automatic renewal stopped';

    /** Left on a plan the failed-payment steps cancelled: a late payment can bring it back */
    public const UNPAID_REASON = 'grace_expired';

    /** Ended because the period was refunded: a late payment does not revive it */
    public const REFUNDED_REASON = 'The payment for this period was refunded';

    /** Ended by the customer withdrawing: a late payment does not revive it */
    public const WITHDRAWN_REASON = 'Withdrawn by the customer';

    /** The statuses a plan can be running under */
    private const LIVE = "('active', 'trial', 'past_due', 'grace')";

    /** The plans that cost nothing */
    public const FREE_TIERS_SQL = 'SELECT tierID FROM tblSubscriptionTiers WHERE monthlyPrice <= 0 AND yearlyPrice <= 0';

    /**
     * SQL condition: true while a subscription row is running (grace included).
     *
     * @param string $s Alias of tblSubscriptions in the surrounding query
     */
    public static function runningSql(string $s): string
    {
        return "({$s}.subscriptionStatus IN " . self::LIVE . ' AND ' . self::keptSql($s) . ')';
    }

    /** SQL condition: true for a row still marked as live whose time is up */
    public static function overSql(string $s): string
    {
        return "({$s}.subscriptionStatus IN " . self::LIVE . ' AND NOT ' . self::keptSql($s) . ')';
    }

    /** @return string 'running', 'grace' or 'over' */
    public static function state(int $subscriptionID): string
    {
        $row = Database::fetchOne(
            'SELECT CASE WHEN NOT ' . self::runningSql('s') . " THEN 'over'
                         WHEN " . self::freeSql('s') . ' OR ' . self::withinSql('s', 0) . " THEN 'running'
                         ELSE 'grace' END AS state
               FROM tblSubscriptions s WHERE s.subscriptionID = ?",
            [$subscriptionID],
            'i'
        );
        return $row['state'] ?? 'over';
    }

    /**
     * The first day (Y-m-d, UTC) on which the plan is over if nothing changes.
     * Null when there is no such row or the date cannot be worked out.
     */
    public static function overFrom(int $subscriptionID): ?string
    {
        $row = Database::fetchOne(
            'SELECT DATE_ADD(IF(' . self::trialSql('s') . ', DATE(s.trialEndsAt), s.currentPeriodEnd),
                    INTERVAL IF(s.autoRenew = 1, ' . self::GRACE_DAYS . ', 0) + 1 DAY) AS overFrom
               FROM tblSubscriptions s WHERE s.subscriptionID = ?',
            [$subscriptionID],
            'i'
        );
        return isset($row['overFrom']) ? (string) $row['overFrom'] : null;
    }

    /**
     * Mark every plan whose time is up as expired. Safe to run at any time and
     * twice at once: each row is changed by one conditional UPDATE, so only one
     * caller can end it, and a renewal recorded in the meantime keeps it.
     *
     * @param int|null $userID One person's plans only
     * @return int Plans ended by this call
     */
    public static function expireOverdue(?int $userID = null, int $limit = 500): int
    {
        $sql = 'SELECT s.subscriptionID, s.userID, s.subscriptionStatus FROM tblSubscriptions s WHERE ' . self::overSql('s');
        $params = [];
        $types = '';
        if ($userID !== null) {
            $sql .= ' AND s.userID = ?';
            $params[] = $userID;
            $types = 'i';
        }
        $sql .= ' ORDER BY s.subscriptionID LIMIT ' . max(1, $limit);

        $ended = 0;
        foreach (Database::fetchAll($sql, $params, $types) as $row) {
            $id = (int) $row['subscriptionID'];
            // autoRenew is left as it was, and a renewing plan is marked with
            // ENDED_REASON: a payment that still arrives can then bring it back
            Database::query(
                "UPDATE tblSubscriptions s
                    SET s.subscriptionStatus = 'expired', s.endDate = COALESCE(s.endDate, CURDATE()),
                        s.cancellationReason = IF(s.autoRenew = 1, ?, s.cancellationReason)
                  WHERE s.subscriptionID = ? AND " . self::overSql('s'),
                [self::ENDED_REASON, $id],
                'si'
            );
            if (Database::getAffectedRows() !== 1) {
                continue;
            }
            $ended++;
            ActivityLogger::log(
                (int) $row['userID'],
                'subscription_expired',
                'payment',
                'info',
                'Subscription #' . $id . ' ended: its paid time is over',
                ['subscriptionID' => $id, 'fromStatus' => $row['subscriptionStatus']]
            );
        }

        return $ended;
    }

    /** Free, paid up, or inside the grace days of a renewing plan */
    private static function keptSql(string $s): string
    {
        return '(' . self::freeSql($s) . ' OR ' . self::withinSql($s, 0)
            . " OR ({$s}.autoRenew = 1 AND " . self::withinSql($s, self::GRACE_DAYS) . '))';
    }

    private static function freeSql(string $s): string
    {
        return "{$s}.tierID IN (" . self::FREE_TIERS_SQL . ')';
    }

    /**
     * Is the current period a trial? Also after a trial's first payment failed,
     * while the plan has never been renewed.
     */
    private static function trialSql(string $s): string
    {
        return "({$s}.trialEndsAt IS NOT NULL AND ({$s}.subscriptionStatus = 'trial'
            OR ({$s}.subscriptionStatus IN ('past_due', 'grace') AND {$s}.currentPeriodStart = {$s}.startDate)))";
    }

    /** Has no more than $extraDays passed since the end of the period or trial? */
    private static function withinSql(string $s, int $extraDays): string
    {
        return '(CASE WHEN ' . self::trialSql($s)
            . " THEN {$s}.trialEndsAt > DATE_SUB(NOW(), INTERVAL {$extraDays} DAY)"
            . " ELSE {$s}.currentPeriodEnd >= DATE_SUB(CURDATE(), INTERVAL {$extraDays} DAY) END)";
    }
}
