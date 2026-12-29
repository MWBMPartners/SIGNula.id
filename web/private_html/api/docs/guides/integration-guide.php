<?php
/**
 * SIGNula documentation: Integration Guide. Public page.
 * Says only what exists today. The full guide and the API reference are for
 * signed-in people (/api/docs/ on the sign-in site).
 */
// Shown only through public_html/api/docs/guides/, to signed-in people.
if (!defined('SIGNULA_INIT')) {
    die('Direct access not permitted');
}
?>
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
