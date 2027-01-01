<?php
/**
 * ============================================================================
 * 🗑️ SIGNula - Account Manager (GDPR Compliance)
 * ============================================================================
 *
 * Handles GDPR Article 17 (Right to Erasure) and Article 20 (Right to Data
 * Portability) operations: account deletion with grace period, data export
 * to JSON, and scheduled deletion processing.
 *
 * All methods are static (matching project conventions).
 *
 * PHP Version: 8.3+
 *
 * @package    SIGNula
 * @subpackage Auth
 * @version    1.0.0
 * @link       https://gdpr-info.eu/art-17-gdpr/
 * @link       https://gdpr-info.eu/art-20-gdpr/
 * @see        _database/migrations/021_account_deletion_export.sql
 *
 * Copyright (c) 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
 * ============================================================================
 */

// 🚫 Prevent direct access
if (!defined('SIGNULA_INIT')) {
    http_response_code(403);
    die('Direct access not permitted');
}

// App logout hooks (not every entry point uses the autoloader)
require_once __DIR__ . '/LogoutService.php';

class AccountManager
{
    // ========================================================================
    // 🗑️ ACCOUNT DELETION
    // ========================================================================

    /**
     * 🗑️ Request Account Deletion
     *
     * Initiates the account deletion process with a configurable grace period.
     * During the grace period, the user can cancel the request by logging in.
     *
     * @param int    $userID   The user's ID
     * @param string $password The user's current password (verification)
     * @param string $reason   Optional reason for deletion
     * @return array ['success' => bool, 'message' => string, 'scheduled_for' => string|null]
     *
     * @see https://gdpr-info.eu/art-17-gdpr/ — Right to Erasure
     */
    public static function requestAccountDeletion(
        int $userID,
        string $password,
        string $reason = ''
    ): array {
        try {
            // 🔍 Fetch user data
            $user = Database::fetchOne(
                "SELECT * FROM tblUsers WHERE userID = ? AND deletedAt IS NULL",
                [$userID],
                'i'
            );

            if (!$user) {
                return ['success' => false, 'message' => 'User not found.', 'scheduled_for' => null];
            }

            // 🔐 Verify password
            $check = Auth::confirmPassword($userID, $password);
            if (!$check['success']) {
                if (class_exists('ActivityLogger')) {
                    // 🐛 B-066: ActivityLogger::log()'s real signature has no
                    // $activityResult/$activityDetails params — mapped to
                    // $description (see settings/profile.php's B-066 fix for
                    // the full explanation of why the old named args fatal).
                    ActivityLogger::log(
                        userID: $userID,
                        activityType: 'account_deletion_failed',
                        description: 'Incorrect password during account deletion request'
                    );
                }
                return ['success' => false, 'message' => 'Incorrect password.', 'scheduled_for' => null];
            }

            // 🔍 Check if deletion already requested
            // (The date the age rule sets on a waiting account is not a request
            // of theirs: theirs replaces it, so that an approval cannot undo it)
            $waiting = ($user['ageStatus'] ?? null) === 'waiting_parent' && $user['deletionReason'] === 'age_rule'
                && !empty($user['deletionScheduledFor']);
            if (!empty($user['deletionRequestedAt']) && !$waiting) {
                return ['success' => false, 'message' => 'Account deletion already requested.', 'scheduled_for' => null];
            }

            // ⏰ Calculate deletion date (grace period)
            $graceDays = (int) getSetting('gdpr.deletion.grace_period_days', 30);
            $deletionDate = new DateTime();
            $deletionDate->modify("+{$graceDays} days");
            if ($waiting) {
                // Never later than the date already set
                $deletionDate = min($deletionDate, new DateTime((string) $user['deletionScheduledFor']));
            }
            $deletionDateStr = $deletionDate->format('Y-m-d H:i:s');
            // The date may be sooner than the usual period (a waiting account)
            $daysLeft = $waiting ? max(0, (int) ceil(($deletionDate->getTimestamp() - time()) / 86400)) : $graceDays;

            // 💾 Update user record
            $sanitizedReason = SecurityUtils::sanitizeString($reason);
            Database::query(
                "UPDATE tblUsers
                 SET deletionRequestedAt = NOW(),
                     deletionScheduledFor = ?,
                     deletionReason = ?
                 WHERE userID = ?",
                // Their own "age_rule" must not look like the age rule's. Only
                // the exact text does: the comparisons are made byte for byte
                [$deletionDateStr, $sanitizedReason === 'age_rule' || $sanitizedReason === '' ? null : $sanitizedReason,
                    $userID],
                'ssi'
            );

            // 📝 Log activity
            // 🐛 B-066: mapped to $description — see the password-verify
            // failure branch above for the full explanation.
            if (class_exists('ActivityLogger')) {
                ActivityLogger::log(
                    userID: $userID,
                    activityType: 'account_deletion_requested',
                    description: 'Account deletion requested, scheduled for ' . $deletionDateStr
                );
            }

            // 📧 Send confirmation email
            if (class_exists('EmailService')) {
                $baseURL = getSetting('url.base', 'https://SIGNula.id');
                EmailService::sendTemplateEmail($user['email'], 'account_deletion_requested', [
                    'displayName'  => $user['displayName'] ?? 'User',
                    'deletionDate' => $deletionDate->format('j F Y'),
                    'gracePeriod'  => (string) $daysLeft,
                    'loginUrl'     => $baseURL . '/login',
                ]);
            }

            // 📧 Notify admin if configured
            $notifyAdmin = getSetting('gdpr.deletion.notify_admin', 'true');
            if ($notifyAdmin === 'true' || $notifyAdmin === '1') {
                $adminEmail = getSetting('admin.email', '');
                if (!empty($adminEmail) && class_exists('EmailService')) {
                    EmailService::queueEmail(
                        recipientEmail: $adminEmail,
                        subject: 'Account Deletion Request — User #' . $userID,
                        bodyText: "User {$user['email']} (ID: {$userID}) has requested account deletion.\nScheduled for: {$deletionDateStr}\nReason: " . ($sanitizedReason ?: 'Not provided'),
                        priority: 3
                    );
                }
            }

            // ✋ Renewal stops now, not in 30 days (#220): a failure is kept on the
            // plan and the billing job asks again. The request itself stands.
            // After the e-mails, so a slow provider does not hold them back
            $renewal = ['had' => false, 'confirmed' => true];
            try {
                require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'payments' . DIRECTORY_SEPARATOR . 'PaymentManager.php';
                require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'payments' . DIRECTORY_SEPARATOR . 'SubscriptionBilling.php';
                $renewal = SubscriptionBilling::stopForDeletionRequest($userID);
            } catch (\Throwable $e) {
                app_log('🚨 Renewal not stopped at deletion request for account ' . $userID . ': ' . $e->getMessage());
                $renewal = ['had' => true, 'confirmed' => false];
            }
            $renewalNote = !$renewal['had'] ? '' : ($renewal['confirmed']
                ? ' Automatic renewal has been stopped, so nothing more will be taken. '
                    . (empty($renewal['ended']) ? 'Paid features stay on until the date you have paid to.'
                        : 'A plan whose payment was overdue has ended.')
                : ' We could not confirm with your payment provider that automatic renewal is stopped, '
                    . 'so a payment could still be taken. We keep trying; please contact support if you are charged.');
            if (!empty($renewal['unfinished'])) {
                $renewalNote .= ' A PayPal subscription you started and did not finish could not be cancelled. '
                    . 'If it takes a payment, we stop its renewal.';
            }

            return [
                'success'       => true,
                'message'       => ($waiting
                    ? 'Account deletion scheduled for ' . $deletionDate->format('j F Y') . '. You can cancel before then.'
                    : "Account deletion scheduled. You have {$graceDays} days to cancel.") . $renewalNote,
                'scheduled_for' => $deletionDateStr,
            ];

        } catch (Exception $e) {
            if (class_exists('ErrorLogger')) {
                ErrorLogger::logError('Exception', $e->getMessage(), $e->getFile(), $e->getLine());
            }
            return ['success' => false, 'message' => 'An error occurred. Please try again.', 'scheduled_for' => null];
        }
    }

