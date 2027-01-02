<?php
/**
 * ============================================================================
 * 🏠 SIGNula - Our own apps (first-party OAuth/OIDC clients)
 * ============================================================================
 *
 * Where a SIGNula administrator registers and manages the apps that are ours,
 * without needing a partner organisation: name, redirect addresses for each
 * release channel, public or confidential, scopes, and the secret (shown once).
 *
 * A first-party app skips the consent screen, so this page is for global
 * administrators only (tblUsers.isSuperAdmin), and every change needs a CSRF
 * token. Which apps count as ours: .claude/STANDING_RULES.md rule 14.
 *
 * Plain forms; works without JavaScript.
 *
 * URL: /admin/oauth-clients
 *
 * Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
 *
 * @package    SIGNula
 * @subpackage Admin
 * ============================================================================
 */

require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '_config' . DIRECTORY_SEPARATOR . 'config.php';

Auth::requireAuth('/admin/oauth-clients');
$userID = (int) Auth::getCurrentUserID();

$admin = Database::fetchOne(
    "SELECT 1 AS ok FROM tblUsers WHERE userID = ? AND isSuperAdmin = 1 AND accountStatus = 'active'",
    [$userID],
    'i'
);
if ($admin === null) {
    http_response_code(403);
    die('Access denied: only a SIGNula global administrator can manage these apps.');
}

// The page can show a secret; no browser or proxy should keep a copy
header('Cache-Control: no-store');

$e = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');

// An installed copy that has new files but not yet the new database changes
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '_backend' . DIRECTORY_SEPARATOR . 'DatabaseUpdates.php';
$ready = Database::fetchOne(
    "SELECT COUNT(*) AS n FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblOAuthClientRedirectUris' AND COLUMN_NAME = 'channel'"
);
if ((int) $ready['n'] === 0) {
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><title>Our own apps | SIGNula Admin</title></head>'
        . '<body><h1>Our own apps</h1><p>Database updates are waiting, and this page needs them. '
        . '<a href="/admin/database-updates">Run the database updates</a>, then come back.</p></body></html>';
    exit;
}

$channelLabels = ['live' => 'Live', 'beta' => 'Beta', 'alpha' => 'Alpha', 'development' => 'Development (your own computer)'];
$scopeCatalogue = [
    'profile'        => 'profile: name, avatar, locale',
    'email'          => 'email: address and whether it is confirmed',
    'offline_access' => 'offline_access: stay signed in (refresh token)',
];

/**
 * Read the per-channel redirect boxes.
 *
 * @return array{0:string[],1:array<string,string>,2:string} addresses, address => channel, error
 */
function readRedirectBoxes(array $post): array
{
    $uris = [];
    $channels = [];
    foreach (OAuthClientManager::REDIRECT_CHANNELS as $channel) {
        $box = $post['redirect_' . $channel] ?? '';
        foreach (preg_split('/\r\n|\r|\n/', is_string($box) ? $box : '') as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (!OAuthClientManager::isAllowedRedirectUri($line)) {
                return [[], [], 'This redirect address is not allowed: ' . $line
                    . ' (use https, http only for 127.0.0.1 or localhost, or a reverse-domain app scheme such as com.example.app:/callback; no #).'];
            }
            if (isset($channels[$line])) {
                return [[], [], 'This redirect address is listed twice: ' . $line];
            }
            $uris[] = $line;
            $channels[$line] = $channel;
        }
    }

    return [$uris, $channels, $uris === [] ? 'At least one redirect address is required.' : ''];
}

/** @return string[] the chosen scopes, always including openid */
function readScopes(array $post): array
{
    $checked = is_array($post['scopes'] ?? null) ? array_filter($post['scopes'], 'is_string') : [];
    $extra = preg_split('/\s+/', is_string($post['extra_scopes'] ?? null) ? $post['extra_scopes'] : '', -1, PREG_SPLIT_NO_EMPTY);

    return array_values(array_unique(array_merge(['openid'], $checked, $extra ?: [])));
}

/** Is there a key to sign tokens with? Nothing else creates the first one. */
$hasSigningKey = static function (): bool {
    try {
        KeyManager::getActiveKey();
        return true;
    } catch (\Throwable $ex) {
        return false;
    }
};

