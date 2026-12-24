<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app.php';

requireSameSitePost();
$user = is_string($_POST['user'] ?? null) ? $_POST['user'] : '';
if (!passwordIsRight($user, is_string($_POST['password'] ?? null) ? $_POST['password'] : '')) {
    page('<p>Wrong user name or password.</p><p><a href="/">Back</a></p>', 401);
}
signInBrowser($user);
sendTo('/');