    /**
     * What is true about renewal once a deletion request is cancelled. It is
     * never turned back on for them; only a plan that was turned off, not
     * cancelled for good, can be turned on again.
     */
    private static function renewalAfterCancelledDeletion(int $userID): string
    {
        try {
            require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'payments' . DIRECTORY_SEPARATOR . 'SubscriptionBilling.php';
            $off = $gone = $unsure = false;
            foreach (Database::fetchAll(
                "SELECT * FROM tblSubscriptions WHERE userID = ? AND paymentProviderSubscriptionID IS NOT NULL
                    AND paymentMethod IN ('paypal', 'stripe')",
                [$userID],
                'i'
            ) as $plan) {
                $running = $plan['subscriptionStatus'] === 'paused' || SubscriptionBilling::isRunning($plan);
                if ($plan['providerStoppedAt'] === null) {
                    // Not confirmed: it may yet be cancelled for good, so nothing is offered
                    $unsure = $unsure || !SubscriptionBilling::stopConfirmed($plan);
                    $off = $off || (SubscriptionBilling::stopConfirmed($plan) && !SubscriptionBilling::overdue($plan));
                } else {
                    // Running, or ended only just now by the stop
                    $gone = $gone || $running || ($plan['cancellationReason'] === SubscriptionRenewals::STOPPED_REASON
                        && (string) $plan['endDate'] >= gmdate('Y-m-d', strtotime('-31 days')));
                }
            }

            return ($unsure ? ' Automatic renewal has not been turned back on. We have not had confirmation from your '
                    . 'payment provider that it is stopped, so a payment may still be taken. We keep trying; the Billing page '
                    . 'shows where your plan stands.'
                    : ($off ? ' Automatic renewal has not been turned back on: you can turn it on yourself on the Billing page.' : ''))
                . ($gone ? ' A subscription that was cancelled for good cannot be turned on again: you can buy again once '
                    . 'that plan has ended.' : '');
        } catch (\Throwable $e) {
            app_log('🚨 Renewal not described after a cancelled deletion for account ' . $userID . ': ' . $e->getMessage());
            return ' Automatic renewal has not been turned back on. Please check the Billing page.';
        }
    }

