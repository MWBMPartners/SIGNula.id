<?php
/**
 * ============================================================================
 * ↩️ SIGNula - Withdrawing from a purchase (#220 step 9)
 * ============================================================================
 *
 * The one place that decides when a buyer may withdraw and what follows. Every
 * buyer gets the same right. In order: the withdrawal is saved and the plan
 * ended together, the acknowledgement is queued, the provider is told to stop,
 * and the payment is refunded through Refunds. The billing job finishes what is
 * left, so the withdrawal stands even when a provider is down.
 *
 * Windows (what the law requires is to be confirmed by a lawyer):
 *   initial  from the day of purchase
 *   renewal  from the first payment after a free trial, and from each yearly
 *            renewal
 * Each is promised as 14 days from the day after, and accepted up to the end
 * of day 17, to cover time zones, weekends and holidays.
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

require_once __DIR__ . DIRECTORY_SEPARATOR . 'Refunds.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'PlanNotices.php';

class Withdrawals
{
    public const DAYS_PROMISED = 14;
    private const DAYS_ACCEPTED = 17;

    /** A payment recorded this long after a plan began is not its purchase */
    public const PURCHASE_DAYS = 30;

    /** How often a refund the provider certainly did not make is asked again */
    private const ATTEMPTS = 3;

    private const PLANS = "SELECT s.*, t.tierName FROM tblSubscriptions s
        JOIN tblSubscriptionTiers t ON t.tierID = s.tierID
        WHERE s.userID = ? AND s.subscriptionStatus <> 'pending' AND s.paymentMethod IN ('paypal', 'stripe', 'crypto')
          AND s.tierID NOT IN (" . SubscriptionRenewals::FREE_TIERS_SQL . ')';

    /**
     * The window this plan is in on $on, whether it still runs or not, or null.
     *
     * @return array{kind: string, start: string, changed: bool, lastDay: string}|null Days are Y-m-d, UTC
     */
    public static function window(array $plan, ?string $on = null): ?array
    {
        $on ??= gmdate('Y-m-d');
        $id = (int) $plan['subscriptionID'];
        if (in_array($plan['cancellationReason'], [SubscriptionRenewals::WITHDRAWN_REASON, SubscriptionRenewals::REFUNDED_REASON], true)
            || Database::fetchOne('SELECT withdrawalID FROM tblWithdrawals WHERE subscriptionID = ?', [$id], 'i') !== null) {
            return null;
        }
        $starts = [['initial', substr((string) $plan['createdAt'], 0, 10)]];
        $payments = array_values(array_filter(self::payments($id),
            static fn (array $p): bool => !str_starts_with((string) $p['description'], 'Subscription adjustment')));
        $trial = $plan['trialEndsAt'] !== null;
        // A trial's first payment, and any yearly payment well after the purchase
        // (by date: a first year free by code leaves no earlier payment). The
        // first payment for a changed plan too, whatever its period: until then
        // payments are judged by the period the plan had before the change
        $changes = Database::fetchAll("SELECT paymentID, fromCycle, toCycle FROM tblPlanChanges
              WHERE subscriptionID = ? AND status = 'applied' AND paymentID IS NOT NULL ORDER BY paymentID", [$id], 'i');
        $changed = array_column($changes, 'paymentID');
        $cycle = $changes[0]['fromCycle'] ?? $plan['billingCycle'];
        $after = gmdate('Y-m-d', strtotime($starts[0][1] . ' UTC') + self::PURCHASE_DAYS * 86400);
        foreach ($payments as $i => $payment) {
            $isChange = in_array($payment['paymentID'], $changed, false);
            if ($isChange) {
                $cycle = $changes[array_search($payment['paymentID'], $changed, false)]['toCycle'];
            }
            if ($isChange || ($trial && $i === 0) || ($cycle === 'yearly' && self::dayOf($payment) > $after)) {
                $starts[] = ['renewal', self::dayOf($payment), $isChange];
            }
        }

        $open = null;
        foreach ($starts as $one) {
            [$kind, $start] = $one;
            $end = gmdate('Y-m-d', strtotime($start . ' UTC') + self::DAYS_ACCEPTED * 86400);
            if ($start <= $on && $on <= $end && ($open === null || $start > $open['start'])) {
                $open = ['kind' => $kind, 'start' => $start, 'changed' => $one[2] ?? false,
                    'lastDay' => gmdate('Y-m-d', strtotime($start . ' UTC') + self::DAYS_PROMISED * 86400)];
            }
        }

        return $open;
    }

    /** @return list<array{plan: array, window: array}> what this person may withdraw from */
    public static function open(int $userID, ?string $on = null): array
    {
        $open = [];
        foreach (Database::fetchAll(self::PLANS . ' ORDER BY s.subscriptionID DESC', [$userID], 'i') as $plan) {
            $window = self::window($plan, $on);
            if ($window !== null) {
                $open[] = ['plan' => $plan, 'window' => $window];
            }
        }

        return $open;
    }

    /**
     * What would be given back: all that is left of the payments the window covers.
     *
     * @return list<array> payment rows
     */
    public static function covered(int $subscriptionID, array $window): array
    {
        return array_values(array_filter(self::payments($subscriptionID),
            static fn (array $p): bool => $window['kind'] === 'initial' || self::dayOf($p) >= $window['start']));
    }

    /** covered(), counting what this withdrawal has already sent back as still owed */
    private static function owed(int $subscriptionID, array $window): array
    {
        return array_map(static function (array $p): array {
            $p['refundAmount'] = (float) $p['refundAmount'] - (float) Database::fetchOne(
                "SELECT COALESCE(SUM(amount), 0) AS sum FROM tblPaymentRefunds
                  WHERE paymentID = ? AND origin = 'customer' AND status = 'done'", [(int) $p['paymentID']], 'i')['sum'];

            return $p;
        }, self::covered($subscriptionID, $window));
    }

    /**
     * PayPal is billing this new plan but no payment has reached us yet (it
     * tells us after the plan starts; a card plan starts only once paid for). A payment of nothing on record
     * means nothing was taken.
     */
    public static function awaiting(int $subscriptionID, array $window): bool
    {
        return $window['kind'] === 'initial' && Database::fetchOne(
            "SELECT s.subscriptionID FROM tblSubscriptions s
              WHERE s.subscriptionID = ? AND s.trialEndsAt IS NULL AND s.paymentMethod = 'paypal'
                AND COALESCE(s.paymentProviderSubscriptionID, '') <> ''
                AND NOT EXISTS (SELECT 1 FROM tblPayments p WHERE p.subscriptionID = s.subscriptionID
                      AND p.status IN ('completed', 'partially_refunded', 'refunded'))",
            [$subscriptionID], 'i') !== null;
    }

    public static function amountWords(array $payments): string
    {
        $sums = [];
        foreach ($payments as $p) {
            $left = (float) $p['amount'] - (float) $p['refundAmount'];
            if ($left > 0.004) {
                $sums[$p['currency']] = ($sums[$p['currency']] ?? 0) + $left;
            }
        }

        return implode(' and ', array_map(static fn ($currency, $sum): string => CheckoutTerms::money($sum, $currency),
            array_keys($sums), $sums));
    }

    /**
     * The customer confirms (or an administrator records what they sent).
     * Safe to send twice: the first one counts.
     *
     * @param string|null $received When it reached us (Y-m-d H:i:s, UTC), when not now
     * @return array{success: bool, message: string}
     */
    public static function confirm(int $userID, int $subscriptionID, string $name, string $email,
        ?int $recordedBy = null, ?string $received = null): array
    {
        $no = static fn (string $message): array => ['success' => false, 'message' => $message];
        $name = mb_substr(trim($name), 0, 255);
        $email = trim($email);
        if ($name === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return $no('Enter your name and an e-mail address for the receipt. Nothing has been changed yet.');
        }
        $received ??= gmdate('Y-m-d H:i:s');

        $saved = SubscriptionBilling::locked($userID, static function () use ($userID, $subscriptionID, $name, $email, $recordedBy, $received, $no): array {
            $plan = Database::fetchOne(self::PLANS . ' AND s.subscriptionID = ?', [$userID, $subscriptionID], 'ii');
            $before = $plan === null ? null
                : Database::fetchOne('SELECT * FROM tblWithdrawals WHERE subscriptionID = ?', [$subscriptionID], 'i');
            if ($before !== null) {
                return ['success' => true, 'id' => (int) $before['withdrawalID'],
                    'message' => "Your withdrawal was already received. Reference {$before['reference']}."];
            }
            $window = $plan === null ? null : self::window($plan, substr($received, 0, 10));
            if ($window === null) {
                return $no('The time to withdraw from this plan is over, or there is no such plan. '
                    . 'If you think this is wrong, please write to us.');
            }
            $reference = 'W-' . strtoupper(bin2hex(random_bytes(6)));
            $bought = SubscriptionBilling::day(substr((string) $plan['createdAt'], 0, 10));
            $statement = "I withdraw from my contract for the {$plan['tierName']} plan, bought on {$bought}.";

            Database::beginTransaction();
            try {
                Database::query(
                    'INSERT INTO tblWithdrawals (reference, userID, subscriptionID, windowKind, windowStart, name, email,
                        statement, receivedAt, recordedBy) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [$reference, $userID, $subscriptionID, $window['kind'], $window['start'], $name, $email,
                        $statement, $received, $recordedBy],
                    'siissssssi'
                );
                $id = (int) Database::getLastInsertId();
                // The reason keeps a late payment from bringing the plan back
                Database::query(
                    "UPDATE tblSubscriptions SET subscriptionStatus = 'cancelled', cancelledAt = COALESCE(cancelledAt, UTC_TIMESTAMP()),
                        cancellationReason = ?, autoRenew = 0, endDate = CURDATE(), nextBillingDate = NULL
                      WHERE subscriptionID = ?",
                    [SubscriptionRenewals::WITHDRAWN_REASON, $subscriptionID], 'si');
                SubscriptionBilling::dropChange($subscriptionID);
                Database::commit();
            } catch (\Throwable $e) {
                Database::rollback();
                throw $e;
            }
            ActivityLogger::log($userID, 'subscription_withdrawn', 'payment', 'warning',
                'Withdrawal ' . $reference . ' received for subscription #' . $subscriptionID,
                ['subscriptionID' => $subscriptionID, 'recordedBy' => $recordedBy]);

            return ['success' => true, 'id' => $id, 'new' => true, 'message' => "We have received your withdrawal. "
                . "Reference {$reference}. The plan has ended. A receipt is on its way to {$email}."];
        }) ?? $no('Another change to your account is being made. Nothing has been changed yet: please try again.');

        if (!empty($saved['new'])) {
            // What follows may fail; the billing job then does it
            try {
                self::finish($saved['id']);
                if (class_exists('WebhookManager')) {
                    WebhookManager::dispatch('subscription.cancelled', ['subscriptionID' => $subscriptionID,
                        'userID' => $userID, 'immediate' => true, 'reason' => SubscriptionRenewals::WITHDRAWN_REASON]);
                }
            } catch (\Throwable $e) {
                app_log('🚨 [Withdrawals] withdrawal ' . $saved['id'] . ' is saved but not finished: ' . $e->getMessage());
            }
        }

        return ['success' => $saved['success'], 'message' => $saved['message']];
    }

    /** Acknowledge, stop the payments and refund. Safe to run again. */
    public static function finish(int $withdrawalID): void
    {
        $row = Database::fetchOne("SELECT * FROM tblWithdrawals WHERE withdrawalID = ? AND refundState = 'pending'",
            [$withdrawalID], 'i');
        if ($row === null) {
            return;
        }
        $id = (int) $row['subscriptionID'];
        $window = ['kind' => $row['windowKind'], 'start' => $row['windowStart']];
        $awaiting = self::awaiting($id, $window);
        $acknowledged = self::acknowledge($row, self::amountWords(self::owed($id, $window)), $awaiting);
        SubscriptionBilling::stopAtProvider($id);

        $state = 'done';
        $note = null;
        $payments = self::covered($id, $window);
        foreach ($payments as $payment) {
            $outcome = self::refund($row, $payment);
            if ($outcome === 'manual') {
                [$state, $note] = ['manual', 'Payment ' . $payment['paymentID'] . ' could not be refunded from here'];
            } elseif ($outcome === 'later' && $state === 'done') {
                $state = 'pending';
            }
        }
        if ($payments === []) {
            // Open until the payment appears; after 14 days a person must look
            if (!$awaiting) {
                $state = 'nothing';
            } elseif (time() - strtotime($row['receivedAt'] . ' UTC') < self::DAYS_PROMISED * 86400) {
                $state = 'pending';
            } else {
                [$state, $note] = ['manual', 'No payment has reached us: check at the provider and refund any taken'];
            }
        }
        if ($state === 'manual') {
            ActivityLogger::log((int) $row['userID'], 'withdrawal_refund_by_hand', 'payment', 'critical',
                'Withdrawal ' . $row['reference'] . ' must be refunded by hand: see /admin/payments/withdrawals',
                ['subscriptionID' => $id]);
        }
        // One recorded while the others were being refunded keeps it open
        if (($state === 'done' || $state === 'nothing') && array_filter(self::covered($id, $window),
            static fn (array $p): bool => $p['status'] !== 'refunded') !== []) {
            $state = 'pending';
        }
        // Not closed until the buyer has been told
        if ($acknowledged && $state !== 'pending') {
            Database::query("UPDATE tblWithdrawals SET refundState = ?, note = ?,
                              finishedAt = NOW() WHERE withdrawalID = ? AND refundState = 'pending'", [$state, $note, $withdrawalID], 'ssi');
        }
    }

    /** @return string 'done', 'later' or 'manual' */
    private static function refund(array $withdrawal, array $payment): string
    {
        $paymentID = (int) $payment['paymentID'];
        if ($payment['status'] === 'refunded') {
            return 'done';
        }
        if (Refunds::refusal($payment) !== null) {
            return 'manual';
        }
        // A failed request moved no money, so it is safe to ask again, slowly
        $failed = Database::fetchOne("SELECT COUNT(*) AS n,
                COALESCE(MAX(createdAt) > NOW() - INTERVAL 1 HOUR, 0) AS recent
              FROM tblPaymentRefunds WHERE paymentID = ? AND origin = 'customer' AND status = 'failed'", [$paymentID], 'i');
        if ((int) $failed['n'] >= self::ATTEMPTS) {
            return 'manual';
        }
        if ((int) $failed['recent'] === 1) {
            return 'later';
        }
        $answer = Refunds::forWithdrawal($paymentID, 'withdraw-' . $withdrawal['reference'] . '-' . $paymentID
            . '-' . (int) $failed['n']);

        return $answer['status'] === 'done' ? 'done' : 'later';
    }

    /** Queue the acknowledgement, once. @return bool Whether it is queued */
    private static function acknowledge(array $row, string $amount, bool $awaiting): bool
    {
        $id = (int) $row['subscriptionID'];
        $sent = 'SELECT noticeID FROM tblPlanNotices WHERE subscriptionID = ? AND kind = \'withdrawal\'';
        if (Database::fetchOne($sent, [$id], 'i') === null) {
            PlanNotices::once(
                ['subscriptionID' => $id, 'userID' => $row['userID'], 'email' => $row['email'], 'displayName' => $row['name']],
                'withdrawal', (string) $row['windowStart'], 'withdrawal_received', [
                    'reference'  => $row['reference'],
                    'receivedAt' => gmdate('j F Y \a\t H:i', strtotime($row['receivedAt'] . ' UTC')) . ' UTC',
                    'name'       => $row['name'],
                    'email'      => $row['email'],
                    'statement'  => $row['statement'],
                    'refundNote' => match (true) {
                        $amount !== '' => "We will refund {$amount} within " . self::DAYS_PROMISED . ' days, to the way you paid.',
                        $awaiting => 'Your payment provider has not yet told us of your payment. Any payment taken for this '
                            . 'plan will be refunded in full within ' . self::DAYS_PROMISED . ' days, to the way you paid.',
                        default => 'Nothing is owed back: nothing has been paid that is not already refunded.',
                    },
                ]);
        }

        return Database::fetchOne($sent, [$id], 'i') !== null;
    }

    /** A provider took money for a plan already withdrawn from */
    public static function moneyAfter(int $subscriptionID, float $amount, string $currency, string $reference): void
    {
        // Old news of a payment already on record is not new money
        if (Database::fetchOne('SELECT paymentID FROM tblPayments WHERE transactionID = ? AND status = \'refunded\'',
            [$reference], 's') !== null) {
            return;
        }
        $note = mb_substr('Money taken after withdrawal: ' . $currency . ' ' . number_format($amount, 2) . ' ('
            . $reference . '). Refund it at the provider.', 0, 255);
        // One still open is refunded by the billing job once the money is recorded
        Database::query("UPDATE tblWithdrawals SET note = ?, refundState = 'manual'
                          WHERE subscriptionID = ? AND refundState <> 'pending'", [$note, $subscriptionID], 'si');
        if (Database::getAffectedRows() === 0) {
            return;
        }
        ActivityLogger::log(null, 'withdrawal_money_after', 'payment', 'critical',
            'Subscription #' . $subscriptionID . ': ' . $note, ['subscriptionID' => $subscriptionID]);
    }

    /**
     * The billing job's step.
     *
     * @return array{looked: int, byHand: int}
     */
    public static function run(): array
    {
        // All of them: ones waiting for a payment must not hold back newer ones
        $rows = Database::fetchAll("SELECT withdrawalID FROM tblWithdrawals WHERE refundState = 'pending'
              ORDER BY withdrawalID");
        foreach ($rows as $row) {
            try {
                self::finish((int) $row['withdrawalID']);
            } catch (\Throwable $e) {
                app_log('🚨 [Withdrawals] withdrawal ' . $row['withdrawalID'] . ' not finished: ' . $e->getMessage());
            }
        }
        // A payment completed after its withdrawal was closed is not lost sight of;
        // one closed as owing nothing is wrong whenever money shows
        foreach (Database::fetchAll("SELECT DISTINCT w.subscriptionID, p.amount, p.currency, p.transactionID
               FROM tblWithdrawals w JOIN tblPayments p ON p.subscriptionID = w.subscriptionID
              WHERE p.status = 'completed' AND p.amount > 0 AND (w.refundState = 'nothing'
                    OR (w.refundState = 'done' AND COALESCE(p.paidAt, p.createdAt) >= w.finishedAt))") as $late) {
            self::moneyAfter((int) $late['subscriptionID'], (float) $late['amount'], (string) $late['currency'],
                (string) $late['transactionID']);
        }

        return ['looked' => count($rows), 'byHand' => (int) Database::fetchOne(
            "SELECT COUNT(*) AS n FROM tblWithdrawals WHERE refundState = 'manual'")['n']];
    }

    /** Money taken for a plan, refunded or not */
    private static function payments(int $subscriptionID): array
    {
        return Database::fetchAll("SELECT * FROM tblPayments WHERE subscriptionID = ? AND amount > 0
              AND status IN ('completed', 'partially_refunded', 'refunded') ORDER BY paymentID", [$subscriptionID], 'i');
    }

    private static function dayOf(array $payment): string
    {
        return substr((string) ($payment['paidAt'] ?? $payment['createdAt']), 0, 10);
    }
}
