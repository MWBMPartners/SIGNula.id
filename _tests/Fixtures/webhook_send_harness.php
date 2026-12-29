<?php
/**
 * 🧪 Runs outgoing webhook code against a server on this machine.
 *
 * A throwaway copy of LogoutService is made that also accepts plain http and
 * the loopback address, so that everything else about sending can be watched.
 * Because the copy is made from the source each time, a change to the source
 * shows up here.
 *
 * Usage: php webhook_send_harness.php retries
 *        php webhook_send_harness.php dispatch <event> <partnerID>
 *        php webhook_send_harness.php send <url> <address>
 *
 * @package SIGNula\Tests
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

define('SIGNULA_INIT', true);
define('ENCRYPTION_KEY', (string) getenv('ENCRYPTION_KEY'));
function getSetting(string $key, mixed $default = null): mixed
{
    return $default;
}

$web = dirname(__DIR__, 2) . '/web/';
require $web . 'private_html/utils/LogScrubber.php';
$source = (string) file_get_contents($web . 'private_html/auth/LogoutService.php');
$changes = [
    "public static function isPublicAddress(string \$ip): bool\n    {"
        => "public static function isPublicAddress(string \$ip): bool\n    {\n        if (\$ip === '127.0.0.1') {\n            return true;\n        }",
    "strtolower(\$parts['scheme'] ?? '') !== 'https'" => "!in_array(\$parts['scheme'] ?? '', ['http', 'https'], true)",
    'CURLPROTO_HTTPS' => 'CURLPROTO_HTTP | CURLPROTO_HTTPS',
];
foreach ($changes as $from => $to) {
    $source = str_replace($from, $to, $source, $count);
    if ($count !== 1) {
        fwrite(STDERR, "harness out of date: {$from}\n");
        exit(1);
    }
}
$copy = tempnam(sys_get_temp_dir(), 'send');
file_put_contents($copy, $source);

require $web . '_config/database.php';
require $web . 'private_html/security/SecurityUtils.php';
require $web . 'private_html/utils/ActivityLogger.php';
require $web . 'private_html/utils/ErrorLogger.php';
require $copy;
require $web . 'private_html/api/WebhookManager.php';
unlink($copy);

$result = match ($argv[1]) {
    'retries'  => WebhookManager::processRetries(),
    'dispatch' => WebhookManager::dispatch($argv[2], ['partnerID' => (int) $argv[3]]),
    'send'     => LogoutService::send($argv[2], '{}', [], static fn (): array => [$argv[3]]),
};
echo json_encode($result);
