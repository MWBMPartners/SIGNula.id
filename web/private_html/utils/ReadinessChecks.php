<?php
/**
 * ============================================================================
 * ✅ Checks shared by the pages that say whether something is ready
 * ============================================================================
 *
 * Used by /admin/age-rule (AgeRuleSwitch) and /admin/payments/setup
 * (BillingSetup). An item is OK, a BLOCKER (must be fixed) or a CHECK (the
 * server cannot tell, so a person has to look: never shown as passed).
 *
 * Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
 *
 * @package SIGNula
 * ============================================================================
 */

// 🚫 Prevent direct access
if (!defined('SIGNULA_INIT')) {
    http_response_code(403);
    die('Direct access not permitted');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'CronRuns.php';
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '_backend' . DIRECTORY_SEPARATOR . 'DatabaseUpdates.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'email' . DIRECTORY_SEPARATOR . 'EmailQueueProcessor.php';

final class ReadinessChecks
{
    public const OK = 'ok';
    public const BLOCKER = 'blocker';
    /** Cannot be settled by the server: a person has to look */
    public const CHECK = 'check';

    /** job => [name, longest acceptable gap in seconds, how often to schedule it] */
    public const JOBS = [
        'email_queue' => ['E-mail queue (_scripts/process_email_queue.php)', 3600, 'every 5 minutes'],
        'maintenance' => ['Tidy-up (cron/maintenance.php)', 93600, 'every hour'],
        'compliance' => ['Privacy jobs (cron/compliance.php, needs compliance.cron.secret_token)', 93600, 'every hour'],
    ];

    /** @return array{state:string, title:string, detail:string} */
    public static function item(string $state, string $title, string $detail): array
    {
        return ['state' => $state, 'title' => $title, 'detail' => $detail];
    }

    /**
     * What the database does not have. The update records can say an update was
     * applied when it did not run, so the columns are looked at.
     *
     * @param array<string,list<string>> $columns table => columns
     * @param list<string> $templates keys of active e-mail templates
     * @return list<string>
     */
    public static function missing(array $columns, array $templates): array
    {
        $missing = [];
        foreach ($columns as $table => $wanted) {
            $have = array_column(Database::fetchAll(
                'SELECT COLUMN_NAME AS c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
                [$table],
                's'
            ), 'c');
            foreach (array_diff($wanted, $have) as $column) {
                $missing[] = $table . '.' . $column;
            }
        }
        $have = array_column(Database::fetchAll('SELECT DISTINCT templateKey FROM tblEmailTemplates WHERE isActive = 1'), 'templateKey');
        foreach (array_diff($templates, $have) as $template) {
            $missing[] = 'e-mail template ' . $template;
        }

        return $missing;
    }

    /** No update waiting, by the site's own records */
    public static function updates(mysqli $conn): array
    {
        try {
            $pending = DatabaseUpdates::pending($conn);
        } catch (\Throwable $e) {
            return self::item(self::CHECK, 'Database updates could not be checked',
                'The update files or their records could not be read. Check /admin/database-updates.');
        }

        return $pending === []
            ? self::item(self::OK, 'No database update is waiting', 'Every update file here is recorded as applied.')
            : self::item(self::BLOCKER, 'Database updates are waiting',
                count($pending) . ' not applied, from ' . $pending[0] . '. Use /admin/database-updates.');
    }

    /** @param string $consequence what goes wrong without a mail provider */
    public static function mail(string $consequence): array
    {
        $providers = (new EmailQueueProcessor())->configuredProviders();
        if ($providers === []) {
            return self::item(self::BLOCKER, 'No mail provider is set up',
                $consequence . ' Fill in one provider\'s settings (email.*).');
        }
        $last = Database::fetchOne("SELECT MAX(sentAt) AS at FROM tblEmailQueue WHERE status = 'sent'")['at'] ?? null;

        return self::item(self::CHECK, 'Mail provider filled in: ' . implode(', ', $providers),
            ($last === null ? 'The queue has no record of a sent message. ' : 'The queue last recorded a sent message at ' . $last . ' UTC. ')
            . 'Settings being filled in does not prove mail arrives: send yourself a test message.');
    }

    /** Has one of the JOBS got through recently enough? */
    public static function job(string $job): array
    {
        [$name, $limit, $schedule] = self::JOBS[$job];
        $at = CronRuns::lastRun($job);
        if ($at === null) {
            return self::item(self::BLOCKER, 'Never run: ' . $name, 'Schedule it ' . $schedule . ', let it run once, then reload this page.');
        }
        $when = 'Last got through at ' . gmdate('Y-m-d H:i', $at) . ' UTC.';

        return time() - $at > $limit
            ? self::item(self::BLOCKER, 'Not run recently: ' . $name, $when . ' Schedule it ' . $schedule . '.')
            : self::item(self::OK, 'Running: ' . $name, $when);
    }
}
