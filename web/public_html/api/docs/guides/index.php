<?php
/**
 * The developer guides that used to be public on the website, for signed-in
 * people only (#162). ?page= picks one of the names below; nothing else is read.
 * The text is in private_html/api/docs/guides/, so no address serves it
 * without this check.
 *
 * Copyright (c) 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
 */

declare(strict_types=1);

require_once dirname(__DIR__, 4) . DIRECTORY_SEPARATOR . '_config' . DIRECTORY_SEPARATOR . 'config.php';
$docsDir = SIGNULA_ROOT . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'api'
    . DIRECTORY_SEPARATOR . 'docs' . DIRECTORY_SEPARATOR;
require_once $docsDir . 'DocsGate.php';

$guides = [
    'getting-started'     => 'Getting started',
    'integration-guide'   => 'Integration guide',
    'signin-with-signula' => 'Sign in with SIGNula.id: full reference',
    'oidc-quickstart'     => 'Quickstart',
    'oidc-web'            => 'Web, SPA and PWA',
    'oidc-native'         => 'Native and mobile',
    'oidc-server'         => 'Server-side',
    'oidc-security'       => 'Security checklist',
    'signin-button'       => 'Sign-in button',
];
$page = $_GET['page'] ?? '';
$known = is_string($page) && isset($guides[$page]);

// The return address is built from the list above, never from the request
DocsGate::page('/api/docs/guides/' . ($known ? '?page=' . $page : ''));

if (!$known && $page !== '') {
    http_response_code(404);
}
$title = $known ? $guides[$page] : 'Developer guides';
?>
<!DOCTYPE html>
<html lang="en-GB">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title><?php echo htmlspecialchars($title, ENT_QUOTES, 'UTF-8'); ?> - SIGNula developer guides</title>
    <link rel="icon" href="/assets/images/favicon.ico">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-T3c6CoIi6uLrA9TneNEoa7RxnatzjcDSCmG1MXxSR1GAsXEV/Dwwykc2MPK8M2HN" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.2/css/all.min.css" integrity="sha512-z3gLpd7yknf1YoNbCzqRKc4qyor8gaKU1qmn+CShxbuBusANI9QpRohGBreCFkKxLhei6S9CQXFEbbKuqLg0DA==" crossorigin="anonymous" referrerpolicy="no-referrer">
    <link rel="stylesheet" href="/assets/css/main.css">
</head>
<body>
    <main class="container py-4">
        <nav aria-label="Developer guides" class="mb-4">
            <p><a href="/dashboard">SIGNula.id dashboard</a> &middot; <a href="/api/docs/">Developer guide and API reference</a></p>
            <ul class="nav nav-pills">
<?php foreach ($guides as $name => $label): ?>
                <li class="nav-item"><a class="nav-link<?php echo $name === $page ? ' active' : ''; ?>"<?php echo $name === $page ? ' aria-current="page"' : ''; ?> href="/api/docs/guides/?page=<?php echo $name; ?>"><?php echo htmlspecialchars($label, ENT_QUOTES, 'UTF-8'); ?></a></li>
<?php endforeach; ?>
            </ul>
        </nav>
<?php
if ($known) {
    require $docsDir . 'guides' . DIRECTORY_SEPARATOR . $page . '.php';
} else {
    echo '        <h1>Developer guides</h1>' . "\n" . '        <p>' . ($page === '' ? 'Choose a guide above.' : 'There is no guide of that name.') . "</p>\n";
}
?>
    </main>
</body>
</html>