$message = null;   // [type, text]
$reveal = null;    // [name, client_id, secret|null]

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!SecurityUtils::verifyCSRFToken(is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : '')) {
        $message = ['danger', 'Invalid or expired security token. Please refresh and try again.'];
    } else {
        $action = $_POST['action'] ?? '';
        $name = trim(is_string($_POST['client_name'] ?? null) ? $_POST['client_name'] : '');

        // Every action on an existing app is limited to our own apps
        $client = null;
        if ($action === 'create_signing_key') {
            if (!$hasSigningKey()) {
                try {
                    KeyManager::generateKey(true);
                    $message = ['success', 'Signing key created.'];
                } catch (\Throwable $ex) { // not $e: that is the page's escaping function
                    app_log('Signing key could not be created: ' . $ex->getMessage());
                    $message = ['danger', 'The signing key could not be created. See the server error log.'];
                }
            }
        } elseif ($action !== 'register') {
            $client = OAuthClientManager::getClientByID((int) ($_POST['client_id'] ?? 0));
            if ($client === null || (empty($client['isFirstParty']) && $client['partnerID'] !== null)) {
                $client = null;
                $action = '';
                $message = ['danger', 'That app was not found among our own apps.'];
            }
        }

        if ($action === 'register' || $action === 'update') {
            [$uris, $channels, $error] = readRedirectBoxes($_POST);
            if ($name === '') {
                $error = 'Please give the app a name.';
            }
            $backchannel = trim(is_string($_POST['backchannel_logout_uri'] ?? null) ? $_POST['backchannel_logout_uri'] : '');
            $logoutUris = preg_split('/\s+/', is_string($_POST['logout_uris'] ?? null) ? $_POST['logout_uris'] : '', -1, PREG_SPLIT_NO_EMPTY) ?: [];
            // Checked before anything is saved, so a bad entry changes nothing
            if ($error === '' && $backchannel !== '') {
                $error = (string) LogoutService::uriError($backchannel);
            }
            foreach ($logoutUris as $logoutUri) {
                if ($error === '' && !OAuthClientManager::isAllowedRedirectUri($logoutUri)) {
                    $error = 'This after-sign-out address is not allowed: ' . $logoutUri;
                }
            }

            if ($error !== '') {
                $message = ['danger', $error];
            } elseif ($action === 'register') {
                $result = OAuthClientManager::registerClient(
                    null,
                    $name,
                    ($_POST['client_type'] ?? '') === 'public' ? 'public' : 'confidential',
                    $uris,
                    readScopes($_POST),
                    [
                        // Ticked unless the administrator says it is not ours (an
                        // installation registering a customer's app, say)
                        'isFirstParty'     => !empty($_POST['is_first_party']),
                        // A different user ID for each app, unless "Same app as" says
                        // this is another version of one (web and phone, say)
                        'subjectType'      => 'pairwise',
                        'sameAppAs'        => (int) ($_POST['same_app_as'] ?? 0),
                        'redirectChannels' => $channels,
                        'createdBy'        => $userID,
                    ]
                );
                if ($result === false) {
                    $message = ['danger', 'The app could not be registered. Check the name, scopes and "Same app as".'];
                } else {
                    $message = ['success', 'App registered.'];
                    $reveal = [$name, $result['clientIdentifier'], $result['clientSecret']];
                    if ($backchannel !== '' || $logoutUris !== []) {
                        $problem = OAuthClientManager::setLogoutSettings((int) $result['clientID'], $backchannel, $logoutUris, $userID);
                        if ($problem !== null) {
                            $message = ['warning', 'App registered, but: ' . $problem];
                        }
                    }
                }
            } else {
                if (OAuthClientManager::updateClient((int) $client['clientID'], $name, $uris, readScopes($_POST), $channels, $userID)) {
                    OAuthClientManager::setFirstParty((int) $client['clientID'], !empty($_POST['is_first_party']), $userID);
                    $problem = null;
                    if (LogoutService::ready()) {
                        $problem = OAuthClientManager::setLogoutSettings((int) $client['clientID'], $backchannel, $logoutUris, $userID);
                    } elseif ($backchannel !== '' || $logoutUris !== []) {
                        $problem = 'The other changes were saved, but the sign-out addresses were NOT. Run the waiting database update, then enter them again.';
                    }
                    $message = $problem === null ? ['success', 'Changes saved.'] : ['danger', $problem];
                } else {
                    $message = ['danger', 'The changes could not be saved. Check the name and scopes.'];
                }
            }
        } elseif ($action === 'rotate') {
            $rotated = OAuthClientManager::rotateSecret((int) $client['clientID']);
            if ($rotated === false) {
                $message = ['danger', 'This app has no secret to replace.'];
            } else {
                $message = ['success', 'New secret made. The old one no longer works.'];
                $reveal = [$client['clientName'], $client['clientIdentifier'], $rotated['clientSecret']];
            }
        } elseif ($action === 'deactivate') {
            $message = OAuthClientManager::deactivate((int) $client['clientID'])
                ? ['success', 'App deactivated. Nobody can sign in to it now.']
                : ['danger', 'The app could not be deactivated.'];
        }
    }
}

