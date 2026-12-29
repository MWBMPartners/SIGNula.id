<?php
/**
 * The button's technical reference, shown inside the signed-in guides page. The
 * text is ../signin-button.md, kept outside the web root so no address serves it
 * without a sign-in.
 *
 * Copyright (c) 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
 */

if (!defined('SIGNULA_INIT')) {
    die('Direct access not permitted');
}
?>
        <h1>Sign-in button: full reference</h1>
        <p>The files are <a href="/assets/signin-button/signula-signin.css">signula-signin.css</a> and
            <a href="/assets/signin-button/signula-signin.js">signula-signin.js</a>; see also the
            <a href="/assets/signin-button/demo.html">live gallery</a> and the
            <a href="/api/docs/guides/?page=signin-with-signula">full sign-in reference</a>.</p>
        <pre class="border rounded p-3" style="white-space: pre-wrap;"><?php echo htmlspecialchars((string) file_get_contents(dirname(__DIR__) . DIRECTORY_SEPARATOR . 'signin-button.md'), ENT_QUOTES, 'UTF-8'); ?></pre>
