<?php
/**
 * ============================================================================
 * 📜 Runs a .sql file one statement at a time
 * ============================================================================
 *
 * Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
 *
 * The install script and some migrations use DELIMITER (for procedures and
 * triggers). DELIMITER is an instruction to the mysql command-line program, not
 * something the database server understands, so sending a whole file with
 * multi_query() fails there. Splitting on every ";" is no better: semicolons
 * also appear inside text values and procedure bodies.
 *
 * CREATE DATABASE and USE statements are left out, so everything goes into the
 * database the connection is already using (shared hosting often gives the
 * database a name other than "signula").
 *
 * Triggers and scheduled events need extra database rights that shared hosting
 * often does not give (with binary logging on, MySQL refuses a trigger from a
 * user without SUPER). Those two kinds of statement, and only those, are
 * skipped with a note instead of stopping the whole install. Nothing in the
 * application may depend on a trigger or event having been created.
 *
 * No SIGNULA_INIT guard: the installer loads this before the app is set up.
 *
 * @package SIGNula
 * ============================================================================
 */

final class SqlScript
{
    /**
     * Split a script into statements, without their delimiters or comments.
     *
     * @return string[]
     */
    public static function statements(string $sql): array
    {
        $statements = [];
        $current = '';
        $delimiter = ';';
        $length = strlen($sql);
        $i = 0;

        $finish = static function () use (&$statements, &$current): void {
            $statement = trim($current);
            $current = '';
            if ($statement !== ''
                && !preg_match('/^(USE\s|CREATE\s+(DATABASE|SCHEMA)\b)/i', $statement)) {
                $statements[] = $statement;
            }
        };

        while ($i < $length) {
            $char = $sql[$i];

            // DELIMITER is only recognised between statements
            if (trim($current) === '' && ($char === 'D' || $char === 'd')
                && preg_match('/\GDELIMITER[ \t]+(\S+)[^\n]*/i', $sql, $m, 0, $i)) {
                $delimiter = $m[1];
                $current = '';
                $i += strlen($m[0]);
                continue;
            }

            if (substr_compare($sql, $delimiter, $i, strlen($delimiter)) === 0) {
                $finish();
                $i += strlen($delimiter);
                continue;
            }

            // Text values and quoted names are copied whole
            if ($char === "'" || $char === '"' || $char === '`') {
                $end = $i + 1;
                while ($end < $length && $sql[$end] !== $char) {
                    $end += ($sql[$end] === '\\' && $char !== '`') ? 2 : 1;
                }
                $current .= substr($sql, $i, $end - $i + 1);
                $i = $end + 1;
                continue;
            }

            // "-- " and "#" comments run to the end of the line
            if ($char === '#' || preg_match('/\G--(\s|$)/', $sql, $m, 0, $i)) {
                $end = strpos($sql, "\n", $i);
                $i = $end === false ? $length : $end;
                continue;
            }

            // Block comments are dropped, except /*! ... */ which the server runs
            if ($char === '/' && ($sql[$i + 1] ?? '') === '*') {
                $end = strpos($sql, '*/', $i + 2);
                $end = $end === false ? $length : $end + 2;
                $current .= ($sql[$i + 2] ?? '') === '!' ? substr($sql, $i, $end - $i) : ' ';
                $i = $end;
                continue;
            }

            $current .= $char;
            $i++;
        }

        $finish();

        return $statements;
    }

    /** MySQL error numbers that mean "you are not allowed to create this" */
    private const NO_RIGHT = [1044, 1142, 1227, 1419];

    /**
     * Run every script statement, stopping at the first failure.
     *
     * @param string[]|null $skipped Filled with a note for each trigger or event
     *                               the database user was not allowed to create
     * @return int Statements run
     * @throws RuntimeException when a statement fails
     */
    public static function run(mysqli $conn, string $sql, ?array &$skipped = null): int
    {
        $skipped = [];
        $count = 0;
        foreach (self::statements($sql) as $statement) {
            $error = '';
            $errno = 0;
            try {
                // multi_query so that every result of a CALL is read
                $ok = $conn->multi_query($statement);
                while ($ok) {
                    if ($result = $conn->store_result()) {
                        $result->free();
                    }
                    if (!$conn->more_results()) {
                        break;
                    }
                    $ok = $conn->next_result();
                }
                if (!$ok || $conn->errno) {
                    $error = $conn->error;
                    $errno = $conn->errno;
                }
            } catch (mysqli_sql_exception $e) {
                // The application connection reports errors as exceptions
                $error = $e->getMessage();
                $errno = $e->getCode();
            }

            if ($errno !== 0 || $error !== '') {
                if (in_array($errno, self::NO_RIGHT, true)
                    && preg_match('/^CREATE\s+(DEFINER\s*=\s*\S+\s+)?(TRIGGER|EVENT)\s+(IF\s+NOT\s+EXISTS\s+)?`?(\w+)/i', $statement, $m)) {
                    $skipped[] = strtolower($m[2]) . ' ' . $m[4];
                    continue;
                }
                throw new RuntimeException('SQL Error: ' . $error);
            }
            $count++;
        }

        return $count;
    }
}
