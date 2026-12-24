<?php
/**
 * ============================================================================
 * 🔄 Database updates (migrations) for an installed copy
 * ============================================================================
 *
 * Which files in _database/migrations have not been applied yet, and applying
 * them. Used by /admin/database-updates and by pages that need to say an update
 * is waiting.
 *
 * Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
 *
 * @package SIGNula
 * ============================================================================
 */

require_once __DIR__ . DIRECTORY_SEPARATOR . 'SqlScript.php';

final class DatabaseUpdates
{
    private static function directory(): string
    {
        return dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '_database' . DIRECTORY_SEPARATOR . 'migrations';
    }

    /**
     * Files not recorded as applied, in the order they must run.
     *
     * @return string[]
     * @throws RuntimeException when the files cannot be found, so that "none
     *                          waiting" is never said by mistake
     */
    public static function pending(mysqli $conn): array
    {
        $files = glob(self::directory() . DIRECTORY_SEPARATOR . '*.sql');
        if (!$files) {
            throw new RuntimeException('The migration files were not found in ' . self::directory()
                . '. Upload the _database folder next to the web folder.');
        }

        $done = [];
        try {
            $result = $conn->query("SELECT migrationName FROM tblMigrations WHERE status = 'completed'");
            while ($result && ($row = $result->fetch_row())) {
                $done[$row[0]] = true;
            }
        } catch (mysqli_sql_exception $e) {
            if ($e->getCode() !== 1146) { // anything but "no such table"
                throw $e;
            }
        }

        $pending = array_values(array_filter(array_map('basename', $files), static fn (string $f): bool => !isset($done[$f])));
        natsort($pending);

        return array_values($pending);
    }

    /**
     * Apply every waiting migration, stopping at the first one that fails.
     *
     * @return array{applied:string[],skipped:string[],failed:?string,error:string}
     */
    public static function runPending(mysqli $conn, string $appliedBy): array
    {
        $report = ['applied' => [], 'skipped' => [], 'failed' => null, 'error' => ''];

        self::locked($conn, static function () use ($conn, $appliedBy, &$report): void {
            foreach (self::pending($conn) as $name) {
                $sql = file_get_contents(self::directory() . DIRECTORY_SEPARATOR . $name);
                try {
                    if ($sql === false) {
                        throw new RuntimeException('The file could not be read.');
                    }
                    SqlScript::run($conn, $sql, $skipped);
                } catch (RuntimeException $e) {
                    $report['failed'] = $name;
                    $report['error'] = $e->getMessage();
                    self::record($conn, $name, 'failed', $appliedBy, 'Failed: ' . $e->getMessage());
                    return;
                }
                $report['applied'][] = $name;
                $report['skipped'] = array_merge($report['skipped'], $skipped);
                SqlScript::recordSkipped($conn, $skipped);
                self::record($conn, $name, 'completed', $appliedBy, 'Applied from the admin page');
            }
        });

        return $report;
    }

    /**
     * Record waiting migrations as already applied, without running them: the
     * named one and every waiting one before it (for a database that was loaded
     * by hand, which records only some of what it holds).
     *
     * @return int How many were recorded; 0 if the name is not waiting
     */
    public static function markApplied(mysqli $conn, string $name, string $appliedBy): int
    {
        $marked = 0;
        self::locked($conn, static function () use ($conn, $name, $appliedBy, &$marked): void {
            $pending = self::pending($conn);
            // Only real, waiting file names can be written
            $last = array_search($name, $pending, true);
            if ($last === false) {
                return;
            }
            foreach (array_slice($pending, 0, $last + 1) as $file) {
                self::record($conn, $file, 'completed', $appliedBy, 'Marked as already applied');
                $marked++;
            }
        });

        return $marked;
    }

    /** One update at a time, even with two browser windows */
    private static function locked(mysqli $conn, callable $work): void
    {
        // Lock names are server-wide, so include this database's name
        $name = "CONCAT('signula_update_', MD5(DATABASE()))";
        if ((int) $conn->query("SELECT GET_LOCK({$name}, 0)")->fetch_row()[0] !== 1) {
            throw new RuntimeException('An update is already running. Wait for it to finish.');
        }
        try {
            $work();
        } finally {
            $conn->query("SELECT RELEASE_LOCK({$name})");
        }
    }

    private static function record(mysqli $conn, string $name, string $status, string $appliedBy, string $note): void
    {
        $conn->query(
            "CREATE TABLE IF NOT EXISTS tblMigrations (
                migrationID BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                migrationName VARCHAR(255) NOT NULL UNIQUE,
                migrationDescription TEXT NULL,
                appliedAt DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                appliedBy VARCHAR(100) DEFAULT 'system',
                status ENUM('completed', 'failed', 'rolled_back') NOT NULL DEFAULT 'completed'
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        $stmt = $conn->prepare(
            "INSERT INTO tblMigrations (migrationName, migrationDescription, appliedBy, status)
             VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE status = VALUES(status), migrationDescription = VALUES(migrationDescription),
                 appliedBy = VALUES(appliedBy), appliedAt = CURRENT_TIMESTAMP"
        );
        $stmt->bind_param('ssss', $name, $note, $appliedBy, $status);
        $stmt->execute();
        $stmt->close();
    }
}
