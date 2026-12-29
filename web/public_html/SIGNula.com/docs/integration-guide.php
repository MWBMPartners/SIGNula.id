<?php
/**
 * SIGNula documentation: Integration Guide. Public page.
 * Says only what exists today. The full guide and the API reference are for
 * signed-in people (/api/docs/ on the sign-in site).
 */
// The shared footer needs the application's settings; without this line the
// page stops with an error part way down.
require_once dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . '_config' . DIRECTORY_SEPARATOR . 'config.php';
$pageTitle = 'Integration Guide - SIGNula Documentation';
$metaDescription = 'Ways to add Sign in with SIGNula.id to an app.';
$currentPage = 'docs';
$currentDoc = 'integration-guide';
require_once dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'layout' . DIRECTORY_SEPARATOR . 'public-header.php';
?>
<section class="section-padding">
    <div class="container">
        <div class="row">
            <div class="col-lg-3">
                <?php require_once dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'layout' . DIRECTORY_SEPARATOR . 'docs-sidebar.php'; ?>
            </div>
            <div class="col-lg-9">
                <h1 class="display-5 fw-bold mb-4">Integration guide</h1>
                <p class="lead">SIGNula is a standard OpenID Connect provider.</p>
                <h2 class="h3 mt-5 mb-3">PHP</h2>
                <p>Use our library, copied from
                    <a href="https://github.com/MWBMPartners/signula.id/tree/alpha/clients/php">clients/php</a>
                    in our repository. There is nothing to install with a package manager.</p>
                <h2 class="h3 mt-5 mb-3">Other languages</h2>
                <p>Use a maintained OpenID Connect library for your language and give it
                    <code>https://signula.id/.well-known/openid-configuration</code>. We do not publish
                    packages of our own on npm, PyPI, RubyGems or Composer, so do not install one that
                    claims to be ours.</p>
                <p><a href="https://signula.id/api/docs/">Developer guide (sign-in needed)</a></p>
            </div>
        </div>
    </div>
</section>
<?php require_once dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'layout' . DIRECTORY_SEPARATOR . 'public-footer.php'; ?>
