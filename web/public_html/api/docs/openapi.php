<?php
/**
 * ============================================================================
 * 📄 SIGNula — hand out the OpenAPI description, to signed-in people only
 * ============================================================================
 *
 *   /api/docs/openapi                 the public sign-in API (any signed-in person)
 *   /api/docs/openapi?file=internal   the older /api/v1 (SIGNula administrators)
 *
 * Why PHP and not a static .yaml file: a file in the web root is sent by the
 * web server without asking anybody who they are. See DocsGate.
 *
 * Copyright (c) 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
 *
 * @package SIGNula
 * ============================================================================
 */

declare(strict_types=1);

require_once dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . '_config' . DIRECTORY_SEPARATOR . 'config.php';
require_once SIGNULA_ROOT . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'api'
    . DIRECTORY_SEPARATOR . 'docs' . DIRECTORY_SEPARATOR . 'DocsGate.php';

DocsGate::file();

// The file name is chosen from this fixed list, never taken from the request
$internal = ($_GET['file'] ?? null) === 'internal';
if ($internal && !DocsGate::isSiteAdministrator()) {
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => 'administrators_only']);
    exit;
}
$name = $internal ? 'openapi-internal.yaml' : 'openapi.yaml';

header('Content-Type: application/yaml; charset=utf-8');
header('Content-Disposition: inline; filename="' . $name . '"');
readfile(SIGNULA_ROOT . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'api'
    . DIRECTORY_SEPARATOR . 'docs' . DIRECTORY_SEPARATOR . $name);
