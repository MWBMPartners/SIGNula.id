<?php
/**
 * ============================================================================
 * 🧭 SIGNula — API reference (Swagger UI), for signed-in people only
 * ============================================================================
 *
 * Draws the OpenAPI description that /api/docs/openapi hands out. Everything it
 * loads is our own copy under /assets/lib/swagger-ui/ (no outside website), and
 * "Try it out" is switched off: trying a token call from a browser would need
 * an app's secret pasted into a web page.
 *
 * It needs JavaScript. The readable guide at /api/docs/ does not.
 *
 * Copyright (c) 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
 *
 * @package SIGNula
 * ============================================================================
 */

declare(strict_types=1);

require_once dirname(__DIR__, 4) . DIRECTORY_SEPARATOR . '_config' . DIRECTORY_SEPARATOR . 'config.php';
require_once SIGNULA_ROOT . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'api'
    . DIRECTORY_SEPARATOR . 'docs' . DIRECTORY_SEPARATOR . 'DocsGate.php';

DocsGate::page('/api/docs/swagger/');

$isAdministrator = DocsGate::isSiteAdministrator();
$internal = $isAdministrator && ($_GET['file'] ?? null) === 'internal';
$specUrl = '/api/docs/openapi' . ($internal ? '?file=internal' : '');
?>
<!DOCTYPE html>
<html lang="en-GB">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title><?php echo $internal ? 'Internal API reference' : 'API reference'; ?> - SIGNula.id</title>
    <link rel="icon" href="/assets/images/favicon.ico">
    <link rel="stylesheet" href="/assets/lib/swagger-ui/swagger-ui.css">
    <style>
        body { margin: 0; background: #fff; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; }
        /* A dark bar in the site's purple; white on it passes WCAG AA */
        .bar { background: #3d3a78; color: #fff; padding: 0.75rem 1rem; display: flex; flex-wrap: wrap; gap: 0.5rem 1.5rem; }
        .bar a { color: #fff; }
        .bar a:focus-visible { outline: 3px solid #ffd54a; outline-offset: 2px; }
        noscript p { padding: 1rem; }
        /* The page's one heading, for screen readers: Swagger UI draws its own title */
        .offscreen { position: absolute; left: -999rem; }
    </style>
</head>
<body>
    <nav class="bar" aria-label="Documentation">
        <a href="/api/docs/">Guide</a>
        <a href="<?php echo htmlspecialchars($specUrl, ENT_QUOTES, 'UTF-8'); ?>">OpenAPI file</a>
        <?php if ($isAdministrator): ?>
            <a href="/api/docs/swagger/<?php echo $internal ? '' : '?file=internal'; ?>"><?php echo $internal ? 'Public sign-in API' : 'Internal API (administrators)'; ?></a>
        <?php endif; ?>
        <a href="/dashboard">Dashboard</a>
    </nav>
    <main>
        <h1 class="offscreen"><?php echo $internal ? 'Internal API reference' : 'API reference'; ?></h1>
        <noscript><p>This reference needs JavaScript. The <a href="/api/docs/">guide</a> and the
            <a href="<?php echo htmlspecialchars($specUrl, ENT_QUOTES, 'UTF-8'); ?>">OpenAPI file</a> do not.</p></noscript>
        <div id="swagger-ui"></div>
    </main>
    <script src="/assets/lib/swagger-ui/swagger-ui-bundle.js"></script>
    <script>
        if (typeof SwaggerUIBundle === 'function') {
            SwaggerUIBundle({
                url: <?php echo json_encode($specUrl); ?>,
                dom_id: '#swagger-ui',
                supportedSubmitMethods: [],
                validatorUrl: null
            });
        }
    </script>
</body>
</html>
