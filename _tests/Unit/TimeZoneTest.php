<?php
/**
 * 🧪 config.php sets PHP to UTC, matching the database session
 *
 * @package SIGNula\Tests\Unit
 */

namespace SIGNula\Tests\Unit;

use SIGNula\Tests\TestCase;

class TimeZoneTest extends TestCase
{
    public function testConfigSetsUtc(): void
    {
        // config.php cannot be loaded in the unit suite (it connects to the
        // database and starts a session), so its source is checked.
        $config = file_get_contents(dirname(__DIR__, 2) . '/web/_config/config.php');

        $this->assertMatchesRegularExpression('/^date_default_timezone_set\(\'UTC\'\);/m', $config);
    }
}
