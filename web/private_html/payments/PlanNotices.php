<?php
/**
 * ============================================================================
 * ✉️ SIGNula - The e-mails a plan owes its buyer (#220 step 9)
 * ============================================================================
 *
 * Confirmation of what was bought, reminders before money is taken, and news
 * that renewal is off or a plan has ended. The billing job calls run(); turning
 * renewal off also sends at once.
 *
 * Each notice is written to tblPlanNotices in the same transaction as the
 * queued e-mail, so it goes once. If the job was down, a reminder still goes
 * late, up to the day of the payment. Queued is not delivered: the e-mail queue
 * job has to run too.
 *
 * What the law requires these to say, and when, is to be confirmed by a lawyer.
 *
 * Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
 *
 * @package    SIGNula
 * @subpackage Payments
 * ============================================================================
 */

if (!defined('SIGNULA_INIT')) {
    die('Direct access not permitted');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'PaymentManager.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'SubscriptionBilling.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'PlanChanges.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'email' . DIRECTORY_SEPARATOR . 'EmailService.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'billing' . DIRECTORY_SEPARATOR . 'Entitlements.php';

class PlanNotices
{
    /** A paid plan that someone bought (not a free one, or one given by hand) */
    private const BOUGHT = "s.paymentMethod IN ('paypal', 'stripe', 'crypto') AND s.tierID NOT IN ("
        . SubscriptionRenewals::FREE_TIERS_SQL . ") AND u.accountStatus <> 'deleted'";

    private const FROM = 'SELECT s.*, t.tierName, u.email, u.displayName FROM tblSubscriptions s
        JOIN tblUsers u ON u.userID = s.userID JOIN tblSubscriptionTiers t ON t.tierID = s.tierID WHERE ';

    /**
     * Everything due now. Safe to run at any time, and twice.
     *
     * @return array{confirmed: int, reminders: int, ended: int}
     */
    public static function run(int $limit = 50): array
    {
        $limit = max(1, $limit);
        $since = (string) getSetting('payment.notices_since', '');

        return [
            'confirmed' => $since === '' ? 0 : self::confirmations($since, $limit),
            'reminders' => self::reminders($limit),
            'ended'     => $since === '' ? 0 : self::endings($since, $limit),
            'coolingOff' => $since === '' ? 0 : self::coolingOff($since, $limit),
        ];
    }

    /**
     * On its own, once the first payment after a trial or a yearly renewal is
     * taken: a new time to withdraw has begun.
     */
    private static function coolingOff(string $since, int $limit): int
    {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'Withdrawals.php';
        $purchase = Withdrawals::PURCHASE_DAYS;
        $rows = Database::fetchAll(self::FROM . self::BOUGHT . " AND s.subscriptionStatus <> 'pending'
              AND EXISTS (SELECT 1 FROM tblPayments p WHERE p.subscriptionID = s.subscriptionID AND p.amount > 0
                    AND p.status IN ('completed', 'partially_refunded')
                    AND COALESCE(p.paidAt, p.createdAt) >= GREATEST(?, DATE_SUB(UTC_TIMESTAMP(), INTERVAL 15 DAY))
                    -- The first for a changed plan, a trial's first, or a yearly one well after the purchase
                    AND (EXISTS (SELECT 1 FROM tblPlanChanges c WHERE c.paymentID = p.paymentID AND c.status = 'applied')
                        OR (s.billingCycle = 'yearly' AND DATE(COALESCE(p.paidAt, p.createdAt))
                              > DATE(s.createdAt) + INTERVAL {$purchase} DAY)
                        OR (s.trialEndsAt IS NOT NULL AND NOT EXISTS (SELECT 1 FROM tblPayments o
                              WHERE o.subscriptionID = s.subscriptionID AND o.paymentID < p.paymentID AND o.amount > 0
                                AND o.status IN ('completed', 'partially_refunded', 'refunded')))))
              AND NOT EXISTS (SELECT 1 FROM tblPlanNotices n WHERE n.subscriptionID = s.subscriptionID
                    AND n.kind = 'cooling_off' AND n.forDate > DATE_SUB(CURDATE(), INTERVAL 15 DAY))
            ORDER BY s.subscriptionID", [$since], 's');
        $sent = 0;
        foreach ($rows as $plan) {
            // The limit counts e-mails sent, so rows skipped here cannot crowd others out
            if ($sent >= $limit) {
                break;
            }
            $window = Withdrawals::window($plan);
            if (($window['kind'] ?? '') !== 'renewal') {
                continue;
            }
            // After a trial only until a payment before this one is on record
            $afterTrial = $plan['trialEndsAt'] !== null && Database::fetchOne('SELECT paymentID FROM tblPayments
                    WHERE subscriptionID = ? AND amount > 0 AND status IN (\'completed\', \'partially_refunded\', \'refunded\')
                      AND DATE(COALESCE(paidAt, createdAt)) < ?', [(int) $plan['subscriptionID'], $window['start']], 'is') === null;
            $what = match (true) {
                $window['changed'] => "Your plan has changed to {$plan['tierName']} and the first payment for it has been taken.",
                $afterTrial => "Your free trial of the {$plan['tierName']} plan has ended and the first payment has been taken.",
                default => "Your {$plan['tierName']} plan has been paid for another year.",
            };
            $sent += (int) self::once($plan, 'cooling_off', $window['start'], 'cooling_off', [
                'planName'    => $plan['tierName'],
                'what'        => $what,
                'lastDay'     => SubscriptionBilling::day($window['lastDay']),
                'withdrawURL' => self::url('/settings/withdraw'),
                'seller'      => CheckoutTerms::sellerLine(),
            ]);
        }

        return $sent;
    }

    private static function confirmations(string $since, int $limit): int
    {
        // The agreed words join the plan a moment after it is made: give that an hour
        $rows = Database::fetchAll(self::FROM . self::BOUGHT . " AND s.createdAt >= ? AND s.subscriptionStatus <> 'pending'
              AND NOT EXISTS (SELECT 1 FROM tblPlanNotices n WHERE n.subscriptionID = s.subscriptionID AND n.kind = 'confirmed')
              AND NOT EXISTS (SELECT 1 FROM tblWithdrawals w WHERE w.subscriptionID = s.subscriptionID)
              AND (s.createdAt < UTC_TIMESTAMP() - INTERVAL 1 HOUR
                   OR EXISTS (SELECT 1 FROM tblRenewalChoices c WHERE c.subscriptionID = s.subscriptionID))
            ORDER BY s.subscriptionID LIMIT {$limit}", [$since], 's');
        $sent = 0;
        foreach ($rows as $plan) {
            // The first words agreed to for this plan: those it was bought with
            $words = Database::fetchOne('SELECT wording FROM tblRenewalChoices WHERE subscriptionID = ? ORDER BY choiceID LIMIT 1',
                [(int) $plan['subscriptionID']], 'i')['wording']
                ?? $plan['tierName'] . ': ' . CheckoutTerms::money($plan['amount'], (string) $plan['currency']) . ' ('
                    . $plan['billingCycle'] . ').';
            $sent += (int) self::once($plan, 'confirmed', substr((string) $plan['createdAt'], 0, 10), 'plan_confirmed', [
                'planName'    => $plan['tierName'],
                'terms'       => $words,
                'seller'      => CheckoutTerms::sellerLine(),
                'billingURL'  => self::url('/settings/billing'),
                'withdrawal'  => CheckoutTerms::withdrawalWords(),
                'modelForm'   => CheckoutTerms::modelForm(),
            ]);
        }

        return $sent;
    }

    /**
     * Before every renewal and before a trial's first payment. Yearly plans get
     * an earlier one too. Only for plans a provider will really charge.
     */
    private static function reminders(int $limit): int
    {
        // Neither can be switched off: 0 or less counts as 1 day
        $short = max(1, (int) getSetting('payment.reminder_days', 7));
        $long = max($short, (int) getSetting('payment.reminder_days_yearly', 30));
        $due = "DATE_ADD(CURDATE(), INTERVAL IF(s.billingCycle = 'yearly', {$long}, {$short}) DAY)";
        $rows = Database::fetchAll(self::FROM . self::BOUGHT . " AND s.subscriptionStatus IN ('active', 'trial')
              AND s.autoRenew = 1 AND s.providerStopAsked IS NULL AND s.providerStoppedAt IS NULL
              AND s.paymentMethod IN ('paypal', 'stripe') AND COALESCE(s.paymentProviderSubscriptionID, '') <> ''
              AND IF(s.subscriptionStatus = 'trial', DATE(s.trialEndsAt), s.currentPeriodEnd) BETWEEN CURDATE() AND {$due}
              AND NOT EXISTS (SELECT 1 FROM tblPlanNotices n WHERE n.subscriptionID = s.subscriptionID
                    AND n.forDate = IF(s.subscriptionStatus = 'trial', DATE(s.trialEndsAt), s.currentPeriodEnd)
                    AND n.kind = IF(s.billingCycle = 'yearly' AND DATEDIFF(n.forDate, CURDATE()) > {$short},
                        'reminder_early', 'reminder'))
            ORDER BY s.currentPeriodEnd");
        $sent = 0;
        foreach ($rows as $plan) {
            if ($sent >= $limit) {
                break;
            }
            $date = SubscriptionBilling::paidUntil($plan);
            $days = (int) round((strtotime($date . ' UTC') - strtotime(gmdate('Y-m-d') . ' UTC')) / 86400);
            $early = $plan['billingCycle'] === 'yearly' && $days > $short;
            $view = SubscriptionBilling::providerView($plan);
            if ($view !== null && !$view['renews']) {
                continue; // off at the provider: the daily check will record it
            }
            $currency = (string) ($view['currency'] ?? $plan['currency']);
            $amount = (float) ($view['price'] ?? $plan['amount']);
            $last = Database::fetchOne("SELECT amount, currency FROM tblPayments WHERE subscriptionID = ? AND amount > 0
                    AND status IN ('completed', 'partially_refunded', 'refunded') ORDER BY paymentID DESC LIMIT 1",
                [(int) $plan['subscriptionID']], 'i');
            $every = $plan['billingCycle'] === 'yearly' ? 'year' : 'month';
            $trial = $plan['subscriptionStatus'] === 'trial';
            // With a change of plan waiting, the next payment is on the new terms
            $next = PlanChanges::nextTerms($plan);
            $planName = $next['tierName'] ?? $plan['tierName'];
            if ($next !== null) {
                [$amount, $currency] = [(float) $next['price'], $next['currency']];
                $every = $next['cycle'] === 'yearly' ? 'year' : 'month';
            }
            $money = CheckoutTerms::money($amount, $currency);
            $sent += (int) self::once($plan, $early ? 'reminder_early' : 'reminder', $date, 'renewal_reminder', [
                'planName'    => $planName,
                'what'        => match (true) {
                    $trial => "Your free trial of the {$plan['tierName']} plan ends and the first payment is taken.",
                    $next !== null && $planName === $plan['tierName'] => "Your {$planName} plan changes to being paid every {$every} "
                        . 'and the first payment for that is taken.',
                    $next !== null => "Your {$plan['tierName']} plan changes to {$planName} and the first payment for it is taken.",
                    default => "Your {$plan['tierName']} plan renews automatically and a payment is taken.",
                },
                // With a change waiting, the first new-plan payment is due on the paid-to date, even
                // when the provider already names the payment after it
                'renewalDate' => SubscriptionBilling::day($next !== null ? $date : max($view['next'] ?? '', $date)),
                'amount'      => $money,
                'before'      => $last === null ? 'Nothing has been paid yet.'
                    : 'Your last payment was ' . CheckoutTerms::money($last['amount'], (string) $last['currency'])
                        . ($amount > (float) $last['amount'] + 0.004 && $currency === $last['currency']
                            ? ': this one is more.' : '.'),
                'after'       => "{$money} every {$every} until it is turned off or cancelled.",
                'billingURL'  => self::url('/settings/billing'),
                'withdrawal'  => CheckoutTerms::withdrawalWords(),
                'seller'      => CheckoutTerms::sellerLine(),
            ]);
        }

        return $sent;
    }

    private static function endings(string $since, int $limit): int
    {
        $ended = 'COALESCE(s.endDate, DATE(s.cancelledAt))';
        // The failed-payment steps, a refund and a withdrawal send their own
        $rows = Database::fetchAll(self::FROM . self::BOUGHT . " AND s.subscriptionStatus IN ('cancelled', 'expired')
              AND {$ended} BETWEEN GREATEST(DATE(?), DATE_SUB(CURDATE(), INTERVAL 30 DAY)) AND CURDATE()
              AND COALESCE(s.cancellationReason, '') NOT IN (?, ?, ?)
              AND (s.trialEndsAt IS NOT NULL OR EXISTS (SELECT 1 FROM tblPayments p WHERE p.subscriptionID = s.subscriptionID
                    AND p.status IN ('completed', 'partially_refunded')))
              AND NOT EXISTS (SELECT 1 FROM tblPlanNotices n WHERE n.subscriptionID = s.subscriptionID
                    AND n.kind = 'ended' AND n.forDate = {$ended})
            ORDER BY s.subscriptionID LIMIT {$limit}",
            [$since, SubscriptionRenewals::UNPAID_REASON, SubscriptionRenewals::REFUNDED_REASON,
                SubscriptionRenewals::WITHDRAWN_REASON], 'ssss');
        $sent = 0;
        foreach ($rows as $plan) {
            $date = (string) ($plan['endDate'] ?? substr((string) $plan['cancelledAt'], 0, 10));
            $sent += (int) self::once($plan, 'ended', $date, 'plan_ended', [
                'planName'   => $plan['tierName'],
                'endDate'    => SubscriptionBilling::day($date),
                'afterwards' => implode(' ', Entitlements::afterwards((int) $plan['userID'], (int) $plan['tierID'])),
                'billingURL' => self::url('/settings/billing'),
            ]);
        }

        return $sent;
    }

    /**
     * The customer has turned renewal off or cancelled: tell them at once,
     * saying if the provider has not confirmed it. Never stops the caller.
     */
    public static function renewalStopped(int $subscriptionID, bool $cancelled, string $status): void
    {
        try {
            $plan = Database::fetchOne(self::FROM . "s.subscriptionID = ? AND u.accountStatus <> 'deleted'",
                [$subscriptionID], 'i');
            if ($plan !== null) {
                self::once($plan, $cancelled ? 'cancelled' : 'renewal_off', gmdate('Y-m-d'), 'renewal_off', [
                    'planName'   => $plan['tierName'],
                    'change'     => $cancelled ? 'subscription cancelled' : 'automatic renewal turned off',
                    'status'     => implode(' ', array_merge([$status],
                        Entitlements::afterwards((int) $plan['userID'], (int) $plan['tierID']))),
                    'billingURL' => self::url('/settings/billing'),
                ]);
            }
        } catch (\Throwable $e) {
            app_log('🚨 [PlanNotices] no e-mail that renewal stopped for ' . $subscriptionID . ': ' . $e->getMessage());
        }
    }

    /** Renewal is on again, so turning it off later today is news again */
    public static function renewalResumed(int $subscriptionID): void
    {
        Database::query("DELETE FROM tblPlanNotices WHERE subscriptionID = ? AND kind = 'renewal_off'", [$subscriptionID], 'i');
    }

    /**
     * Record the notice and queue its e-mail, together or not at all.
     *
     * @param array $plan A row with subscriptionID, userID, email and displayName
     * @return bool True when this call queued it
     */
    public static function once(array $plan, string $kind, string $forDate, string $template, array $variables): bool
    {
        Database::beginTransaction();
        try {
            Database::query('INSERT IGNORE INTO tblPlanNotices (subscriptionID, userID, kind, forDate) VALUES (?, ?, ?, ?)',
                [(int) $plan['subscriptionID'], (int) $plan['userID'], $kind, $forDate], 'iiss');
            if (Database::getAffectedRows() === 1 && EmailService::sendTemplateEmail((string) $plan['email'], $template,
                $variables + ['displayName' => $plan['displayName'] ?: 'there'], (int) $plan['userID'], 3)) {
                Database::commit();
                return true;
            }
            Database::rollback();
        } catch (\Throwable $e) {
            Database::rollback();
            app_log("🚨 [PlanNotices] {$kind} for subscription {$plan['subscriptionID']} not queued: " . $e->getMessage());
        }

        return false;
    }

    public static function url(string $path): string
    {
        return rtrim((string) getSetting('app.url', 'https://signula.id'), '/') . $path;
    }
}
