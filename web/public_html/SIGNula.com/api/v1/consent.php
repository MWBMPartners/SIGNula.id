<?php
/**
 * The cookie banner on the website posts to /api/v1/consent. The website is its
 * own web root, so the address needs a file here; it runs the one handler.
 * A file, not a folder: a POST to a folder is redirected and loses its fields.
 */
require dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'api' . DIRECTORY_SEPARATOR . 'v1'
    . DIRECTORY_SEPARATOR . 'consent' . DIRECTORY_SEPARATOR . 'index.php';
