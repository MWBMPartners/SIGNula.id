<?php
/**
 * 🧪 Migrations apply cleanly on top of a database that already has their
 * changes, as happens on a fresh install.
 *
 * @package SIGNula\Tests\Integration\Config
 */

namespace SIGNula\Tests\Integration\Config;

use SIGNula\Tests\DatabaseTestCase;

class MigrationReplayTest extends DatabaseTestCase
{
    // Schema statements end any open transaction
    protected bool $useTransactions = false;

    public static function migrations(): array
    {
        $root = dirname(__DIR__, 3) . '/_database/migrations/';
        $files = [];
        foreach (glob($root . '*.sql') as $file) {
            $number = (int) basename($file);
            // 020 adds a row the install script also has; 051 onwards promise
            // to be safe to run again
            if ($number === 20 || $number >= 51) {
                $files[basename($file)] = [$file];
            }
        }
        return $files;
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('migrations')]
    public function testRunsAgainWithoutError(string $file): void
    {
        $this->db->multi_query(file_get_contents($file));
        do {
            if ($result = $this->db->store_result()) {
                $result->free();
            }
        } while ($this->db->more_results() && $this->db->next_result());
        $this->assertSame('', $this->db->error);
    }
}
