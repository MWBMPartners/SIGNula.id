<?php
/**
 * Test-only: the deletion job in its own process, so that something else can
 * be happening to an account while it runs.
 */

$_SERVER += ['REQUEST_METHOD' => 'GET', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_USER_AGENT' => 'worker'];
require dirname(__DIR__, 2) . '/web/_config/config.php';
require dirname(__DIR__, 2) . '/web/private_html/auth/AccountManager.php';

echo json_encode(AccountManager::processScheduledDeletions());