$clients = OAuthClientManager::listOwnClients();
$csrfToken = SecurityUtils::generateCSRFToken();

/** The redirect and scope fields, shared by the register and edit forms. */
$fields = static function (array $client) use ($e, $channelLabels, $scopeCatalogue): void {
    $byChannel = [];
    foreach ($client['redirectChannels'] ?? [] as $uri => $channel) {
        $byChannel[$channel][] = $uri;
    }
    $allowed = $client['allowedScopesArray'] ?? ['openid', 'profile', 'email'];
    $prefix = 'c' . (int) ($client['clientID'] ?? 0) . '_';

    echo '<fieldset class="mb-3"><legend class="fs-6 fw-bold">Redirect addresses (one per line, matched exactly)</legend><div class="row">';
    foreach ($channelLabels as $channel => $label) {
        echo '<div class="col-md-6 mb-2"><label class="form-label" for="' . $prefix . $channel . '">' . $e($label) . '</label>'
            . '<textarea class="form-control font-monospace" rows="2" name="redirect_' . $channel . '" id="' . $prefix . $channel . '">'
            . $e(implode("\n", $byChannel[$channel] ?? [])) . '</textarea></div>';
    }
    echo '</div></fieldset><fieldset class="mb-3"><legend class="fs-6 fw-bold">Scopes the app may ask for</legend>'
        . '<p class="small text-muted mb-1">openid is always included.</p>';
    foreach ($scopeCatalogue as $scope => $label) {
        echo '<div class="form-check"><input class="form-check-input" type="checkbox" name="scopes[]" value="' . $e($scope) . '" id="'
            . $prefix . $e($scope) . '"' . (in_array($scope, $allowed, true) ? ' checked' : '') . '>'
            . '<label class="form-check-label" for="' . $prefix . $e($scope) . '">' . $e($label) . '</label></div>';
    }
    $extra = array_diff($allowed, ['openid'], array_keys($scopeCatalogue));
    echo '<label class="form-label mt-2" for="' . $prefix . 'extra">Other scopes (space separated)</label>'
        . '<input class="form-control" name="extra_scopes" id="' . $prefix . 'extra" value="' . $e(implode(' ', $extra)) . '"></fieldset>';

    $logoutUris = isset($client['clientID']) ? OAuthClientManager::logoutRedirectUris((int) $client['clientID']) : [];
    echo '<fieldset class="mb-3"><legend class="fs-6 fw-bold">Signing out (optional)</legend>'
        . '<label class="form-label" for="' . $prefix . 'logout_uris">Addresses the app may send people back to after signing out (one per line, matched exactly)</label>'
        . '<textarea class="form-control font-monospace mb-2" rows="2" name="logout_uris" id="' . $prefix . 'logout_uris">' . $e(implode("\n", $logoutUris)) . '</textarea>'
        . '<label class="form-label" for="' . $prefix . 'backchannel">Back-channel logout address (https; SIGNula tells the app here when somebody signs out)</label>'
        . '<input class="form-control font-monospace" type="url" name="backchannel_logout_uri" id="' . $prefix . 'backchannel" value="' . $e($client['backchannelLogoutURI'] ?? '') . '"></fieldset>';
};
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title>Our own apps | SIGNula Admin</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet"
          integrity="sha384-T3c6CoIi6uLrA9TneNEoa7RxnatzjcDSCmG1MXxSR1GAsXEV/Dwwykc2MPK8M2HN" crossorigin="anonymous">
