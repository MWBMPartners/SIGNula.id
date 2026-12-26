<?php
/**
 * ============================================================================
 * 🔘 Turning the age rule (#170) on and off
 * ============================================================================
 *
 * The one place that changes compliance.age_gate.enabled. The owner's decision:
 * a super administrator turns the rule on by hand; installing or updating never
 * does. The caller checks who is asking (/admin/age-rule).
 *
 * readiness() reports only what the server can see. Where it cannot know
 * something (whether mail is delivered, whether an app is marked correctly) it
 * says so: those are never shown as passed.
 *
 * Turning it on is refused while any item is a blocker. Turning it off is never
 * refused.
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

require_once __DIR__ . DIRECTORY_SEPARATOR . 'AgeRule.php';
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '_backend' . DIRECTORY_SEPARATOR . 'DatabaseUpdates.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'email' . DIRECTORY_SEPARATOR . 'EmailQueueProcessor.php';

final class AgeRuleSwitch
{
    public const OK = 'ok';
    public const BLOCKER = 'blocker';
    /** Cannot be settled by the server: a person has to look */
    public const CHECK = 'check';

    /** job => [name, longest acceptable gap in seconds, how often to schedule it] */
    private const JOBS = [
        'email_queue' => ['E-mail queue (_scripts/process_email_queue.php)', 3600, 'every 5 minutes'],
        'maintenance' => ['Tidy-up (cron/maintenance.php)', 93600, 'every hour'],
        'compliance' => ['Privacy jobs (cron/compliance.php, needs compliance.cron.secret_token)', 93600, 'every hour'],
    ];

    /** Columns that migrations 064 to 070 add and the rule needs, table => columns */
    private const COLUMNS = [
        'tblUsers' => ['ageStatus', 'childUntil', 'parentUntil', 'ageDeadline'],
        'tblParentApprovals' => ['status', 'otherApps'],
        'tblParentAddressBlocks' => ['createdAt'],
    ];

    private const TEMPLATES = [
        'parent_approval_request', 'parent_approval_code', 'parent_approval_done', 'parent_approval_lost_link',
        'parent_approval_withdrawn', 'parent_approval_restored', 'parent_approval_account_created',
    ];

    /**
     * @return array<int, array{state:string, title:string, detail:string}>
     */
    public static function readiness(mysqli $conn): array
    {
        $items = [self::database(), self::updates($conn), self::mail()];
        foreach (self::JOBS as $job => [$name, $limit, $schedule]) {
            $items[] = self::job($job, $name, $limit, $schedule);
        }
        array_push($items, self::apps(), self::saml());
        $items[] = self::item(self::CHECK, 'Address used in parents\' e-mails',
            'Links in them start with "' . getSetting('url.base', 'https://SIGNula.id') . '" (setting url.base). Check that it opens this site.');
        $items[] = self::item(self::CHECK, 'Legal points',
            'The country ages, the Terms and Privacy wording and who the data controller is have not been confirmed by a lawyer. See _docs/DPIA_AGE_RULE_DRAFT.md.');

        return $items;
    }

    /**
     * @param bool $confirmed the administrator says they have looked at the
     *                        items the server cannot settle
     * @return string|null null when done, otherwise why not
     */
    public static function turnOn(mysqli $conn, int $adminID, bool $confirmed): ?string
    {
        $blockers = array_column(array_filter(
            self::readiness($conn),
            static fn (array $item): bool => $item['state'] === self::BLOCKER
        ), 'title');
        if ($blockers !== []) {
            return 'Not turned on. Put these right first: ' . implode('; ', $blockers) . '.';
        }
        if (!$confirmed) {
            return 'Not turned on. Tick the box to say you have checked the points marked "check yourself".';
        }
        self::store('1', $adminID);

        return null;
    }

    public static function turnOff(int $adminID): void
    {
        self::store('0', $adminID);
    }

    /** Accounts the rule has given a deletion date. It stands even when the rule is off. */
    public static function datedForDeletion(): int
    {
        if (!AgeRule::ready()) {
            return 0;
        }
        $row = Database::fetchOne(
            "SELECT COUNT(*) AS n FROM tblUsers
             WHERE deletionReason = 'age_rule' AND deletionScheduledFor IS NOT NULL AND deletedAt IS NULL"
        );

        return (int) ($row['n'] ?? 0);
    }

    private static function store(string $value, int $adminID): void
    {
        Database::beginTransaction();
        try {
            Database::query(
                "INSERT INTO tblSettings (settingCategory, settingKey, settingValue, settingType, description, updatedBy)
                 VALUES ('privacy', ?, ?, 'boolean', 'Master switch for the age rule (#170). Changed on /admin/age-rule.', ?)
                 ON DUPLICATE KEY UPDATE settingValue = VALUES(settingValue), updatedBy = VALUES(updatedBy), updatedAt = NOW()",
                [AgeRule::SETTING_ENABLED, $value, $adminID],
                'ssi'
            );
            Database::query(
                "INSERT INTO tblAdminAuditLog (userID, adminLevel, action, targetType, changes, ipAddress, userAgent)
                 VALUES (?, 'super-admin', ?, 'setting', ?, ?, ?)",
                [$adminID, $value === '1' ? 'age_rule_on' : 'age_rule_off',
                    json_encode(['settingKey' => AgeRule::SETTING_ENABLED, 'newValue' => $value]),
                    getClientIP(), substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 500)],
                'issss'
            );
            Database::commit();
        } catch (\Throwable $e) {
            Database::rollback();
            throw $e;
        }
        setSetting(AgeRule::SETTING_ENABLED, $value === '1');
        ActivityLogger::log($adminID, $value === '1' ? 'age_rule_on' : 'age_rule_off', 'admin', 'warning',
            'The age rule was turned ' . ($value === '1' ? 'on' : 'off'));
    }

    /** @return array{state:string, title:string, detail:string} */
    private static function item(string $state, string $title, string $detail): array
    {
        return ['state' => $state, 'title' => $title, 'detail' => $detail];
    }

    private static function database(): array
    {
        $missing = [];
        foreach (self::COLUMNS as $table => $columns) {
            $have = array_column(Database::fetchAll(
                'SELECT COLUMN_NAME AS c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
                [$table],
                's'
            ), 'c');
            foreach (array_diff($columns, $have) as $column) {
                $missing[] = $table . '.' . $column;
            }
        }
        $have = array_column(Database::fetchAll('SELECT DISTINCT templateKey FROM tblEmailTemplates'), 'templateKey');
        foreach (array_diff(self::TEMPLATES, $have) as $template) {
            $missing[] = 'e-mail template ' . $template;
        }

        return $missing === []
            ? self::item(self::OK, 'Database holds what the rule needs', 'The columns, tables and parents\' e-mail templates are there.')
            : self::item(self::BLOCKER, 'Database is missing parts of the rule',
                'Run the database updates (064 onwards). Missing: ' . implode(', ', $missing) . '.');
    }

    private static function updates(mysqli $conn): array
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

    private static function mail(): array
    {
        $providers = (new EmailQueueProcessor())->configuredProviders();
        if ($providers === []) {
            return self::item(self::BLOCKER, 'No mail provider is set up',
                'Parents could not be e-mailed. Fill in one provider\'s settings (email.*).');
        }
        $last = Database::fetchOne("SELECT MAX(sentAt) AS at FROM tblEmailQueue WHERE status = 'sent'")['at'] ?? null;

        return self::item(self::CHECK, 'Mail provider filled in: ' . implode(', ', $providers),
            ($last === null ? 'The queue has no record of a sent message. ' : 'The queue last recorded a sent message at ' . $last . ' UTC. ')
            . 'Settings being filled in does not prove mail arrives: send yourself a test message.');
    }

    private static function job(string $job, string $name, int $limit, string $schedule): array
    {
        $at = CronRuns::lastRun($job);
        if ($at === null) {
            return self::item(self::BLOCKER, 'Never run: ' . $name, 'Schedule it ' . $schedule . ', let it run once, then reload this page.');
        }
        $when = 'Last got through at ' . gmdate('Y-m-d H:i', $at) . ' UTC.';

        return time() - $at > $limit
            ? self::item(self::BLOCKER, 'Not run recently: ' . $name, $when . ' Schedule it ' . $schedule . '.')
            : self::item(self::OK, 'Running: ' . $name, $when);
    }

    private static function apps(): array
    {
        try {
            $rows = Database::fetchAll(
                'SELECT clientName AS name, isFirstParty AS ours FROM tblOAuthClients WHERE isActive = 1 ORDER BY clientName'
            );
        } catch (\Throwable $e) {
            return self::item(self::CHECK, 'Sign-in apps could not be listed', 'Check them on /admin/oauth-clients.');
        }

        return self::item(self::CHECK, 'Which apps are yours', self::marked($rows)
            . ' An app not marked as yours is treated as another company\'s: under-18s who needed a parent cannot use it unless the parent allows it. '
            . 'The server cannot tell whether a mark is right or was ever decided. Check on /admin/oauth-clients.');
    }

    private static function saml(): array
    {
        try {
            $rows = Database::fetchAll(
                'SELECT displayName AS name, isFirstParty AS ours FROM tblSAMLServiceProviders ORDER BY displayName'
            );
        } catch (\Throwable $e) {
            return self::item(self::CHECK, 'SAML services could not be listed', 'Check tblSAMLServiceProviders.');
        }

        return self::item(self::CHECK, 'SAML services and what they receive', self::marked($rows)
            . ' Check each one\'s mark (isFirstParty) and the details it is sent (attributeMap, NameID). There is no admin page: SQL is in CHANGELOG.md.');
    }

    /** @param array<int, array<string,mixed>> $rows */
    private static function marked(array $rows): string
    {
        $lists = ['1' => [], '0' => []];
        foreach ($rows as $row) {
            $lists[(int) $row['ours'] === 1 ? '1' : '0'][] = (string) $row['name'];
        }

        return 'Marked as yours: ' . (implode(', ', $lists['1']) ?: 'none')
            . '. Not marked: ' . (implode(', ', $lists['0']) ?: 'none') . '.';
    }
}
