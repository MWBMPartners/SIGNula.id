<?php
/**
 * 🧪 A security alert of any level also reaches the activity log.
 *
 * @package SIGNula\Tests\Integration\Security
 */

namespace SIGNula\Tests\Integration\Security;

use SIGNula\Tests\DatabaseTestCase;

requireSource('_config/database.php');
requireSource('private_html/security/SecurityUtils.php');
requireSource('private_html/utils/LogScrubber.php');
requireSource('private_html/utils/ActivityLogger.php');
requireSource('private_html/security/SecurityAlertManager.php');

class AlertActivityLogTest extends DatabaseTestCase
{
    public function testEveryAlertLevelLeavesALogRow(): void
    {
        $expected = ['low' => 'notice', 'medium' => 'warning', 'high' => 'error', 'critical' => 'critical'];

        $run = bin2hex(random_bytes(4));
        foreach ($expected as $level => $stored) {
            $alertID = \SecurityAlertManager::create('session_hijack', $level, "Test alert {$run} {$level}");
            $this->assertIsInt($alertID);
            $row = \Database::fetchOne(
                "SELECT severity FROM tblActivityLog
                 WHERE activityType = 'security_alert_created' AND description LIKE ? ORDER BY logID DESC LIMIT 1",
                ['%Test alert ' . $run . ' ' . $level], 's'
            );
            $this->assertSame($stored, $row['severity'] ?? null, $level);
        }
    }
}