    /**
     * ↩️ Cancel Account Deletion
     *
     * Cancels a pending account deletion request.
     *
     * @param int $userID The user's ID
     * @return array ['success' => bool, 'message' => string]
     */
    public static function cancelAccountDeletion(int $userID): array
    {
        try {
            Database::query(
                "UPDATE tblUsers
                 SET deletionRequestedAt = NULL,
                     deletionScheduledFor = NULL,
                     deletionReason = NULL
                 WHERE userID = ? AND deletionRequestedAt IS NOT NULL AND deletedAt IS NULL
                 AND (deletionReason IS NULL OR BINARY deletionReason <> ?)",
                // A closure by the age rule (#170) is not the person's to cancel
                [$userID, 'age_rule'],
                'is'
            );

            if (Database::getAffectedRows() === 0) {
                return ['success' => false, 'message' => 'No pending deletion request found.'];
            }

            // 🎂 Still waiting for a parent: that date applies again (#170)
            $message = 'Account deletion cancelled successfully.';
            require_once __DIR__ . DIRECTORY_SEPARATOR . 'AgeGate.php';
            if (AgeRule::ready()) {
                AgeGate::scheduleWaitingDeletion($userID);
                $still = Database::fetchOne(
                    "SELECT deletionScheduledFor AS d FROM tblUsers
                     WHERE userID = ? AND ageStatus = 'waiting_parent'",
                    [$userID],
                    'i'
                )['d'] ?? null;
                if ($still !== null) {
                    $message = 'Your request is cancelled. Unless a parent or guardian approves it, this account '
                        . 'will still be deleted on ' . date('j F Y', strtotime($still)) . '.';
                }
            }

            $message .= self::renewalAfterCancelledDeletion($userID);

            // 🐛 B-066: mapped to $description — see requestAccountDeletion()'s
            // password-verify failure branch above for the full explanation.
            if (class_exists('ActivityLogger')) {
                ActivityLogger::log(
                    userID: $userID,
                    activityType: 'account_deletion_cancelled',
                    description: 'Account deletion request cancelled by user'
                );
            }

            return ['success' => true, 'message' => $message];

        } catch (Exception $e) {
            if (class_exists('ErrorLogger')) {
                ErrorLogger::logError('Exception', $e->getMessage(), $e->getFile(), $e->getLine());
            }
            return ['success' => false, 'message' => 'An error occurred. Please try again.'];
        }
    }

    /**
     * ⏰ Process Scheduled Deletions
     *
     * Finds all accounts past their grace period and permanently deletes them.
     * Should be called via cron job or admin CLI script.
     *
     * @return array ['processed' => int, 'deleted' => int, 'errors' => int]
     */
    public static function processScheduledDeletions(): array
    {
        $result = ['processed' => 0, 'deleted' => 0, 'errors' => 0];

        try {
            // 🔍 Find accounts past their scheduled deletion date
            $pendingDeletions = Database::fetchAll(
                "SELECT userID, email, displayName
                 FROM tblUsers
                 WHERE deletionScheduledFor IS NOT NULL
                 AND deletionScheduledFor <= NOW()
                 AND deletedAt IS NULL",
                [],
                ''
            );

            foreach ($pendingDeletions as $user) {
                $result['processed']++;

                try {
                    // Looked at again under a row lock: it may have been
                    // cancelled, approved or deleted since the list was made
                    if (!self::permanentlyDeleteAccount($user['userID'], true)) {
                        continue;
                    }

                    // 📧 Send deletion completion email
                    if (class_exists('EmailService') && !empty($user['email'])) {
                        EmailService::sendTemplateEmail($user['email'], 'account_deletion_completed', []);
                    }

                    $result['deleted']++;

                } catch (Exception $e) {
                    $result['errors']++;
                    if (class_exists('ErrorLogger')) {
                        ErrorLogger::logError('Exception', 'Failed to delete account #' . $user['userID'] . ': ' . $e->getMessage(), $e->getFile(), $e->getLine());
                    }
                }
            }

        } catch (Exception $e) {
            if (class_exists('ErrorLogger')) {
                ErrorLogger::logError('Exception', $e->getMessage(), $e->getFile(), $e->getLine());
            }
        }

        return $result;
    }

