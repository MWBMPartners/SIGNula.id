<?php
/**
 * SIGNula documentation: API Reference. Public page.
 * Says only what exists today. The full guide and the API reference are for
 * signed-in people (/api/docs/ on the sign-in site).
 */
// The shared footer needs the application's settings; without this line the
// page stops with an error part way down.
require_once dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . '_config' . DIRECTORY_SEPARATOR . 'config.php';
$pageTitle = 'API Reference - SIGNula Documentation';
$metaDescription = 'Where to read the SIGNula developer guide and API reference.';
$currentPage = 'docs';
$currentDoc = 'api-reference';
require_once dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'layout' . DIRECTORY_SEPARATOR . 'public-header.php';
?>
<section class="section-padding">
    <div class="container">
        <div class="row">
            <div class="col-lg-3">
                <?php require_once dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'layout' . DIRECTORY_SEPARATOR . 'docs-sidebar.php'; ?>
            </div>
            <div class="col-lg-9">
                <h1 class="display-5 fw-bold mb-4">API reference</h1>
                <p class="lead">Apps use one API: &quot;Sign in with SIGNula.id&quot;, a standard OpenID Connect provider.</p>
                <p>The developer guide and the API reference are for signed-in people.</p>
                <p><a class="btn btn-primary" href="https://signula.id/api/docs/">Sign in and read the guide</a></p>
                <p><a href="/docs/signin-with-signula">Sign in with SIGNula.id: full reference (sign-in needed)</a></p>
            </div>
        </div>
    </div>
</section>
<?php require_once dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'layout' . DIRECTORY_SEPARATOR . 'public-footer.php'; ?>
