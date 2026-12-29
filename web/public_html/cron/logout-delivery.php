<?php
/**
 * ============================================================================
 * ⏰ SIGNula - Deliver waiting back-channel logout messages
 * ============================================================================
 *
 * The first attempt is made when the person signs out. This retries the ones
 * an app did not accept, and outgoing webhooks that failed. Run every 5 minutes:
 *
 *     star/5 * * * * php /path/to/web/public_html/cron/logout-delivery.php
 *     (write "star" as *)
 *
 * Command line only.
 *
 * Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
 *
 * @package    SIGNula
 * @subpackage Cron
 * ============================================================================
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '_config' . DIRECTORY_SEPARATOR . 'config.php';

$result = LogoutService::deliverDue();
echo $result['delivered'] . ' delivered, ' . $result['failed'] . ' failed' . PHP_EOL;

$hooks = WebhookManager::processRetries();
echo 'Webhooks: ' . $hooks['succeeded'] . ' delivered, ' . $hooks['failed'] . ' failed' . PHP_EOL;
