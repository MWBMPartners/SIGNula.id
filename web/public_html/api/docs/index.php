<?php
/**
 * ============================================================================
 * 📘 SIGNula — "Sign in with SIGNula.id": the guide for app developers
 * ============================================================================
 *
 * Signed-in people only (owner's decision), so it is PHP, not a static page.
 *
 * Plain HTML: no build step, nothing loaded from another website, and no
 * JavaScript, so it reads the same with JavaScript off. It must stay usable at
 * 320px: the only wide things are code samples, which scroll inside their own
 * box (tabindex so a keyboard can scroll them), and tables, which become
 * stacked rows on a narrow screen.
 *
 * Every statement here is about what the code does today. If an endpoint
 * changes, change this page and private_html/api/docs/openapi.yaml with it.
 *
 * Copyright (c) 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
 *
 * @package SIGNula
 * ============================================================================
 */

declare(strict_types=1);

require_once dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . '_config' . DIRECTORY_SEPARATOR . 'config.php';
require_once SIGNULA_ROOT . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'api'
    . DIRECTORY_SEPARATOR . 'docs' . DIRECTORY_SEPARATOR . 'DocsGate.php';

DocsGate::page('/api/docs/');

$e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
// The address this installation really uses, so the samples are copy-and-paste
$issuer = $e(rtrim((string) getSetting('oidc.issuer', 'https://signula.id'), '/'));
$enabled = class_exists('OidcDiscoveryService') && OidcDiscoveryService::isProviderEnabled();
?>
<!DOCTYPE html>
<html lang="en-GB">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Sign in with SIGNula.id: developer guide</title>
    <link rel="icon" href="/assets/images/favicon.ico">
    <style>
        /* The site's colours (assets/css/main.css), with a darker link blue so
           text contrast passes WCAG AA on white and on the pale panels */
        :root { --brand: #5568d3; --brand-deep: #3d3a78; --ink: #1f2937; --soft: #4b5563; --line: #d1d5db; --panel: #f9fafb; --link: #3f4fbf; }
        * { box-sizing: border-box; }
        body { margin: 0; color: var(--ink); background: #fff; line-height: 1.6; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif; overflow-wrap: break-word; }
        a { color: var(--link); }
        a:focus-visible, pre:focus-visible { outline: 3px solid #b45309; outline-offset: 2px; }
        header { background: var(--brand-deep); color: #fff; padding: 1.5rem 1rem; }
        header a { color: #fff; }
        header > div, main, footer { max-width: 48rem; margin: 0 auto; }
        h1 { margin: 0.25rem 0; font-size: 1.6rem; line-height: 1.25; }
        h2 { margin-top: 2.5rem; border-bottom: 2px solid var(--brand); padding-bottom: 0.25rem; font-size: 1.35rem; line-height: 1.3; }
        h3 { font-size: 1.1rem; }
        main, footer { padding: 0 1rem 2rem; }
        .skip { position: absolute; left: -999rem; }
        .skip:focus { left: 0.5rem; top: 0.5rem; background: #fff; color: var(--ink); padding: 0.5rem; z-index: 1; }
        pre { background: var(--panel); border: 1px solid var(--line); border-radius: 6px; padding: 0.75rem; overflow-x: auto; font-size: 0.85rem; line-height: 1.45; }
        code { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; }
        .note { border-left: 4px solid var(--brand); background: var(--panel); padding: 0.5rem 0.75rem; }
        table { border-collapse: collapse; width: 100%; }
        th, td { border: 1px solid var(--line); padding: 0.4rem 0.6rem; text-align: left; vertical-align: top; }
        th { background: var(--panel); }
        @media (max-width: 34rem) {
            table, thead, tbody, tr, th, td { display: block; }
            thead { position: absolute; left: -999rem; }
            tr { border: 1px solid var(--line); margin-bottom: 0.75rem; }
            td, th { border: 0; }
        }
        footer { color: var(--soft); border-top: 1px solid var(--line); padding-top: 1rem; }
    </style>
</head>
<body>
    <a class="skip" href="#content">Skip to the guide</a>
    <header>
        <div>
            <a href="/dashboard">SIGNula.id dashboard</a>
            <h1>Sign in with SIGNula.id: developer guide</h1>
            <p>Add "Sign in with SIGNula.id" to a website, phone app or desktop app.</p>
        </div>
    </header>
    <main id="content">
        <?php if (!$enabled): ?>
            <p class="note" role="status"><strong>The sign-in service is switched off on this site</strong>
                (<code>oidc.enabled</code>). Every address below answers 404 until it is turned on.</p>
        <?php endif; ?>

        <nav aria-label="On this page">
            <ul>
                <li><a href="#start">Start in 10 minutes</a></li>
                <li><a href="#register">Register your app</a></li>
                <li><a href="#signin">Sign in</a></li>
                <li><a href="#tokens">Tokens</a></li>
                <li><a href="#signout">Sign out</a></li>
                <li><a href="#errors">Errors</a></li>
                <li><a href="#limits">Limits</a></li>
                <li><a href="/api/docs/guides/">Step-by-step guides (web, mobile, server, security)</a></li>
                <li><a href="/api/docs/swagger/">API reference (Swagger)</a></li>
                <li><a href="/api/docs/openapi">OpenAPI 3.1 file</a></li>
                <li><a href="https://github.com/MWBMPartners/signula.id/tree/alpha/clients/php">PHP client library and example app</a></li>
            </ul>
        </nav>

        <h2 id="start">Start in 10 minutes</h2>
        <p>SIGNula.id is a standard OpenID Connect provider, so use a maintained OpenID Connect library
            for your language if there is one. Give it this address and your client ID and secret:</p>
        <pre tabindex="0"><code><?php echo $issuer; ?>/.well-known/openid-configuration</code></pre>
        <p>In PHP you can use our library (copy <code>SignulaClient.php</code> and its <code>jwt/</code>
            folder outside your web root; there is nothing to install):</p>
        <pre tabindex="0"><code>require __DIR__ . '/../lib/signula/SignulaClient.php';

$signula = new SignulaClient([
    'issuer'       =&gt; '<?php echo $issuer; ?>',
    'clientId'     =&gt; 'your client ID',
    'clientSecret' =&gt; 'your client secret',          // keep it out of the web root
    'redirectUri'  =&gt; 'https://app.example/signula-callback',
    'cookieSecret' =&gt; '32 or more random characters',
    'cacheDir'     =&gt; '/home/you/private/signula',   // private and writable
]);

// Your "Sign in with SIGNula.id" link
header('Location: ' . $signula-&gt;startSignIn('/'), true, 303);

// Your callback address
$who = $signula-&gt;handleReturn($_GET);
// Find your own account by $who['provider'] and $who['sub']. Never by e-mail.</code></pre>
        <p class="note"><strong>Two rules.</strong> Keep your own accounts: SIGNula is an extra way to
            sign in. And never connect a SIGNula sign-in to an existing account because the e-mail
            address matches. Connect it only when somebody already signed in to that account asks,
            proves it is them again, and presses a button.</p>

        <h2 id="register">Register your app</h2>
        <p>Registration gives you a <em>client ID</em> and, for a server app, a <em>secret</em> (shown once).</p>
        <ul>
            <li><strong>Our own apps:</strong> a SIGNula administrator registers them on
                <a href="/admin/oauth-clients">Admin &rarr; Our own apps</a>.</li>
            <li><strong>Partner organisations:</strong> register on the partner OAuth clients page
                (<a href="/partners/admin/oauth-clients">/partners/admin/oauth-clients</a>).</li>
        </ul>
        <p>Choose the type:</p>
        <table>
            <thead><tr><th scope="col">Type</th><th scope="col">For</th><th scope="col">Secret</th></tr></thead>
            <tbody>
                <tr><th scope="row">confidential</th><td>A website or anything with a server of its own</td><td>Yes</td></tr>
                <tr><th scope="row">public</th><td>A phone or desktop app</td><td>No (PKCE proves it)</td></tr>
            </tbody>
        </table>
        <p>Give every <em>return address</em> you really use; they must match exactly. An https address,
            a loopback address (<code>http://127.0.0.1:port/...</code>) for a desktop app, or a
            reverse-domain scheme with a dot (<code>app.example.signin:/callback</code>) for a phone app.
            No <code>#</code> part.</p>
        <p>If a website and a phone app must see the same person as the same user ID, register the second
            one with <strong>"Same app as..."</strong>. It cannot be changed later.</p>
        <p>Also optional: a <em>back-channel logout address</em> and <em>after-sign-out addresses</em> (see
            <a href="#signout">Sign out</a>).</p>

        <h3 id="webms">WebMS-Intra</h3>
        <p>Register <strong>each installation separately</strong>: one website registration, with that
            installation's own return address, client ID and secret. Mark it as our own app
            (<em>First-party</em>) <strong>only for installations we run</strong>. For a copy a customer
            runs, it must not be marked: the person is then asked to agree before anything is shared.
            Admin &rarr; Our own apps marks a new registration as first-party, so for a customer's copy
            open "Change name, addresses or scopes", untick First-party and save before handing over the
            secret.</p>

        <h2 id="signin">Sign in</h2>
        <p>Authorization code flow with PKCE (S256), which every app must use.</p>
        <ol>
            <li>Make three random values: <code>code_verifier</code> (43 to 128 characters),
                <code>state</code> and <code>nonce</code>. Keep them with the person's browser session.
                <code>code_challenge</code> = base64url(SHA-256(<code>code_verifier</code>)).</li>
            <li>Send the person's browser (never an app's own web view) to:
                <pre tabindex="0"><code><?php echo $issuer; ?>/oauth/authorize-idp
  ?response_type=code
  &amp;client_id=YOUR_CLIENT_ID
  &amp;redirect_uri=https%3A%2F%2Fapp.example%2Fsignula-callback
  &amp;scope=openid%20profile%20email
  &amp;state=STATE&amp;nonce=NONCE
  &amp;code_challenge=CHALLENGE&amp;code_challenge_method=S256</code></pre></li>
            <li>SIGNula sends the person back with <code>code</code> and <code>state</code>. <strong>First
                check <code>state</code></strong> is the one you sent.</li>
            <li>Swap the code within about a minute. It works once.
                <pre tabindex="0"><code>curl -X POST <?php echo $issuer; ?>/oauth/token \
  -u YOUR_CLIENT_ID:YOUR_CLIENT_SECRET \
  -d grant_type=authorization_code \
  -d code=THE_CODE \
  -d redirect_uri=https://app.example/signula-callback \
  -d code_verifier=YOUR_VERIFIER</code></pre>
                A phone or desktop app leaves out <code>-u</code> and sends <code>-d client_id=...</code>.</li>
            <li>Check the ID token: RS256 signature against the published keys, <code>iss</code>,
                <code>aud</code> (your client ID), <code>exp</code> and <code>nonce</code>. The person is
                the pair <code>iss</code> + <code>sub</code>.</li>
        </ol>
        <p><strong>Scopes:</strong> <code>openid</code> (required), <code>email</code>
            (<code>email</code>, <code>email_verified</code>), <code>profile</code> (<code>name</code>,
            <code>given_name</code>, <code>family_name</code> and, from userinfo,
            <code>preferred_username</code> and <code>picture</code>), <code>offline_access</code> (a
            refresh token). An under-18 account has no <code>family_name</code> and no
            <code>picture</code>.</p>
        <p><strong>Optional on the sign-in address:</strong></p>
        <ul>
            <li><code>prompt=none</code>: never show a page. You get a code, or
                <code>login_required</code>, <code>consent_required</code> or
                <code>interaction_required</code> on your return address.</li>
            <li><code>prompt=login</code>, or <code>max_age=300</code> (seconds): make the person sign in
                again. Check <code>auth_time</code> in the ID token. A passkey or e-mailed link cannot yet
                be used for this second sign-in.</li>
            <li><code>prompt=consent</code>: show the agree page again.</li>
        </ul>
        <p>The PHP library does not send <code>prompt</code> or <code>max_age</code>.</p>

        <h2 id="tokens">Tokens</h2>
        <table>
            <thead><tr><th scope="col">Token</th><th scope="col">Lasts (default)</th><th scope="col">Use</th></tr></thead>
            <tbody>
                <tr><th scope="row">Access token</th><td>15 minutes</td><td><code>Authorization: Bearer</code> to <code>/oauth/userinfo</code></td></tr>
                <tr><th scope="row">ID token</th><td>1 hour</td><td>Proof of who signed in. Not for calling anything</td></tr>
                <tr><th scope="row">Refresh token</th><td>30 days, renewed on each use</td><td>Get new tokens (needs <code>offline_access</code>)</td></tr>
            </tbody>
        </table>
        <p>Every refresh returns a <strong>new</strong> refresh token and no ID token. Keep the newest and
            refresh from one place at a time. If an answer never arrives, send the same request again
            within 30 seconds. An old refresh token used later, or after the newer one, ends that sign-in.</p>
        <p>To cancel a token, POST it to <code>/oauth/revoke</code> with your client authentication. The
            answer is 200 even when the token was unknown. Access tokens already issued keep working for up
            to 15 minutes.</p>

        <h2 id="signout">Sign out</h2>
        <p><strong>If you hold a refresh token, POST it to <code>/oauth/revoke</code> when the person signs
            out</strong>, whichever way below they choose. Signing out of SIGNula ends the SIGNula session and
            notifies apps that registered a back-channel address. It does <strong>not</strong> cancel
            <code>offline_access</code> tokens. An access token already issued keeps working until it expires
            (up to 15 minutes), even after you revoke.</p>
        <ul>
            <li><strong>Sign out of your app only:</strong> revoke your refresh token if you have one, and
                delete your own session.</li>
            <li><strong>Sign out of SIGNula too</strong> (the person's choice): revoke and delete as above, then
                send them to <code>/oauth/logout?id_token_hint=...&amp;post_logout_redirect_uri=...&amp;state=...</code>.
                The address must be a registered after-sign-out address.</li>
            <li><strong>When SIGNula ends a sign-in,</strong> it posts a signed <code>logout_token</code> to your
                back-channel logout address (https, public). Check its signature, <code>iss</code>,
                <code>aud</code>, <code>exp</code>, that the header <code>typ</code> is <code>logout+jwt</code>,
                that <code>events</code> holds <code>http://schemas.openid.net/event/backchannel-logout</code>
                and that there is no <code>nonce</code> (otherwise an ID token could pass as a logout notice).
                Then end the sign-in named by <code>sid</code> (or all of that <code>sub</code>'s sign-ins made
                by this app if there is no <code>sid</code>), revoke any refresh token you hold for it, ignore a
                repeated <code>jti</code>, and answer 200 within 5 seconds. A failed delivery is tried again
                after about 1 minute, 5 minutes, 30 minutes, 2 hours and 12 hours: six tries over about 15 hours,
                then it is given up. It needs the operator's scheduled job to be running.</li>
        </ul>
        <p>Treat a <code>401</code> or <code>invalid_grant</code> as signed out: SIGNula can end a sign-in
            itself, for example after a password change or when an account is closed.</p>

        <h2 id="errors">Errors</h2>
        <p>Problems with <code>client_id</code> or <code>redirect_uri</code> are shown on a SIGNula page
            and never sent to you. Other sign-in errors arrive on your return address as
            <code>error</code> and <code>state</code>. Token and revoke errors are JSON
            <code>{"error": "...", "error_description": "..."}</code>.</p>
        <table>
            <thead><tr><th scope="col">Code</th><th scope="col">Meaning</th></tr></thead>
            <tbody>
                <tr><th scope="row">invalid_request</th><td>Something is missing or wrong (for example PKCE), or the wrong method</td></tr>
                <tr><th scope="row">invalid_client</th><td>401. Unknown app, or wrong secret</td></tr>
                <tr><th scope="row">invalid_grant</th><td>The code or refresh token cannot be used, or the account may no longer use your app</td></tr>
                <tr><th scope="row">invalid_scope</th><td>A scope your app may not ask for, or no <code>openid</code></td></tr>
                <tr><th scope="row">unsupported_response_type, unsupported_grant_type</th><td>Only <code>code</code>; only <code>authorization_code</code> and <code>refresh_token</code></td></tr>
                <tr><th scope="row">access_denied</th><td>The person said no, or a child's parent has not allowed your app</td></tr>
                <tr><th scope="row">login_required, consent_required, interaction_required</th><td>Only with <code>prompt=none</code></td></tr>
                <tr><th scope="row">invalid_token</th><td>401 from userinfo</td></tr>
                <tr><th scope="row">rate_limited</th><td>429. SIGNula's own code; wait for <code>Retry-After</code> seconds</td></tr>
                <tr><th scope="row">not_found</th><td>404. The sign-in service is switched off</td></tr>
            </tbody>
        </table>

        <h2 id="limits">Limits</h2>
        <ul>
            <li><code>/oauth/token</code> and <code>/oauth/revoke</code>: by default 600 requests in 15
                minutes from one address, and 600 for one app. For a phone or desktop app the second count
                is per app and address.</li>
            <li>A sign-in code lasts about 60 seconds.</li>
            <li><code>nonce</code>: 255 characters at most.</li>
            <li>Cache the public keys (they are sent with a one-hour cache time) and fetch them again when a
                token names a key you do not have.</li>
        </ul>
    </main>
    <footer>
        <p>Only "Sign in with SIGNula.id" is offered to outside developers.</p>
    </footer>
</body>
</html>
