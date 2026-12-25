<?php
/**
 * ============================================================================
 * 🚀 SIGNula OIDC Integration — Quickstart (5 minutes)
 * ============================================================================
 * Fast-track guide for developers who want to add "Sign in with SIGNula.id"
 * to their app RIGHT NOW — skip the theory, get to working code.
 *
 * For the full reference (all parameters, error handling, refresh/revoke,
 * security requirements), see /docs/signin-with-signula.
 *
 * @package    SIGNula
 * @subpackage Documentation
 * @version    1.0.0
 * @since      2.9.0-beta (G-001)
 *
 * Copyright (c) 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
 * ============================================================================
 */
$pageTitle = 'OIDC Quickstart (5 min) - SIGNula Documentation';
$metaDescription = 'Get "Sign in with SIGNula.id" working in 5 simple steps — register, start, redirect, exchange, verify.';
$currentPage = 'docs';
$currentDoc = 'oidc-quickstart';
require_once dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'layout' . DIRECTORY_SEPARATOR . 'public-header.php';
?>
<section class="section-padding">
    <div class="container">
        <div class="row">
            <div class="col-lg-3">
                <?php require_once dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'layout' . DIRECTORY_SEPARATOR . 'docs-sidebar.php'; ?>
            </div>
            <div class="col-lg-9">
                <h1 class="display-5 fw-bold mb-4">OIDC Quickstart</h1>
                <p class="lead">
                    Add "Sign in with SIGNula.id" to your app in 5 minutes flat.
                    This page skips the details — for the complete reference with
                    all parameters, error scenarios, and security requirements, see
                    <a href="/docs/signin-with-signula">Sign in with SIGNula.id</a>.
                </p>

                <div class="alert alert-info">
                    <strong>Heads up:</strong> This guide assumes a server-side
                    app (PHP, Python, Node, etc). If you&#39;re building a
                    browser-only SPA or mobile app, jump to
                    <a href="/docs/oidc-web" class="alert-link">Web / PWA</a> or
                    <a href="/docs/oidc-native" class="alert-link">Native / Mobile</a>
                    instead.
                </div>

                <!-- ============================================================ -->
                <!-- STEP 1: REGISTER -->
                <!-- ============================================================ -->
                <h2 class="h3 mt-5 mb-3">Step 1: Register your OAuth client (2 min)</h2>
                <ol>
                    <li>Sign into your Partner Dashboard</li>
                    <li>Go to <strong>Dashboard &rarr; OAuth / OIDC Clients</strong></li>
                    <li>Click <strong>Register New OAuth Client</strong></li>
                    <li>Fill in:
                        <ul>
                            <li><strong>Client Name</strong>: Shown to users</li>
                            <li><strong>Client Type</strong>: <code>confidential</code> (you&#39;re server-side)</li>
                            <li><strong>Redirect URI</strong>: <code>https://app.example.com/auth/callback</code>
                                (must be HTTPS, must match exactly at sign-in time)</li>
                            <li><strong>Scopes</strong>: Tick <code>profile</code>, <code>email</code> (at minimum)</li>
                        </ul>
                    </li>
                    <li><strong>Copy your <code>client_id</code> and <code>client_secret</code>
                        immediately</strong> — they&#39;re shown only once. Store them securely
                        (environment variables, not source control).</li>
                </ol>

                <!-- ============================================================ -->
                <!-- STEP 2: START THE SIGN-IN -->
                <!-- ============================================================ -->
                <h2 class="h3 mt-5 mb-3">Step 2: Start the sign-in from your server (1 min)</h2>
                <p>
                    Your login page links to <code>/auth/start</code>. Your server
                    makes the three one-time values and remembers them in the
                    visitor&#39;s session.
                </p>
                <pre class="bg-dark text-white p-3 rounded"><code>&lt;?php
// /auth/start
// SameSite must be Lax, not Strict: the browser has to send this cookie when
// it arrives back from SIGNula.
session_start(['cookie_secure' =&gt; true, 'cookie_httponly' =&gt; true, 'cookie_samesite' =&gt; 'Lax']);

$random = static fn () =&gt; rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
$_SESSION['oauth'] = ['state' =&gt; $random(), 'nonce' =&gt; $random(), 'verifier' =&gt; $random()];

header('Location: https://signula.id/oauth/authorize-idp?' . http_build_query([
    'response_type'         =&gt; 'code',
    'client_id'             =&gt; getenv('SIGNULA_CLIENT_ID'),
    'redirect_uri'          =&gt; 'https://app.example.com/auth/callback',
    'scope'                 =&gt; 'openid profile email',
    'state'                 =&gt; $_SESSION['oauth']['state'],
    'nonce'                 =&gt; $_SESSION['oauth']['nonce'],
    'code_challenge'        =&gt; rtrim(strtr(base64_encode(
        hash('sha256', $_SESSION['oauth']['verifier'], true)), '+/', '-_'), '='),
    'code_challenge_method' =&gt; 'S256',
]));
?&gt;</code></pre>

                <!-- ============================================================ -->
                <!-- STEP 3: HANDLE REDIRECT -->
                <!-- ============================================================ -->
                <h2 class="h3 mt-5 mb-3">Step 3: Implement your redirect handler (1 min)</h2>
                <p>
                    SIGNula redirects back to your <code>redirect_uri</code> with
                    <code>?code=...&amp;state=...</code>. <strong>Compare
                    <code>state</code> first</strong>: without this, somebody else
                    can sign your visitor in as themselves.
                </p>
                <pre class="bg-dark text-white p-3 rounded"><code>&lt;?php
// /auth/callback
session_start(['cookie_secure' =&gt; true, 'cookie_httponly' =&gt; true, 'cookie_samesite' =&gt; 'Lax']);

$attempt = $_SESSION['oauth'] ?? null;
unset($_SESSION['oauth']);   // one use
$state = $_GET['state'] ?? null;
$code  = $_GET['code'] ?? null;

if ($attempt === null || !is_string($state) || !hash_equals($attempt['state'], $state) || !is_string($code)) {
    http_response_code(400);
    exit('Sign-in failed. Please try again.');
}
?&gt;</code></pre>

                <!-- ============================================================ -->
                <!-- STEP 4: EXCHANGE THE CODE -->
                <!-- ============================================================ -->
                <h2 class="h3 mt-5 mb-3">Step 4: Exchange the code for tokens (1 min)</h2>
                <p>Server-side (never put your client secret in a page or an app):</p>
                <pre class="bg-dark text-white p-3 rounded"><code>&lt;?php
$clientId = getenv('SIGNULA_CLIENT_ID');
$request = curl_init('https://signula.id/oauth/token');
curl_setopt_array($request, [
    CURLOPT_RETURNTRANSFER =&gt; true,
    CURLOPT_USERPWD        =&gt; $clientId . ':' . getenv('SIGNULA_CLIENT_SECRET'),
    CURLOPT_POSTFIELDS     =&gt; http_build_query([
        'grant_type'    =&gt; 'authorization_code',
        'code'          =&gt; $code,
        'redirect_uri'  =&gt; 'https://app.example.com/auth/callback',
        'code_verifier' =&gt; $attempt['verifier'],
    ]),
]);
$tokens = json_decode((string) curl_exec($request), true);
if (curl_getinfo($request, CURLINFO_RESPONSE_CODE) !== 200 || !isset($tokens['id_token'])) {
    http_response_code(400);
    exit('Sign-in failed. Please try again.');
}
// $tokens['id_token']       — JWT (verify it in Step 5)
// $tokens['access_token']   — short-lived API token
?&gt;</code></pre>

                <!-- ============================================================ -->
                <!-- STEP 5: VERIFY & USE -->
                <!-- ============================================================ -->
                <h2 class="h3 mt-5 mb-3">Step 5: Verify the token &amp; log the user in (1 min)</h2>
                <pre class="bg-dark text-white p-3 rounded"><code>&lt;?php
// Fetch SIGNula&#39;s public keys and check the signature and expiry
try {
    $jwks = json_decode(
        (string) file_get_contents('https://signula.id/.well-known/jwks.json'),
        true
    );
    $keySet = Firebase\JWT\JWK::parseKeySet((array) $jwks);
    $claims = Firebase\JWT\JWT::decode($tokens['id_token'], $keySet);
} catch (Throwable $e) {
    http_response_code(400);
    exit('Sign-in failed. Please try again.');
}

// ✅ Verify the essentials
// Real "if"s: PHP's assert() does nothing with the usual live-server settings.
if ($claims-&gt;iss !== 'https://signula.id'
    || $claims-&gt;aud !== $clientId
    || !hash_equals($attempt['nonce'], $claims-&gt;nonce ?? '')) {
    http_response_code(400);
    exit('Sign-in failed. Please try again.');
}

// Find YOUR account by issuer + sub (never by e-mail), or create a new one
$userId = findOrCreateUser('https://signula.id', $claims-&gt;sub);

// Log them in with a new session ID
session_regenerate_id(true);
$_SESSION['user_id'] = $userId;
header('Location: /dashboard');
?&gt;</code></pre>

                <p class="mt-3">
                    For PHP apps there is a ready-made library that does steps 2 to 5:
                    <code>clients/php/</code> in the SIGNula.id repository.
                </p>

                <div class="alert alert-success mt-4">
                    <strong>That&#39;s it!</strong> Your user is now logged in. For
                    <strong>refresh tokens</strong>, <strong>logout</strong>,
                    <strong>advanced security</strong>, and the
                    <strong>full parameter reference</strong>, see
                    <a href="/docs/signin-with-signula" class="alert-link">Sign in with SIGNula.id</a>.
                </div>

                <!-- ============================================================ -->
                <!-- PLATFORM GUIDES -->
                <!-- ============================================================ -->
                <h2 class="h3 mt-5 mb-3">Platform-specific guides</h2>
                <div class="row">
                    <div class="col-md-6 mb-3">
                        <div class="card">
                            <div class="card-body">
                                <h5 class="card-title">
                                    <i class="fas fa-globe me-2"></i>Web / SPA / PWA
                                </h5>
                                <p class="card-text">
                                    Token storage, redirect handling, button integration, service workers.
                                </p>
                                <a href="/docs/oidc-web" class="btn btn-sm btn-outline-primary">
                                    Read guide &rarr;
                                </a>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-6 mb-3">
                        <div class="card">
                            <div class="card-body">
                                <h5 class="card-title">
                                    <i class="fas fa-mobile-alt me-2"></i>Native / Mobile
                                </h5>
                                <p class="card-text">
                                    iOS / Android, system browser, Keychain / Keystore, public clients.
                                </p>
                                <a href="/docs/oidc-native" class="btn btn-sm btn-outline-primary">
                                    Read guide &rarr;
                                </a>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="row">
                    <div class="col-md-6 mb-3">
                        <div class="card">
                            <div class="card-body">
                                <h5 class="card-title">
                                    <i class="fas fa-server me-2"></i>Server-side / Backend
                                </h5>
                                <p class="card-text">
                                    Confidential clients, HTTP Basic auth, refresh rotation, token handling.
                                </p>
                                <a href="/docs/oidc-server" class="btn btn-sm btn-outline-primary">
                                    Read guide &rarr;
                                </a>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-6 mb-3">
                        <div class="card">
                            <div class="card-body">
                                <h5 class="card-title">
                                    <i class="fas fa-shield-alt me-2"></i>Security Checklist
                                </h5>
                                <p class="card-text">
                                    PKCE, state, nonce, redirect_uri validation, common pitfalls.
                                </p>
                                <a href="/docs/oidc-security" class="btn btn-sm btn-outline-primary">
                                    Read guide &rarr;
                                </a>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="alert alert-secondary mt-5">
                    <strong>Full reference:</strong> See
                    <a href="/docs/signin-with-signula" class="alert-link">Sign in with SIGNula.id</a>
                    for the complete spec (all parameters, error responses,
                    refresh/revoke, UserInfo endpoint, and everything else).
                </div>
            </div>
        </div>
    </div>
</section>
<?php require_once dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'layout' . DIRECTORY_SEPARATOR . 'public-footer.php'; ?>
