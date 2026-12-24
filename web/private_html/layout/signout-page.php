<?php
/**
 * ============================================================================
 * 🚪 SIGNula - The small page shown by /logout and /oauth/logout
 * ============================================================================
 *
 * Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
 *
 * @package    SIGNula
 * @subpackage Layout
 * ============================================================================
 */

if (!defined('SIGNULA_INIT')) {
    http_response_code(403);
    die('Direct access not permitted');
}

/** A small self-contained page */
function logoutPage(string $title, string $body): never
{
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title><?php echo htmlspecialchars($title, ENT_QUOTES, 'UTF-8'); ?> - SIGNula</title>
    <link rel="icon" type="image/svg+xml" href="/assets/images/favicon.svg">
    <link rel="stylesheet" href="/assets/css/main.css">
</head>
<body>
<div class="auth-layout"><div class="auth-container"><div class="auth-card">
    <div class="auth-card-header"><h1><?php echo htmlspecialchars($title, ENT_QUOTES, 'UTF-8'); ?></h1></div>
    <?php echo $body; ?>
</div></div></div>
</body>
</html>
    <?php
    exit;
}
