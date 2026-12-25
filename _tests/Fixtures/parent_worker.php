<?php
/**
 * Test-only: one ParentApproval call in its own process, so that two can be
 * made at once. Arguments: method, then its arguments as JSON.
 */

$_SERVER += ['REQUEST_METHOD' => 'GET', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_USER_AGENT' => 'worker'];
require dirname(__DIR__, 2) . '/web/_config/config.php';

echo json_encode(ParentApproval::{$argv[1]}(...json_decode($argv[2], true)));