    /**
     * 💀 Permanently Delete Account
     *
     * Hard-deletes or anonymises all user data. This is irreversible.
     * Data is removed from: tblUsers, tblUserSessions, tblVerificationTokens,
     * tblActivityLog (anonymised), tblUserMFA, tblWebAuthnCredentials,
     * tblOAuthAccounts, tblUserAvatars, tblUserPreferences, tblPasswordHistory.
     *
     * @param int  $userID    The user's ID
     * @param bool $onlyIfDue delete only if the scheduled date is still set and
     *                        has passed
     * @return bool false, having changed nothing, if $onlyIfDue and it is not
     * @throws RuntimeException If deletion fails
     */
    public static function permanentlyDeleteAccount(int $userID, bool $onlyIfDue = false): bool
    {
        Database::beginTransaction();

        try {
            // 🔒 Held until the end, so that a cancellation, an approval or a
            //    second run of the job waits for this one
            $row = Database::fetchOne(
                "SELECT *, (deletionScheduledFor <= NOW()) AS isDue FROM tblUsers WHERE userID = ? FOR UPDATE",
                [$userID],
                'i'
            );
            if ($onlyIfDue && !self::isStillDue($row)) {
                Database::rollback();

                return false;
            }

            // 🚪 While the apps' records still exist, tell them
            LogoutService::accountClosed($userID, 'account_deleted');

            // 🗑️ Delete sessions
            Database::query("DELETE FROM tblUserSessions WHERE userID = ?", [$userID], 'i');
            if (LogoutService::ready()) {
                Database::query("DELETE FROM tblOAuthSessions WHERE userID = ?", [$userID], 'i');
            }

            // 🗑️ Delete verification tokens
            Database::query("DELETE FROM tblVerificationTokens WHERE userID = ?", [$userID], 'i');

            // 🗑️ Delete MFA data
            Database::query("DELETE FROM tblUserMFA WHERE userID = ?", [$userID], 'i');

            // 🗑️ Delete WebAuthn credentials
            Database::query("DELETE FROM tblWebAuthnCredentials WHERE userID = ?", [$userID], 'i');

            // 🗑️ Delete OAuth linked accounts
            Database::query("DELETE FROM tblOAuthAccounts WHERE userID = ?", [$userID], 'i');

            // 🗑️ Delete avatars (and remove files)
            $avatars = Database::fetchAll(
                "SELECT avatarPath FROM tblUserAvatars WHERE userID = ?",
                [$userID],
                'i'
            );
            if (!empty($avatars)) {
                $uploadBase = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '_private'
                    . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'avatars';
                foreach ($avatars as $avatar) {
                    if (!empty($avatar['avatarPath'])) {
                        $filePath = $uploadBase . DIRECTORY_SEPARATOR . $avatar['avatarPath'];
                        if (file_exists($filePath)) {
                            @unlink($filePath);
                        }
                    }
                }
                Database::query("DELETE FROM tblUserAvatars WHERE userID = ?", [$userID], 'i');
            }

            // 🗑️ Delete password history
            Database::query("DELETE FROM tblPasswordHistory WHERE userID = ?", [$userID], 'i');

            // 🗑️ Delete user preferences
            Database::query("DELETE FROM tblUserPreferences WHERE userID = ?", [$userID], 'i');

            // 🗑️ Delete data export requests and files
            $exports = Database::fetchAll(
                "SELECT filePath FROM tblDataExportRequests WHERE userID = ?",
                [$userID],
                'i'
            );
            if (!empty($exports)) {
                $exportBase = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '_private'
                    . DIRECTORY_SEPARATOR . 'exports';
                foreach ($exports as $export) {
                    if (!empty($export['filePath'])) {
                        $filePath = $exportBase . DIRECTORY_SEPARATOR . $export['filePath'];
                        if (file_exists($filePath)) {
                            @unlink($filePath);
                        }
                    }
                }
                Database::query("DELETE FROM tblDataExportRequests WHERE userID = ?", [$userID], 'i');
            }

            // 🎂 The age rule (#170): a parent's approval of this account, with
            //    their address, and where the account stood
            require_once __DIR__ . DIRECTORY_SEPARATOR . 'ParentApproval.php';
            if (ParentApproval::ready()) {
                Database::query("DELETE FROM tblParentApprovals WHERE userID = ?", [$userID], 'i');
            }
            foreach (['ageStatus', 'childUntil', 'parentUntil', 'ageDeadline'] as $column) {
                if (array_key_exists($column, $row ?? [])) {
                    Database::query("UPDATE tblUsers SET {$column} = NULL WHERE userID = ?", [$userID], 'i');
                }
            }

            // 🔒 Anonymise activity log (don't delete — needed for audit)
            Database::query(
                "UPDATE tblActivityLog SET userID = NULL, ipAddress = 'REDACTED', userAgent = 'REDACTED'
                 WHERE userID = ?",
                [$userID],
                'i'
            );

            // 🛡️ G-004 §2.4: anonymise (NEVER delete) compliance records — the FACT of
            // consent / of a data-subject request must survive erasure for regulator
            // proof; the PII must not. Neither table has a hard FK to tblUsers by design.
            Database::query(
                "UPDATE tblConsentRecords SET userID = NULL, ipAddress = NULL, userAgent = 'REDACTED' WHERE userID = ?",
                [$userID], 'i'
            );
            Database::query(
                "UPDATE tblDataSubjectRequests SET userID = NULL, requesterEmail = NULL, ipAddress = NULL WHERE userID = ?",
                [$userID], 'i'
            );

            // 🔒 Anonymise payment records (financial records must be retained)
            Database::query(
                "UPDATE tblPayments SET ipAddress = 'REDACTED', userAgent = 'REDACTED'
                 WHERE userID = ?",
                [$userID],
                'i'
            );

            // The billing name and address on a payment go with the account,
            // except where they are the only copy behind a payment that took
            // money. Invoices keep theirs: tax records must be retained
            Database::query(
                "UPDATE tblPayments p SET p.metadata = JSON_REMOVE(p.metadata, '$.buyer')
                  WHERE p.userID = ? AND p.metadata IS NOT NULL
                    AND (p.status NOT IN ('completed', 'refunded', 'partially_refunded')
                         OR EXISTS (SELECT 1 FROM tblInvoices i WHERE i.paymentID = p.paymentID AND i.invoiceType <> 'credit_note'))",
                [$userID],
                'i'
            );

            // Refunds are money records and stay. What was written about why goes
            Database::query('UPDATE tblPaymentRefunds SET reason = NULL WHERE userID = ?', [$userID], 'i');
            Database::query('UPDATE tblPayments SET refundReason = NULL WHERE userID = ?', [$userID], 'i');

            // A withdrawal stays as a money record, without who it was
            Database::query(
                "UPDATE tblWithdrawals SET name = 'Deleted User', email = '', statement = '' WHERE userID = ?",
                [$userID],
                'i'
            );

            // 💀 Soft-delete the user (keep record for FK integrity)
            Database::query(
                "UPDATE tblUsers
                 SET email = CONCAT('deleted_', userID, '@redacted.local'),
                     username = CONCAT('deleted_', userID),
                     passwordHash = NULL,
                     passwordSalt = NULL,
                     firstName = 'Deleted',
                     lastName = 'User',
                     displayName = 'Deleted User',
                     phoneNumber = NULL,
                     dateOfBirth = NULL,
                     profilePicture = NULL,
                     accountStatus = 'deleted',
                     deletedAt = NOW(),
                     deletionRequestedAt = NULL,
                     deletionScheduledFor = NULL
                 WHERE userID = ?",
                [$userID],
                'i'
            );

            Database::commit();

            // 💳 Nobody keeps being charged for a deleted account. What PayPal or
            //    Stripe does not confirm now, the billing job tries again (#220)
            try {
                require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'payments' . DIRECTORY_SEPARATOR . 'SubscriptionBilling.php';
                SubscriptionBilling::stopForUser($userID);
            } catch (\Throwable $e) {
                error_log('Account deletion: payments not stopped yet for user ' . $userID . ': ' . $e->getMessage());
            }

            // 📝 Log (system-level, no userID since user is deleted)
            // 🐛 B-066: mapped to $description — see requestAccountDeletion()'s
            // password-verify failure branch above for the full explanation.
            if (class_exists('ActivityLogger')) {
                ActivityLogger::log(
                    userID: null,
                    activityType: 'account_permanently_deleted',
                    description: 'User account #' . $userID . ' permanently deleted per GDPR request'
                );
            }

            return true;

        } catch (Exception $e) {
            Database::rollback();
            throw new RuntimeException('Account deletion failed: ' . $e->getMessage(), 0, $e);
        }
    }

