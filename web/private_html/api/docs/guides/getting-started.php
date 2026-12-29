<?php
/** Developer guide: Getting Started. */
// Shown only through public_html/api/docs/guides/, to signed-in people.
if (!defined('SIGNULA_INIT')) {
    die('Direct access not permitted');
}
?>
                <h1 class="display-5 fw-bold mb-4">Getting Started</h1>
                <p class="lead">Get up and running with SIGNula in minutes.</p>
                
                <h2 class="h3 mt-5 mb-3">1. Create an Account</h2>
                <p>Sign up at <a href="https://signula.id/register">signula.id/register</a> and confirm your e-mail address.</p>

                <h2 class="h3 mt-5 mb-3">2. Register your app</h2>
                <p>Your app needs a client ID (and, if it has its own server, a secret). Partner organisations
                   register apps in their partner account; for our own apps a SIGNula administrator does it.</p>

                <h2 class="h3 mt-5 mb-3">3. Add the sign-in button</h2>
                <p>Send people to SIGNula to sign in; your app never handles their SIGNula password. If your app has its own accounts, keep them: SIGNula is an extra way to sign in.
                   See <a href="/api/docs/guides/?page=signin-with-signula">Sign in with SIGNula</a>.</p>

                <h2 class="h3 mt-5 mb-3">Next Steps</h2>
                <ul>
                    <li><a href="/api/docs/">API reference (sign-in needed)</a></li>
                    <li><a href="/api/docs/guides/?page=integration-guide">Integration Guide for your framework</a></li>
                    <li><a href="https://signula.com/docs/security">Security Best Practices</a></li>
                </ul>