</head>
<body class="bg-light">
<main class="container py-4">
    <p><a href="/admin/">&larr; Admin</a></p>
    <h1>Our own apps</h1>
    <p>Apps made by us that use "Sign in with SIGNula.id". People signing in to a first-party <em>website</em> are not asked
       to allow it first; it is still listed under their Connected Apps.</p>

    <?php if ($message !== null): ?>
        <div class="alert alert-<?php echo $e($message[0]); ?>" role="alert"><?php echo $e($message[1]); ?></div>
    <?php endif; ?>

    <?php
    try {
        $updatesWaiting = DatabaseUpdates::pending(Database::getConnection()) !== [];
    } catch (RuntimeException $ex) {
        $updatesWaiting = false; // the update page explains what is wrong
    }
    if ($updatesWaiting): ?>
        <div class="alert alert-warning">Database updates are waiting.
            <a href="/admin/database-updates">Run them</a> before relying on this page.</div>
    <?php endif; ?>

    <?php if (!$hasSigningKey()): ?>
        <div class="alert alert-danger">
            <p>There is no signing key yet, so no app can be given a token.</p>
            <form method="POST" action="/admin/oauth-clients">
                <input type="hidden" name="csrf_token" value="<?php echo $e($csrfToken); ?>">
                <input type="hidden" name="action" value="create_signing_key">
                <button class="btn btn-danger btn-sm" type="submit">Create the signing key</button>
            </form>
        </div>
    <?php endif; ?>

    <?php if (!getSetting('oidc.enabled', 0)): ?>
        <div class="alert alert-info">"Sign in with SIGNula.id" is switched off (setting oidc.enabled), so apps cannot sign people in yet.</div>
    <?php endif; ?>

    <?php if ($reveal !== null): ?>
        <div class="alert alert-warning">
            <h2 class="h5">Copy these now: <?php echo $e($reveal[0]); ?></h2>
            <p class="mb-1">client_id: <code id="new-client-id"><?php echo $e($reveal[1]); ?></code></p>
            <?php if ($reveal[2] !== null): ?>
                <p class="mb-1">client_secret: <code id="new-client-secret"><?php echo $e($reveal[2]); ?></code></p>
                <p class="mb-0">The secret is shown this once only and cannot be shown again.</p>
            <?php else: ?>
                <p class="mb-0">A public app has no secret; it signs in with PKCE.</p>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <section class="card mb-4">
        <div class="card-body">
            <h2 class="h4">Register an app</h2>
            <form method="POST" action="/admin/oauth-clients">
                <input type="hidden" name="csrf_token" value="<?php echo $e($csrfToken); ?>">
                <input type="hidden" name="action" value="register">
                <div class="row mb-3">
                    <div class="col-md-6">
                        <label class="form-label" for="client_name">Name</label>
                        <input class="form-control" name="client_name" id="client_name" maxlength="150" required>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="client_type">Type</label>
                        <select class="form-select" name="client_type" id="client_type">
                            <option value="confidential">Confidential: runs on a server and can keep a secret</option>
                            <option value="public">Public: phone, desktop or browser-only app (no secret)</option>
                        </select>
                    </div>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="same_app_as">Same app as...</label>
                    <select class="form-select" name="same_app_as" id="same_app_as" aria-describedby="same_app_help">
                        <option value="">No: a separate app</option>
                        <?php foreach ($clients as $other): ?>
                            <?php if ($other['partnerID'] === null && !empty($other['isActive'])): ?>
                                <option value="<?php echo (int) $other['clientID']; ?>"><?php echo $e($other['clientName'] . ' (' . $other['clientType'] . ')'); ?></option>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </select>
                    <div class="form-text" id="same_app_help">Choose the app this is another version of (for example the
                        website, when adding the phone app), so each person has the same user ID in both.
                        <strong>This cannot be changed later</strong>, because that would change people's user IDs.</div>
                </div>
                <?php $fields([]); ?>
                <div class="form-check mb-3">
                    <input class="form-check-input" type="checkbox" name="is_first_party" value="1" id="fp_new" checked>
                    <label class="form-check-label" for="fp_new">
                        First-party (our own app: no consent screen; a phone or desktop app still asks one tap, "Continue").
                        Untick for somebody else's app: people are then asked to allow it.
                    </label>
                </div>
                <button class="btn btn-primary" type="submit">Register</button>
            </form>
        </div>
    </section>

    <h2 class="h4">Registered apps</h2>
    <?php if ($clients === []): ?>
        <p class="text-muted">None yet.</p>
    <?php endif; ?>

    <?php foreach ($clients as $client): ?>
        <section class="card mb-3">
            <div class="card-body">
                <h3 class="h5">
                    <?php echo $e($client['clientName']); ?>
                    <span class="badge bg-secondary"><?php echo $e($client['clientType']); ?></span>
                    <?php if (!empty($client['isFirstParty'])): ?><span class="badge bg-primary">first-party</span><?php endif; ?>
                    <?php if (empty($client['isActive'])): ?><span class="badge bg-danger">deactivated</span><?php endif; ?>
                </h3>
                <p class="mb-2">client_id: <code><?php echo $e($client['clientIdentifier']); ?></code></p>
                <?php $sharing = array_filter($clients, static fn (array $o): bool => $o['clientID'] !== $client['clientID']
                    && $o['subjectType'] === 'pairwise' && $client['subjectType'] === 'pairwise'
                    && OAuthClientManager::sectorOf($o) === OAuthClientManager::sectorOf($client)); ?>
                <?php if ($sharing !== []): ?>
                    <p class="mb-2">Same user IDs as: <?php echo $e(implode(', ', array_column($sharing, 'clientName'))); ?></p>
                <?php endif; ?>

                <details class="mb-2">
                    <summary>Change name, addresses or scopes</summary>
                    <form method="POST" action="/admin/oauth-clients" class="mt-3">
                        <input type="hidden" name="csrf_token" value="<?php echo $e($csrfToken); ?>">
                        <input type="hidden" name="action" value="update">
                        <input type="hidden" name="client_id" value="<?php echo (int) $client['clientID']; ?>">
                        <div class="mb-3">
                            <label class="form-label" for="name<?php echo (int) $client['clientID']; ?>">Name</label>
                            <input class="form-control" name="client_name" id="name<?php echo (int) $client['clientID']; ?>"
                                   value="<?php echo $e($client['clientName']); ?>" maxlength="150" required>
                        </div>
                        <?php $fields($client); ?>
                        <div class="form-check mb-3">
                            <input class="form-check-input" type="checkbox" name="is_first_party" value="1"
                                   id="fp<?php echo (int) $client['clientID']; ?>"<?php echo !empty($client['isFirstParty']) ? ' checked' : ''; ?>>
                            <label class="form-check-label" for="fp<?php echo (int) $client['clientID']; ?>">
                                First-party (our own app: no consent screen; a phone or desktop app still asks one tap, "Continue")
                            </label>
                        </div>
                        <button class="btn btn-primary" type="submit">Save</button>
                    </form>
                </details>

                <?php if (!empty($client['isActive'])): ?>
                    <?php if ($client['clientType'] === 'confidential'): ?>
                        <form method="POST" action="/admin/oauth-clients" class="d-inline">
                            <input type="hidden" name="csrf_token" value="<?php echo $e($csrfToken); ?>">
                            <input type="hidden" name="action" value="rotate">
                            <input type="hidden" name="client_id" value="<?php echo (int) $client['clientID']; ?>">
                            <button class="btn btn-outline-warning btn-sm" type="submit">Make a new secret (the old one stops working)</button>
                        </form>
                    <?php endif; ?>
                    <form method="POST" action="/admin/oauth-clients" class="d-inline">
                        <input type="hidden" name="csrf_token" value="<?php echo $e($csrfToken); ?>">
                        <input type="hidden" name="action" value="deactivate">
                        <input type="hidden" name="client_id" value="<?php echo (int) $client['clientID']; ?>">
                        <button class="btn btn-outline-danger btn-sm" type="submit">Deactivate (cannot be undone here)</button>
                    </form>
                <?php endif; ?>
            </div>
        </section>
    <?php endforeach; ?>
</main>
</body>
</html>