    /** @param array<string,mixed>|null $row the account, read under the lock */
    private static function isStillDue(?array $row): bool
    {
        if ($row === null || $row['deletedAt'] !== null || !(int) $row['isDue']) {
            return false;
        }

        // The age rule's own date counts only while the account is still shut
        // out by it: not once approved (#170)
        return $row['deletionReason'] !== 'age_rule' || !array_key_exists('ageStatus', $row)
            || in_array($row['ageStatus'], ['waiting_parent', 'refused', 'withdrawn'], true);
    }

    // ========================================================================
    // 📦 DATA EXPORT (Right to Data Portability)
    // ========================================================================

    /**
     * 📦 Export User Data
     *
     * Generates a JSON file containing all personal data for the user.
     * Implements GDPR Article 20 (Right to Data Portability).
     *
     * @param int    $userID   The user's ID
     * @param string $password The user's current password (verification)
     * @return array ['success' => bool, 'message' => string, 'export_id' => int|null]
     *
     * @see https://gdpr-info.eu/art-20-gdpr/ — Right to Data Portability
     */
    public static function exportUserData(int $userID, string $password): array
    {
        try {
            // 🔍 Fetch and verify user
            $user = Database::fetchOne(
                "SELECT * FROM tblUsers WHERE userID = ? AND deletedAt IS NULL",
                [$userID],
                'i'
            );

            if (!$user) {
                return ['success' => false, 'message' => 'User not found.', 'export_id' => null];
            }

            // 🔐 Verify password
            $check = Auth::confirmPassword($userID, $password);
            if (!$check['success']) {
                return ['success' => false, 'message' => 'Incorrect password.', 'export_id' => null];
            }

            // ⏰ Rate limiting — check for recent export request
            $rateLimitHours = (int) getSetting('gdpr.export.rate_limit_hours', 24);
            $recentExport = Database::fetchOne(
                "SELECT exportID FROM tblDataExportRequests
                 WHERE userID = ? AND requestedAt > DATE_SUB(NOW(), INTERVAL ? HOUR)
                 AND status IN ('pending', 'processing', 'completed')
                 ORDER BY requestedAt DESC LIMIT 1",
                [$userID, $rateLimitHours],
                'ii'
            );

            if ($recentExport) {
                return [
                    'success'   => false,
                    'message'   => "You can only request one export every {$rateLimitHours} hours.",
                    'export_id' => null,
                ];
            }

            // 📋 Collect all user data
            $exportData = self::collectUserData($userID, $user);

            // 💾 Generate export file
            $retentionHours = (int) getSetting('gdpr.export.retention_hours', 72);
            $downloadToken = bin2hex(random_bytes(32));
            $expiresAt = (new DateTime())->modify("+{$retentionHours} hours")->format('Y-m-d H:i:s');

            // 📂 Ensure export directory exists
            $exportDir = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '_private'
                . DIRECTORY_SEPARATOR . 'exports';
            if (!is_dir($exportDir)) {
                mkdir($exportDir, 0750, true);
            }

            // 📄 Write JSON file
            $fileName = 'export_' . $userID . '_' . date('Ymd_His') . '.json';
            $filePath = $exportDir . DIRECTORY_SEPARATOR . $fileName;
            $jsonContent = json_encode($exportData, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            file_put_contents($filePath, $jsonContent);

            $fileSize = filesize($filePath);
            $fileHash = hash_file('sha256', $filePath);

            // 💾 Record export request
            Database::query(
                "INSERT INTO tblDataExportRequests
                 (userID, status, filePath, fileSize, fileHash, downloadToken, ipAddress, completedAt, expiresAt)
                 VALUES (?, 'completed', ?, ?, ?, ?, ?, NOW(), ?)",
                [$userID, $fileName, $fileSize, $fileHash, $downloadToken, getClientIP(), $expiresAt],
                'isissss'
            );

            $exportID = Database::insertId();

            // 📧 Send notification email
            if (class_exists('EmailService')) {
                $baseURL = getSetting('url.base', 'https://SIGNula.id');
                EmailService::sendTemplateEmail($user['email'], 'data_export_ready', [
                    'displayName' => $user['displayName'] ?? 'User',
                    'downloadUrl' => $baseURL . '/settings/privacy?action=download_export&token=' . urlencode($downloadToken),
                    'expiryHours' => (string) $retentionHours,
                ]);
            }

            // 📝 Log
            // 🐛 B-066: mapped to $description — see requestAccountDeletion()'s
            // password-verify failure branch above for the full explanation.
            if (class_exists('ActivityLogger')) {
                ActivityLogger::log(
                    userID: $userID,
                    activityType: 'data_export_completed',
                    description: 'GDPR data export generated (' . number_format($fileSize) . ' bytes)'
                );
            }

            return [
                'success'   => true,
                'message'   => 'Your data export is ready for download.',
                'export_id' => $exportID,
            ];

        } catch (Exception $e) {
            if (class_exists('ErrorLogger')) {
                ErrorLogger::logError('Exception', $e->getMessage(), $e->getFile(), $e->getLine());
            }
            return ['success' => false, 'message' => 'An error occurred. Please try again.', 'export_id' => null];
        }
    }

    /**
     * 📋 Collect All User Data for Export
     *
     * Gathers data from all tables containing user information.
     * Sensitive fields (password hashes, tokens, secrets) are excluded.
     *
     * @param int   $userID The user's ID
     * @param array $user   The user's tblUsers row
     * @return array Structured data for JSON export
     */
    private static function collectUserData(int $userID, array $user): array
    {
        $data = [
            'export_metadata' => [
                'export_date'   => date('c'),
                'format'        => 'SIGNula GDPR Data Export v1.0',
                'user_id'       => $userID,
                'description'   => 'Complete personal data export per GDPR Article 20',
            ],
            'profile' => [
                'username'      => $user['username'] ?? null,
                'email'         => $user['email'] ?? null,
                'first_name'    => $user['firstName'] ?? null,
                'last_name'     => $user['lastName'] ?? null,
                'display_name'  => $user['displayName'] ?? null,
                'phone_number'  => $user['phoneNumber'] ?? null,
                'date_of_birth' => $user['dateOfBirth'] ?? null,
                'locale'        => $user['locale'] ?? null,
                'timezone'      => $user['timezone'] ?? null,
                'account_status' => $user['accountStatus'] ?? null,
                'email_verified' => (bool) ($user['emailVerified'] ?? false),
                'created_at'    => $user['createdAt'] ?? null,
                'last_login'    => $user['lastLoginAt'] ?? null,
            ],
        ];

        // 🎂 The age rule (#170). Never the parent's address: it is theirs
        if (($user['ageStatus'] ?? null) !== null) {
            $data['age_rule'] = [
                'status'                         => $user['ageStatus'],
                'under_18_protections_until'     => $user['childUntil'] ?? null,
                'parent_approval_needed_until'   => $user['parentUntil'] ?? null,
            ];
        }
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'ParentApproval.php';
        if (ParentApproval::ready()) {
            $approvals = Database::fetchAll(
                "SELECT approvedAt AS approved_at, withdrawnAt AS withdrawn_at FROM tblParentApprovals
                 WHERE userID = ? AND approvedAt IS NOT NULL ORDER BY approvalID",
                [$userID],
                'i'
            );
            if (!empty($approvals)) {
                $data['parent_approval'] = $approvals;
            }
        }

        // 📝 Activity log (last 1000 entries)
        // 🐛 B-066-class fix: tblActivityLog has NO `activityResult`/
        // `activityDetails` columns (verified against information_schema —
        // same real schema ActivityLogger::log() writes to: activityType,
        // severity, description, ipAddress, createdAt, ...). The old SELECT
        // referenced non-existent columns and fatalled with "Unknown column
        // 'activityResult' in 'field list'" on EVERY call, regardless of
        // whether the user had any activity rows — meaning exportUserData()
        // never actually completed successfully. Mapped to the real
        // columns; `success` is the closest real analogue to the intended
        // "activityResult" (though every row currently logs success=TRUE
        // unconditionally — see ActivityLogger::log(), a separate,
        // pre-existing, out-of-scope quirk).
        $activities = Database::fetchAll(
            "SELECT activityType, severity, success, description, ipAddress, createdAt
             FROM tblActivityLog WHERE userID = ? ORDER BY createdAt DESC LIMIT 1000",
            [$userID],
            'i'
        );
        $data['activity_log'] = $activities ?: [];

        // 🔐 MFA methods (no secrets)
        $mfaMethods = Database::fetchAll(
            "SELECT mfaType, isEnabled, isPrimary, lastUsedAt, createdAt
             FROM tblUserMFA WHERE userID = ?",
            [$userID],
            'i'
        );
        $data['mfa_methods'] = $mfaMethods ?: [];

        // 🔑 WebAuthn credentials (no private keys)
        // 🐛 B-066-class fix: tblWebAuthnCredentials has NO `credentialType`
        // column (verified against information_schema) — the real column
        // recording the credential's kind is `authenticatorType`
        // (ENUM('platform','cross-platform','unknown')).
        $passkeys = Database::fetchAll(
            "SELECT authenticatorType, deviceName, deviceType, lastUsedAt, createdAt
             FROM tblWebAuthnCredentials WHERE userID = ?",
            [$userID],
            'i'
        );
        $data['passkeys'] = $passkeys ?: [];

        // 🔗 Linked OAuth accounts
        // 🐛 B-066-class fix: tblOAuthAccounts has NO `providerEmail`/
        // `providerDisplayName` columns (verified against
        // information_schema) — the real columns are `email`/`displayName`.
        $linkedAccounts = Database::fetchAll(
            "SELECT provider, email, displayName, linkedAt
             FROM tblOAuthAccounts WHERE userID = ?",
            [$userID],
            'i'
        );
        $data['linked_accounts'] = $linkedAccounts ?: [];

        // 🖥️ Sessions (last 50)
        $sessions = Database::fetchAll(
            "SELECT deviceType, deviceName, browserName, osName, ipAddress, createdAt, expiresAt
             FROM tblUserSessions WHERE userID = ? ORDER BY createdAt DESC LIMIT 50",
            [$userID],
            'i'
        );
        $data['sessions'] = $sessions ?: [];

        // 💳 Payments
        $payments = Database::fetchAll(
            "SELECT paymentMethod, amount, currency, taxAmount, status, description, invoiceNumber, paidAt, createdAt,
                    refundAmount, refundedAt,
                    JSON_EXTRACT(metadata, '$.buyer') AS billingDetails
             FROM tblPayments WHERE userID = ? ORDER BY createdAt DESC",
            [$userID],
            'i'
        );
        // The name and billing address taken at checkout, where there is one
        foreach ($payments as &$payment) {
            $payment['billingDetails'] = json_decode((string) ($payment['billingDetails'] ?? ''), true);
        }
        unset($payment);
        $data['payments'] = $payments ?: [];

        // 🧾 Invoices, with who each was billed to
        $invoices = Database::fetchAll(
            "SELECT i.invoiceNumber, i.invoiceType, o.invoiceNumber AS creditsInvoiceNumber, i.status, i.currency,
                    i.subtotal, i.discountAmount, i.taxAmount, i.total, i.issuedAt, i.paidAt,
                    i.billedToName, i.billedToEmail, i.billedToAddress, i.billedToVATNumber
             FROM tblInvoices i LEFT JOIN tblInvoices o ON o.invoiceID = i.creditsInvoiceID
             WHERE i.userID = ? ORDER BY i.invoiceID DESC",
            [$userID],
            'i'
        );
        foreach ($invoices as &$invoice) {
            $invoice['billedToAddress'] = json_decode((string) ($invoice['billedToAddress'] ?? ''), true);
        }
        unset($invoice);
        $data['invoices'] = $invoices;

        // 💸 Refunds
        $data['refunds'] = Database::fetchAll(
            "SELECT amount, currency, status, reason, createdAt, finishedAt
             FROM tblPaymentRefunds WHERE userID = ? ORDER BY refundID DESC",
            [$userID],
            'i'
        ) ?: [];

        // 📝 What was agreed to at checkout, plan changes, withdrawals, and plan e-mails queued (#220)
        $data['renewalChoices'] = Database::fetchAll(
            "SELECT billingCycle, autoRenew, price, currency, wording, agreedAt, provider
             FROM tblRenewalChoices WHERE userID = ? ORDER BY choiceID DESC",
            [$userID],
            'i'
        ) ?: [];
        $data['planChanges'] = Database::fetchAll(
            "SELECT fromCycle, toCycle, fromPrice, price, currency, status, effectiveAt, askedAt, settledAt
             FROM tblPlanChanges WHERE userID = ? ORDER BY changeID DESC",
            [$userID],
            'i'
        ) ?: [];
        $data['withdrawals'] = Database::fetchAll(
            "SELECT reference, name, email, statement, receivedAt, finishedAt
             FROM tblWithdrawals WHERE userID = ? ORDER BY withdrawalID DESC",
            [$userID],
            'i'
        ) ?: [];
        $data['planNotices'] = Database::fetchAll(
            "SELECT kind, forDate, queuedAt FROM tblPlanNotices WHERE userID = ? ORDER BY noticeID DESC",
            [$userID],
            'i'
        ) ?: [];

        // ⚙️ Preferences
        $preferences = Database::fetchAll(
            "SELECT preferenceKey, preferenceValue, updatedAt
             FROM tblUserPreferences WHERE userID = ?",
            [$userID],
            'i'
        );
        $data['preferences'] = $preferences ?: [];

        // 🖼️ Avatars
        $avatars = Database::fetchAll(
            "SELECT avatarType, avatarURL, mimeType, isActive, createdAt
             FROM tblUserAvatars WHERE userID = ?",
            [$userID],
            'i'
        );
        $data['avatars'] = $avatars ?: [];

        return $data;
    }

    /**
     * 📥 Get Export Download Info
     *
     * Retrieves export file info for download by token.
     *
     * @param string $token The download token
     * @return array|null Export info or null if not found/expired
     */
    public static function getExportByToken(string $token): ?array
    {
        if (empty($token)) {
            return null;
        }

        return Database::fetchOne(
            "SELECT * FROM tblDataExportRequests
             WHERE downloadToken = ? AND status IN ('completed', 'downloaded')
             AND expiresAt > NOW()",
            [$token],
            's'
        );
    }

    /**
     * 📥 Download Export File
     *
     * Streams the export file to the browser and updates download stats.
     *
     * @param int $exportID The export request ID
     * @return void (streams file and exits)
     */
    public static function serveExportFile(int $exportID): void
    {
        $export = Database::fetchOne(
            "SELECT * FROM tblDataExportRequests WHERE exportID = ? AND expiresAt > NOW()",
            [$exportID],
            'i'
        );

        if (!$export || empty($export['filePath'])) {
            http_response_code(404);
            echo 'Export not found or expired.';
            exit;
        }

        $exportDir = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '_private'
            . DIRECTORY_SEPARATOR . 'exports';
        $filePath = $exportDir . DIRECTORY_SEPARATOR . $export['filePath'];

        if (!file_exists($filePath)) {
            http_response_code(404);
            echo 'Export file not found.';
            exit;
        }

        // ✅ Verify file integrity
        if (!empty($export['fileHash'])) {
            $currentHash = hash_file('sha256', $filePath);
            if ($currentHash !== $export['fileHash']) {
                http_response_code(500);
                echo 'Export file integrity check failed.';
                exit;
            }
        }

        // 📊 Update download stats
        Database::query(
            "UPDATE tblDataExportRequests
             SET downloadCount = downloadCount + 1, downloadedAt = NOW(), status = 'downloaded'
             WHERE exportID = ?",
            [$exportID],
            'i'
        );

        // 📤 Stream the file
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="signula-data-export.json"');
        header('Content-Length: ' . filesize($filePath));
        header('Cache-Control: no-cache, no-store, must-revalidate');
        readfile($filePath);
        exit;
    }

    /**
     * 🧹 Cleanup Expired Exports
     *
     * Deletes export files and records that have passed their expiry date.
     *
     * @return int Number of exports cleaned up
     */
    public static function cleanupExpiredExports(): int
    {
        try {
            $expired = Database::fetchAll(
                "SELECT exportID, filePath FROM tblDataExportRequests WHERE expiresAt < NOW()",
                [],
                ''
            );

            $count = 0;
            $exportDir = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '_private'
                . DIRECTORY_SEPARATOR . 'exports';

            foreach ($expired as $export) {
                // 🗑️ Delete file
                if (!empty($export['filePath'])) {
                    $filePath = $exportDir . DIRECTORY_SEPARATOR . $export['filePath'];
                    if (file_exists($filePath)) {
                        @unlink($filePath);
                    }
                }

                // 🗑️ Update record status
                Database::query(
                    "UPDATE tblDataExportRequests SET status = 'expired', filePath = NULL WHERE exportID = ?",
                    [$export['exportID']],
                    'i'
                );
                $count++;
            }

            return $count;

        } catch (Exception $e) {
            if (class_exists('ErrorLogger')) {
                ErrorLogger::logError('Exception', $e->getMessage(), $e->getFile(), $e->getLine());
            }
            return 0;
        }
    }
}
