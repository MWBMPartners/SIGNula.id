<?php
// The shared footer needs the application's settings; without this line the
// page stops with an error part way down.
require_once dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . '_config' . DIRECTORY_SEPARATOR . 'config.php';
$pageTitle = 'Getting Started - SIGNula Documentation';
$metaDescription = 'Quick start guide for integrating SIGNula universal authentication into your application.';
$currentPage = 'docs';
$currentDoc = 'getting-started';
require_once dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'layout' . DIRECTORY_SEPARATOR . 'public-header.php';
?>
<section class="section-padding">
    <div class="container">
        <div class="row">
            <div class="col-lg-3">
                <?php require_once dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'layout' . DIRECTORY_SEPARATOR . 'docs-sidebar.php'; ?>
            </div>
            <div class="col-lg-9">
                <h1 class="display-5 fw-bold mb-4">Getting Started</h1>
                <p class="lead">Get up and running with SIGNula in minutes.</p>
                
                <h2 class="h3 mt-5 mb-3">1. Create an Account</h2>
                <p>Sign up at <a href="https://signula.id/register">signula.id/register</a> and confirm your e-mail address.</p>

                <h2 class="h3 mt-5 mb-3">2. Register your app</h2>
                <p>Your app needs a client ID (and, if it has its own server, a secret). Partner organisations
                   register apps in their partner account; for our own apps a SIGNula administrator does it.</p>

                <h2 class="h3 mt-5 mb-3">3. Add the sign-in button</h2>
                <p>Send people to SIGNula to sign in; your app never handles their SIGNula password. If your app has its own accounts, keep them: SIGNula is an extra way to sign in.
                   See <a href="/docs/signin-with-signula">Sign in with SIGNula</a>.</p>

                <h2 class="h3 mt-5 mb-3">Next Steps</h2>
                <ul>
                    <li><a href="/docs/api-reference">API reference (sign-in needed)</a></li>
                    <li><a href="/docs/integration-guide">Integration Guide for your framework</a></li>
                    <li><a href="/docs/security">Security Best Practices</a></li>
                </ul>
            </div>
        </div>
    </div>
</section>
<?php require_once dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'layout' . DIRECTORY_SEPARATOR . 'public-footer.php'; ?>
