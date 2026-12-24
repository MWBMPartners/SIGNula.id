<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app.php';

sendTo($signula->startSignIn(SignulaClient::safeReturnPath($_GET['return'] ?? null)));
