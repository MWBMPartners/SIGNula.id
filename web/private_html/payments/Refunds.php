<?php
/**
 * ============================================================================
 * 💸 Refunds: the one place a refund is asked for or recorded (#220 step 8)
 * ============================================================================
 *
 * One row in tblPaymentRefunds per refund. The rules:
 *   - The row is saved (and committed) before the provider is contacted.
 *   - A payment only says money went back once the provider says so ('done').
 *   - No clear answer is left as 'asked' and is never sent again blindly:
 *     settle() asks the provider what happened.
 *
 * @package    SIGNula
 * @subpackage Payments
 */

if (!defined('SIGNULA_INIT')) {
    die('Direct access not permitted');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'PaymentManager.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'SubscriptionBilling.php';

class Refunds
{
    private const PROVIDERS = ['stripe' => 'Stripe', 'paypal' => 'PayPal'];

    /** What a row may move to. A failure the provider itself reported is final. */
    private const MOVES = [
        'asked'   => ['pending', 'done', 'failed'],
        'pending' => ['done', 'failed'],
        'done'    => ['failed'],
        'failed'  => ['pending', 'done'],
    ];

    /** Money on its way back that the payment does not show yet */
    public static function waiting(int $paymentID): float
    {
        return (float) (Database::fetchOne(
            "SELECT COALESCE(SUM(amount), 0) AS sum FROM tblPaymentRefunds WHERE paymentID = ? AND status IN ('asked', 'pending')",
            [$paymentID],
            'i'
        )['sum'] ?? 0);
    }

    /** Why this payment cannot be refunded from here, or null when it can */
    public static function refusal(array $payment): ?string
    {
        if (!isset(self::PROVIDERS[strtolower((string) $payment['paymentProvider'])])
            || ($payment['paymentContext'] ?? 'signula_direct') !== 'signula_direct') {
            return 'This payment cannot be refunded from here. Refund it where it was paid.';
        }
        if (!in_array($payment['status'], ['completed', 'partially_refunded'], true)) {
            return 'There is nothing left to refund on this payment.';
        }

        return null;
    }

    /**
     * An administrator asks for money to go back.
     *
     * @param string $requestKey   One random key per refund window: a repeat gets the first answer
     * @param float  $seenRefunded What the window showed as already refunded
     * @return array{success: bool, status: string, message: string}
     */
    public static function ask(int $paymentID, float $amount, string $reason, bool $endPlan, string $requestKey, float $seenRefunded, int $adminID): array
    {
        if (!preg_match('/^[A-Za-z0-9-]{16,64}$/', $requestKey)) {
            return ['success' => false, 'status' => 'refused', 'message' => 'Please close the refund window and open it again.'];
        }

        return self::request($paymentID, round($amount, 2), $reason, $endPlan, $requestKey, $seenRefunded, $adminID, 'admin');
    }

    /**
     * Give back all that is left of a payment a customer has withdrawn from.
     * The same key is never sent twice: a repeat gets the first answer.
     *
     * @return array{success: bool, status: string, message: string} status also
     *         'refused' when it cannot be asked yet
     */
    public static function forWithdrawal(int $paymentID, string $requestKey): array
    {
        return self::request($paymentID, null, 'Withdrawn by the customer', false, $requestKey, null, null, 'customer');
    }

    /** @param float|null $amount Null: all that has not been refunded */
    private static function request(int $paymentID, ?float $amount, string $reason, bool $endPlan, string $requestKey,
        ?float $seenRefunded, ?int $adminID, string $origin): array
    {
        $no = static fn (string $message): array => ['success' => false, 'status' => 'refused', 'message' => $message];
        $payment = Database::fetchOne('SELECT userID FROM tblPayments WHERE paymentID = ?', [$paymentID], 'i');
        if (!$payment) {
            return $no('Payment not found.');
        }

        $answer = SubscriptionBilling::locked((int) $payment['userID'], static function () use ($no, $paymentID, $amount, $reason, $endPlan, $requestKey, $seenRefunded, $adminID, $origin): array {
            $byKey = 'SELECT * FROM tblPaymentRefunds WHERE requestKey = ?';
            $before = Database::fetchOne($byKey, [$requestKey], 's');
            if ($before !== null) {
                return (int) $before['paymentID'] === $paymentID ? self::answer($before)
                    : $no('Please close the refund window and open it again.');
            }
            self::settle($paymentID);

            Database::beginTransaction();
            try {
                $payment = Database::fetchOne('SELECT * FROM tblPayments WHERE paymentID = ? FOR UPDATE', [$paymentID], 'i');
                $refunded = (float) ($payment['refundAmount'] ?? 0);
                $why = self::refusal($payment);
                if ($why === null && Database::fetchOne(
                    "SELECT refundID FROM tblPaymentRefunds WHERE paymentID = ? AND status IN ('asked', 'pending') LIMIT 1", [$paymentID], 'i')) {
                    $why = 'An earlier refund of this payment is not confirmed yet. Do not refund it again.';
                }
                $amount ??= round((float) $payment['amount'] - $refunded, 2);
                if ($why === null && $seenRefunded !== null && abs($refunded - $seenRefunded) > 0.004) {
                    $why = 'This payment has changed since you opened it. Reload the page and look again.';
                }
                if ($why === null && ($amount <= 0 || $amount > round((float) $payment['amount'] - $refunded, 2))) {
                    $why = 'Enter an amount above zero and no more than ' . number_format((float) $payment['amount'] - $refunded, 2) . '.';
                }
                if ($why !== null) {
                    Database::rollback();
                    return $no($why);
                }
                Database::query(
                    "INSERT INTO tblPaymentRefunds (paymentID, userID, amount, currency, endPlan, reason, requestedBy, requestKey, origin, triedAt)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())",
                    [$paymentID, (int) $payment['userID'], $amount, $payment['currency'], (int) $endPlan, mb_substr($reason, 0, 500), $adminID, $requestKey, $origin],
                    'iidsisiss'
                );
                $id = (int) Database::getLastInsertId();
                Database::commit();
            } catch (\Throwable $e) {
                Database::rollback();
                throw $e;
            }

            $class = self::provider((string) $payment['paymentProvider']);
            $sent = $class::sendRefund((string) $payment['transactionID'], (float) $amount, (string) $payment['currency'], $requestKey);
            if ($sent['status'] !== 'unknown') {
                self::apply($id, $sent['status'], $sent['id'], $sent['error']);
            } else {
                Database::query('UPDATE tblPaymentRefunds SET error = ? WHERE refundID = ?', [mb_substr((string) $sent['error'], 0, 255), $id], 'si');
            }

            return self::answer(Database::fetchOne($byKey, [$requestKey], 's'));
        });

        return $answer ?? $no('Another change to this account is being made. Please try again.');
    }

    /** @return array{success: bool, status: string, message: string} */
    private static function answer(array $row): array
    {
        $message = [
            'done'    => 'Refunded.',
            'pending' => 'The provider has accepted the refund but has not finished it. Do not refund it again.',
            'asked'   => 'Not confirmed. Do not refund again: we will find out what happened.',
            'failed'  => 'Not refunded: ' . ($row['error'] ?: 'the provider refused it') . '.',
        ][$row['status']];

        return ['success' => $row['status'] === 'done' || $row['status'] === 'pending', 'status' => $row['status'], 'message' => $message];
    }

    private static function provider(string $name): string
    {
        $class = self::PROVIDERS[strtolower($name)] . 'Provider';
        require_once __DIR__ . DIRECTORY_SEPARATOR . $class . '.php';

        return $class;
    }

    /**
     * A provider says money went back: a refund made on its own site, or news
     * of one of ours.
     *
     * @param float|null $total Everything refunded so far, when the provider says
     * @param float      $part  Otherwise, the amount of this one refund
     * @return bool False when it cannot be recorded yet, so it should be sent again
     * @throws \RuntimeException On a database fault (nothing is changed)
     */
    public static function announced(int $paymentID, ?float $total, float $part, ?string $providerRefundID, string $reason): bool
    {
        $payment = Database::fetchOne('SELECT userID FROM tblPayments WHERE paymentID = ?', [$paymentID], 'i');
        if (!$payment) {
            return false;
        }

        return SubscriptionBilling::locked((int) $payment['userID'], static function () use ($paymentID, $total, $part, $providerRefundID, $reason): bool {
            // Ours are settled first, so one refund is never counted twice
            self::settle($paymentID);

            $finish = null;
            Database::beginTransaction();
            try {
                $payment = Database::fetchOne('SELECT * FROM tblPayments WHERE paymentID = ? FOR UPDATE', [$paymentID], 'i');
                if (!$payment || !in_array($payment['status'], ['completed', 'partially_refunded', 'refunded'], true)) {
                    Database::rollback();
                    return false;
                }
                $known = $providerRefundID === null ? null
                    : Database::fetchOne('SELECT * FROM tblPaymentRefunds WHERE providerRefundID = ? FOR UPDATE', [$providerRefundID], 's');
                $old = (array) (json_decode((string) ($payment['metadata'] ?? ''), true)['providerRefunds'] ?? []);
                if ($known !== null) {
                    if ($known['status'] === 'pending') {
                        self::move($payment, $known, 'done');
                        $finish = (int) $known['refundID'];
                    }
                } elseif ($providerRefundID === null || !in_array($providerRefundID, $old, true)) {
                    // One of ours still unconfirmed could be part of this figure
                    if (Database::fetchOne("SELECT refundID FROM tblPaymentRefunds WHERE paymentID = ? AND status = 'asked' LIMIT 1", [$paymentID], 'i')) {
                        Database::rollback();
                        return false;
                    }
                    $held = (float) ($payment['refundAmount'] ?? 0) + self::waiting($paymentID);
                    $new = round(min((float) $payment['amount'], $total ?? $held + $part) - $held, 2);
                    if ($new > 0) {
                        // A provider refund is the current period's if the whole payment is now back
                        $whole = round($held + $new, 2) >= round((float) $payment['amount'], 2);
                        Database::query(
                            "INSERT INTO tblPaymentRefunds (paymentID, userID, amount, currency, origin, endPlan, reason, requestKey, providerRefundID)
                             VALUES (?, ?, ?, ?, 'provider', ?, ?, ?, ?)",
                            [$paymentID, (int) $payment['userID'], $new, $payment['currency'], (int) $whole, mb_substr($reason, 0, 500), bin2hex(random_bytes(16)), $providerRefundID],
                            'iidsisss'
                        );
                        $row = Database::fetchOne('SELECT * FROM tblPaymentRefunds WHERE refundID = ?', [(int) Database::getLastInsertId()], 'i');
                        self::move($payment, $row, 'done');
                        $finish = (int) $row['refundID'];
                    }
                }
                Database::commit();
            } catch (\Throwable $e) {
                Database::rollback();
                throw $e;
            }
            if ($finish !== null) {
                self::finish($finish);
            }

            return true;
        }) ?? false;
    }

    /**
     * The provider says what became of one refund.
     *
     * @return bool False when we hold no refund of that description
     */
    public static function report(int $paymentID, string $providerRefundID, string $status, float $amount, string $requestKey = ''): bool
    {
        $row = Database::fetchOne('SELECT refundID FROM tblPaymentRefunds WHERE providerRefundID = ?', [$providerRefundID], 's')
            ?? ($requestKey === '' ? null : Database::fetchOne(
                'SELECT refundID FROM tblPaymentRefunds WHERE paymentID = ? AND requestKey = ? AND providerRefundID IS NULL',
                [$paymentID, $requestKey], 'is'));
        // One made on the provider's site and known only from a running total
        if ($row === null && $status === 'failed') {
            $row = Database::fetchOne(
                "SELECT refundID FROM tblPaymentRefunds WHERE paymentID = ? AND origin = 'provider' AND providerRefundID IS NULL
                    AND status = 'done' AND amount = ? ORDER BY refundID DESC LIMIT 1", [$paymentID, $amount], 'id');
        }
        if ($row === null) {
            // A failure told before the refund itself: kept, so that a charge
            // message still showing the money as returned is checked first
            if ($status === 'failed') {
                Database::query(
                    "INSERT IGNORE INTO tblPaymentRefunds (paymentID, userID, amount, currency, status, origin, requestKey, providerRefundID, finishedAt)
                     SELECT paymentID, userID, ?, currency, 'failed', 'provider', ?, ?, NOW() FROM tblPayments WHERE paymentID = ?",
                    [$amount, bin2hex(random_bytes(16)), $providerRefundID, $paymentID], 'dssi');
            }
            return false;
        }
        self::apply((int) $row['refundID'], $status, $providerRefundID, null);

        return true;
    }

    /**
     * A failure can be told before we hold the refund, and an older charge
     * message then records the money as returned from Stripe's running total,
     * with no reference. A later failure message finds only the note kept of
     * the first one. This is the refund that message has still to undo, or null.
     */
    public static function countedAfterFailure(int $paymentID, string $providerRefundID, float $amount): ?int
    {
        $told = Database::fetchOne("SELECT refundID FROM tblPaymentRefunds
              WHERE providerRefundID = ? AND status = 'failed' AND origin = 'provider'", [$providerRefundID], 's');
        $row = $told === null ? null : Database::fetchOne(
            "SELECT refundID FROM tblPaymentRefunds WHERE paymentID = ? AND origin = 'provider' AND providerRefundID IS NULL
                AND status = 'done' AND amount = ? ORDER BY refundID DESC LIMIT 1", [$paymentID, $amount], 'id');

        return $row === null ? null : (int) $row['refundID'];
    }

    /**
     * Undo that refund, but only when Stripe now shows less returned than we do
     * by at least its amount: another refund of the same size may be genuine.
     */
    public static function undoCounted(int $refundID, float $returnedAtStripe): void
    {
        $row = Database::fetchOne('SELECT r.amount, p.refundAmount FROM tblPaymentRefunds r
              JOIN tblPayments p ON p.paymentID = r.paymentID WHERE r.refundID = ?', [$refundID], 'i');
        if ($row !== null && $returnedAtStripe + (float) $row['amount'] <= (float) $row['refundAmount'] + 0.004) {
            self::apply($refundID, 'failed', null, null);
        }
    }

    /** Move one row on, with the payment it belongs to, and do what follows */
    private static function apply(int $refundID, string $to, ?string $providerRefundID, ?string $error): void
    {
        $row = Database::fetchOne('SELECT paymentID FROM tblPaymentRefunds WHERE refundID = ?', [$refundID], 'i');
        Database::beginTransaction();
        try {
            $payment = Database::fetchOne('SELECT * FROM tblPayments WHERE paymentID = ? FOR UPDATE', [(int) $row['paymentID']], 'i');
            $row = Database::fetchOne('SELECT * FROM tblPaymentRefunds WHERE refundID = ? FOR UPDATE', [$refundID], 'i');
            $from = $row['status'];
            if ($providerRefundID !== null && $row['providerRefundID'] === null) {
                Database::query('UPDATE tblPaymentRefunds SET providerRefundID = ? WHERE refundID = ?', [$providerRefundID, $refundID], 'si');
            }
            // 'failed' with a provider's reference came from the provider
            $moved = in_array($to, self::MOVES[$from], true) && !($from === 'failed' && $row['providerRefundID'] !== null);
            if ($moved) {
                self::move($payment, $row, $to, $error);
            }
            Database::commit();
        } catch (\Throwable $e) {
            Database::rollback();
            throw $e;
        }
        if ($moved && $to === 'done') {
            self::finish($refundID);
        } elseif ($moved && $to === 'failed' && $from === 'done') {
            self::undo($row);
        }
    }

    /** Inside a transaction that holds the payment row */
    private static function move(array $payment, array $row, string $to, ?string $error = null): void
    {
        Database::query('UPDATE tblPaymentRefunds SET status = ?, error = ? WHERE refundID = ?',
            [$to, $error === null ? null : mb_substr($error, 0, 255), (int) $row['refundID']], 'ssi');
        $change = $to === 'done' ? (float) $row['amount'] : ($row['status'] === 'done' ? -(float) $row['amount'] : 0.0);
        if ($change === 0.0) {
            return;
        }
        $paid = (float) $payment['amount'];
        $after = round(max(0.0, min($paid, (float) ($payment['refundAmount'] ?? 0) + $change)), 2);
        Database::query(
            'UPDATE tblPayments SET status = ?, refundAmount = ?, refundedAt = IF(? > 0, NOW(), NULL), refundReason = ? WHERE paymentID = ?',
            [$after <= 0 ? 'completed' : ($after < $paid ? 'partially_refunded' : 'refunded'), $after, $after,
                $row['reason'] ?? $payment['refundReason'], (int) $payment['paymentID']],
            'sddsi'
        );
    }

    /** What follows a refund that is done. Safe to run again: the billing job does. */
    public static function finish(int $refundID): void
    {
        $row = Database::fetchOne("SELECT * FROM tblPaymentRefunds WHERE refundID = ? AND status = 'done' AND finishedAt IS NULL", [$refundID], 'i');
        if ($row === null) {
            return;
        }
        // These first, so that they are tried again if they fail. The money has
        // gone either way, so a fault here is not the caller's to report
        try {
            if ((int) $row['endPlan'] === 1) {
                self::endPlan($row);
            }
            require_once __DIR__ . DIRECTORY_SEPARATOR . 'InvoiceManager.php';
            InvoiceManager::createCreditNote($refundID);
        } catch (\Throwable $e) {
            app_log('🚨 [Refunds] refund ' . $refundID . ' is done but not finished: ' . $e->getMessage());
            return;
        }
        // Claimed before anything is sent, so messages go once
        Database::query('UPDATE tblPaymentRefunds SET finishedAt = NOW() WHERE refundID = ? AND finishedAt IS NULL', [$refundID], 'i');
        if (Database::getAffectedRows() !== 1) {
            return;
        }
        self::announce($row);
    }

    /**
     * Whether a payment paid for the period its plan is in now, and is the only
     * money that did (a double charge refunded leaves the plan on).
     */
    public static function coversCurrentPeriod(array $payment): bool
    {
        $plan = empty($payment['subscriptionID']) ? null : Database::fetchOne(
            'SELECT subscriptionID FROM tblSubscriptions WHERE subscriptionID = ? AND userID = ?',
            [(int) $payment['subscriptionID'], (int) $payment['userID']], 'ii');
        if ($plan === null || str_starts_with((string) ($payment['description'] ?? ''), 'Subscription adjustment')) {
            return false;
        }

        // The period each payment of this plan renewed it to; none for the first
        $rows = Database::fetchAll(
            "SELECT p.paymentID, p.status, p.description, JSON_UNQUOTE(COALESCE(JSON_EXTRACT(b.detail, '$.paidTo'),
                    JSON_EXTRACT(b.detail, '$.newPeriodEnd'))) AS renewedTo
               FROM tblPayments p
               LEFT JOIN tblBillingAttempts b ON b.subscriptionID = p.subscriptionID AND b.action = 'webhook_renewal'
                    AND b.status = 'succeeded' AND JSON_UNQUOTE(JSON_EXTRACT(b.detail, '$.paymentID')) = p.paymentID
              WHERE p.subscriptionID = ?",
            [(int) $payment['subscriptionID']], 'i');
        $renewedTo = array_column($rows, 'renewedTo', 'paymentID')[(int) $payment['paymentID']] ?? null;
        // The furthest any renewal (a free one too) has paid; null when none has.
        // Not the plan's end date, which can be set later than anything paid for
        $furthest = Database::fetchOne(
            "SELECT MAX(LEFT(JSON_UNQUOTE(COALESCE(JSON_EXTRACT(detail, '$.paidTo'), JSON_EXTRACT(detail, '$.newPeriodEnd'))), 10)) AS d
               FROM tblBillingAttempts WHERE subscriptionID = ? AND action = 'webhook_renewal' AND status = 'succeeded'",
            [(int) $payment['subscriptionID']], 'i')['d'] ?? null;
        if ($renewedTo === null ? $furthest !== null : substr((string) $renewedTo, 0, 10) < (string) $furthest) {
            return false;
        }
        foreach ($rows as $other) {
            if ((int) $other['paymentID'] !== (int) $payment['paymentID']
                && in_array($other['status'], ['completed', 'partially_refunded'], true)
                && !str_starts_with((string) $other['description'], 'Subscription adjustment')
                && $other['renewedTo'] === $renewedTo) {
                return false;
            }
        }

        return true;
    }

    /**
     * A full refund of the current period ends the plan and its renewal. Safe to
     * run again; an unconfirmed stop at the provider is retried by the billing job.
     */
    private static function endPlan(array $row): void
    {
        $payment = Database::fetchOne('SELECT * FROM tblPayments WHERE paymentID = ?', [(int) $row['paymentID']], 'i');
        if ($payment['status'] !== 'refunded' || !self::coversCurrentPeriod($payment)) {
            return;
        }
        $id = (int) $payment['subscriptionID'];
        $ended = SubscriptionBilling::locked((int) $row['userID'], static function () use ($id): bool {
            Database::query(
                "UPDATE tblSubscriptions SET subscriptionStatus = 'cancelled', cancelledAt = COALESCE(cancelledAt, NOW()),
                    cancellationReason = ?, autoRenew = 0, endDate = CURDATE(), nextBillingDate = NULL
                  WHERE subscriptionID = ? AND subscriptionStatus NOT IN ('cancelled', 'expired')",
                [SubscriptionRenewals::REFUNDED_REASON, $id], 'si');

            return Database::getAffectedRows() === 1;
        });
        if ($ended === null) {
            throw new \RuntimeException('The plan could not be ended yet');
        }
        SubscriptionBilling::stopAtProvider($id);
        if ($ended) {
            ActivityLogger::log((int) $row['userID'], 'subscription_cancelled', 'payment', 'info',
                'Plan ended: its current period was refunded', ['subscriptionID' => $id]);
            if (class_exists('WebhookManager')) {
                WebhookManager::dispatch('subscription.cancelled', ['subscriptionID' => $id, 'userID' => (int) $row['userID'],
                    'immediate' => true, 'reason' => SubscriptionRenewals::REFUNDED_REASON]);
            }
        }
    }

    private static function announce(array $row): void
    {
        $payment = Database::fetchOne('SELECT * FROM tblPayments WHERE paymentID = ?', [(int) $row['paymentID']], 'i');
        self::email($row, $payment);
        ActivityLogger::log((int) $row['userID'], 'payment_refunded', 'payment', 'warning',
            'Refunded: ' . $row['currency'] . ' ' . $row['amount'],
            // Not the reason: it is typed text, and the log outlives the account
            ['paymentID' => (int) $row['paymentID'], 'refundAmount' => (float) $payment['refundAmount']]);
        if (class_exists('WebhookManager')) {
            WebhookManager::dispatch('payment.refunded', [
                'paymentID' => (int) $row['paymentID'],
                'userID' => (int) $row['userID'],
                'refundAmount' => (float) $payment['refundAmount'],
                'isPartial' => $payment['status'] === 'partially_refunded',
                'reason' => $row['reason'],
            ]);
        }
    }

    /** Tell the customer. Nothing is sent for a deleted account. */
    private static function email(array $row, array $payment): void
    {
        $user = Database::fetchOne("SELECT email, displayName FROM tblUsers WHERE userID = ? AND accountStatus <> 'deleted'", [(int) $row['userID']], 'i');
        if ($user === null) {
            return;
        }
        $note = Database::fetchOne('SELECT invoiceID, invoiceNumber FROM tblInvoices WHERE refundID = ?', [(int) $row['refundID']], 'i');
        $why = Database::fetchOne('SELECT cancellationReason FROM tblSubscriptions WHERE subscriptionID = ?',
            [(int) $payment['subscriptionID']], 'i')['cancellationReason'] ?? null;
        $ended = $why === SubscriptionRenewals::WITHDRAWN_REASON
            || ((int) $row['endPlan'] === 1 && $why === SubscriptionRenewals::REFUNDED_REASON);
        try {
            require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'email' . DIRECTORY_SEPARATOR . 'EmailService.php';
            EmailService::sendTemplateEmail($user['email'], 'refund_issued', [
                'displayName'  => $user['displayName'],
                'currency'     => $row['currency'],
                'amount'       => number_format((float) $row['amount'], 2),
                'description'  => $payment['description'] ?? 'your payment',
                'planNote'     => $ended ? 'Your plan has ended and will not renew.' : 'Your plan is not changed.',
                'documentName' => $note === null ? 'Your billing page' : 'Credit note ' . $note['invoiceNumber'],
                'documentURL'  => $note === null ? rtrim((string) getSetting('app.url', 'https://signula.id'), '/') . '/settings/billing'
                    : InvoiceManager::url((int) $note['invoiceID']),
            ], (int) $row['userID'], 5);
        } catch (\Throwable $e) {
            app_log('🚨 [Refunds] no e-mail for refund ' . $row['refundID'] . ': ' . $e->getMessage());
        }
    }

    /** The provider took back a refund we had recorded as done */
    private static function undo(array $row): void
    {
        Database::query("UPDATE tblInvoices SET status = 'void', voidedAt = NOW() WHERE refundID = ?", [(int) $row['refundID']], 'i');
        ActivityLogger::log((int) $row['userID'], 'payment_refund_failed', 'payment', 'critical',
            'A refund of ' . $row['currency'] . ' ' . $row['amount'] . ' did not reach the customer',
            ['paymentID' => (int) $row['paymentID'], 'refundID' => (int) $row['refundID']]);
    }

    /**
     * Ask the providers about refunds with no final answer, and finish any that
     * are done. Run by the billing job, and before a payment is touched again.
     *
     * @return int How many rows were looked at
     */
    public static function settle(?int $paymentID = null): int
    {
        $of = $paymentID === null ? '' : ' AND r.paymentID = ' . $paymentID;
        $open = Database::fetchAll(
            "SELECT r.*, p.paymentProvider, p.transactionID, TIMESTAMPDIFF(SECOND, COALESCE(r.triedAt, r.createdAt), NOW()) AS age
               FROM tblPaymentRefunds r JOIN tblPayments p ON p.paymentID = r.paymentID
              WHERE r.status IN ('asked', 'pending'){$of} ORDER BY r.refundID LIMIT 50"
        );
        foreach ($open as $row) {
            $class = self::provider((string) $row['paymentProvider']);
            $found = $class::findRefund((string) $row['transactionID'], $row);
            if ($found !== null) {
                self::apply((int) $row['refundID'], $found['status'], $found['id'], $found['error'] ?? null);
            }
        }
        foreach (Database::fetchAll("SELECT r.refundID FROM tblPaymentRefunds r WHERE r.status = 'done' AND r.finishedAt IS NULL{$of} LIMIT 50") as $row) {
            self::finish((int) $row['refundID']);
        }

        return count($open);
    }
}
