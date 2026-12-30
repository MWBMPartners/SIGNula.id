<?php
/**
 * Test-only router for `php -S`: serves a throwaway COPY of web/ (see
 * PageTestCase) with the clean-URL rules of .htaccess, plus three helper
 * addresses so a test can sign a browser in and read its session.
 */

$web = getenv('SIGNULA_TEST_WEB');
$root = $web . '/public_html';
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

if (str_starts_with($path, '/__')) {
    require $web . '/_config/config.php';
    if ($path === '/__login') {
        // The route used after a second factor, so MFA accounts work too
        echo Auth::loginOAuth((int) $_GET['uid']) ? 'ok' : 'refused';
    } elseif ($path === '/__csrf') {
        echo SecurityUtils::generateCSRFToken();
    } elseif ($path === '/__oauth_state') {
        $_SESSION['oauth_state'] = ['token' => 'st', 'provider' => $_GET['p'], 'expires' => time() + 300]
            + (isset($_GET['linkUser']) ? ['linkUser' => (int) $_GET['linkUser']] : []);
        echo 'ok';
    } elseif ($path === '/__age_answer') {
        // An answer arriving late, as from a second browser
        require_once $web . '/private_html/auth/AgeGate.php';
        echo AgeGate::answerForAccount((int) $_GET['uid'],
            ['outcome' => $_GET['outcome'], 'childUntil' => null, 'parentUntil' => null]);
    } else {
        header('Content-Type: application/json');
        echo json_encode($_SESSION);
    }
    return true;
}

// The redirects .htaccess makes (only the simple `RewriteRule "^…$" /to [R=302,L]` form)
preg_match_all('/^RewriteRule "\^([^"]+)\$" (\/\S*) \[R=302,L\]$/m', (string) file_get_contents($root . '/.htaccess'),
    $redirects, PREG_SET_ORDER);
foreach ($redirects as [, $pattern, $to]) {
    if (preg_match('#^' . $pattern . '$#', ltrim($path, '/'))) {
        header('Location: ' . $to, true, 302);
        return true;
    }
}

if (str_starts_with($path, '/api/') && !is_file($root . $path) && !is_file($root . $path . '.php')
    && !is_file($root . rtrim($path, '/') . '/index.php')) {
    $_SERVER['SCRIPT_NAME'] = '/api/v1/index.php';
    require $root . '/api/v1/index.php';
    return true;
}

$file = $root . $path;
foreach ([rtrim($file, '/') . '/index.php', $file . '.php', $file] as $candidate) {
    if (str_ends_with($candidate, '.php') && is_file($candidate)) {
        chdir(dirname($candidate));
        $_SERVER['SCRIPT_FILENAME'] = $candidate; // as under Apache; php -S names this router
        require $candidate;
        return true;
    }
}

return false;
