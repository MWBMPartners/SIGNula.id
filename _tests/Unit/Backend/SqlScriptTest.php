<?php
/**
 * 🧪 Splitting a .sql file into statements.
 *
 * @package SIGNula\Tests\Unit\Backend
 */

namespace SIGNula\Tests\Unit\Backend;

use SIGNula\Tests\TestCase;

require_once PROJECT_ROOT . '/web/_backend/SqlScript.php';

class SqlScriptTest extends TestCase
{
    public function testSplitsOnlyWhereAStatementEnds(): void
    {
        $sql = <<<'SQL'
        -- a comment; with a semicolon
        CREATE DATABASE IF NOT EXISTS `signula`;
        USE `signula`;
        /* another; one */
        INSERT INTO t VALUES ('a;b', 'it''s', 'c\';d', "e;f"); # trailing; comment
        DELIMITER $$
        CREATE PROCEDURE p()
        BEGIN
            SELECT 1;
        END$$
        DELIMITER ;
        SELECT 5--1;
        SELECT `x;y` FROM t
        SQL;

        $statements = \SqlScript::statements($sql);

        $this->assertCount(4, $statements);
        $this->assertSame('INSERT INTO t VALUES (\'a;b\', \'it\'\'s\', \'c\\\';d\', "e;f")', $statements[0]);
        $this->assertStringStartsWith('CREATE PROCEDURE p()', $statements[1]);
        $this->assertStringEndsWith('END', $statements[1]);
        $this->assertSame('SELECT 5--1', $statements[2]);
        $this->assertSame('SELECT `x;y` FROM t', $statements[3]);
    }
}
