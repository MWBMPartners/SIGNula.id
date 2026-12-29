<?php
/**
 * ============================================================================
 * 🔐 SIGNula - OAuth Callback Handler
 * ============================================================================
 *
 * Purpose: Process OAuth authentication responses from providers
 * PHP Version: 8.3+
 *
 * Handles:
 * - Authorization code exchange
 * - User information retrieval
 * - Account creation or linking
 * - Session establishment
 * - Error handling and user feedback
 *
 * Supports: Google, Microsoft, Facebook, Apple (GET and POST)
 *
 * @package    SIGNula
 * @version    1.0.0
 * ============================================================================
 */

// 🚀 Initialize SIGNula (config.php defines SIGNULA_INIT and loads all classes)
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '_config' . DIRECTORY_SEPARATOR . 'config.php';
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'auth' . DIRECTORY_SEPARATOR . 'AgeGate.php';

// 📝 Handle OAuth callback
$error = null;
$success = null;

/** 🔙 The sign-in page with an error, still remembering where to go back to */
function signInPageUrl(string $returnTo, string $error): string
{
    return '/login?oauth_error=' . urlencode($error)
        . ($returnTo !== '' ? '&redirect=' . urlencode($returnTo) : '')
        . (!empty($GLOBALS['reauth']) ? '&reauth=1' : '');
}

/**
 * 🚪 Sign in somebody the provider has identified
 *
 * Returns only when a session exists. MFA due: goes to /mfa/verify. Account
 * locked or suspended: goes to the sign-in page saying so.
 */
function signInFromProvider(int $userID, string $returnTo): void
{
    // MFA due: signIn() keeps the address for after it
    $result = Auth::signIn($userID, false, $returnTo !== '' ? $returnTo : '/dashboard');

    if (!$result['success']) {
        redirect(signInPageUrl($returnTo, $result['message']));
    }
    if ($result['requiresMFA']) {
        redirect('/mfa/verify');
    }
}

// 🔙 Where oauth/authorize was asked to return to; a path on this site or nothing
$returnTo = sanitizeRedirectUrl($_SESSION['oauth_state']['returnTo'] ?? null, '');

try {
    // 🔍 Determine request method (Apple uses POST, others use GET)
    $requestData = $_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : $_GET;

    // 🎯 Check if this is email delegation callback (vs account sign-in)
    // Email delegation uses state parameter from OAuthFlowHandler
    // Parameters can arrive as arrays (?state[]=x); only strings are used
    if (!empty($requestData['state']) && is_string($requestData['state']) && !empty($requestData['code'])) {
        // 🔍 Load OAuth flow handler to check if this is email delegation
        require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'auth' . DIRECTORY_SEPARATOR . 'OAuthFlowHandler.php';

        // 🔐 Validate state token format (email delegation uses specific format)
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }

        // Check if state exists in our OAuth flow handler's session storage
        // An entry per state, each an array. A sign-in's own state is one flat
        // array, so its key names (?state=returnTo) must not match here.
        if (is_array($_SESSION['oauth_state'][$requestData['state']] ?? null)) {
            // ✅ This is an email delegation callback
            $provider = $_GET['provider'] ?? '';
            if (empty($provider)) {
                // Try to determine provider from state
                $stateData = $_SESSION['oauth_state'][$requestData['state']];
                $provider = $stateData['provider'] ?? '';
            }

            $code = $requestData['code'];
            $state = $requestData['state'];
            $error = $requestData['error'] ?? null;

            // 🎂 Not before the age check is answered (#170)
            Auth::stopIfSignInHeld();

            // 🔄 Handle email delegation callback
            $result = OAuthFlowHandler::handleCallback($provider, $code, $state, $error);

            if (isset($result['error'])) {
                // ❌ Error - redirect to settings with error
                $_SESSION['error'] = 'Failed to connect account: ' . $result['error'];
                header('Location: /settings/connected-accounts');
                exit;
            }

            // ✅ Success - redirect to settings with success message
            $_SESSION['success'] = 'Email account connected successfully! You can now send emails from this mailbox.';
            header('Location: /settings/connected-accounts');
            exit;
        }
    }

    // 🔐 If we reach here, this is a regular account sign-in callback (not email delegation)
    // Continue with existing sign-in logic...

    // ❌ Check for OAuth errors
    if (!empty($requestData['error'])) {
        $errorCode = $requestData['error'];
        $errorDescription = $requestData['error_description'] ?? 'Authentication failed';

        // 📝 Log error
        ActivityLogger::log(null, 'oauth_error', 'auth', 'warning',
            "OAuth error: {$errorCode}", [
                'error' => $errorCode,
                'description' => $errorDescription
            ]);

        // 👤 User-friendly error messages
        $errorMessages = [
            'access_denied' => 'You declined the authorization request. Please try again if you want to sign in.',
            'invalid_request' => 'Invalid OAuth request. Please try again.',
            'unauthorized_client' => 'This application is not authorized. Please contact support.',
            'unsupported_response_type' => 'OAuth configuration error. Please contact support.',
            'invalid_scope' => 'Invalid permissions requested. Please contact support.',
            'server_error' => 'The authentication provider encountered an error. Please try again.',
            'temporarily_unavailable' => 'The authentication service is temporarily unavailable. Please try again later.',
        ];

        $error = $errorMessages[$errorCode] ?? $errorDescription;

        // 🔙 Redirect to login with error
        redirect(signInPageUrl($returnTo, $error));
    }

    // ✅ Validate required parameters
    if (empty($requestData['code']) || empty($requestData['state'])
        || !is_string($requestData['code']) || !is_string($requestData['state'])) {
        throw new RuntimeException('Missing required OAuth parameters');
    }

    $authorizationCode = $requestData['code'];
    $state = $requestData['state'];

    // 🔍 Verify state token (CSRF protection)
    if (empty($_SESSION['oauth_state'])) {
        throw new RuntimeException('OAuth state not found in session');
    }

    $storedState = $_SESSION['oauth_state'];

    // ⏰ Check expiration
    if (time() > $storedState['expires']) {
        unset($_SESSION['oauth_state']);
        throw new RuntimeException('OAuth state expired');
    }

    // ✅ Verify state matches
    if (!hash_equals($storedState['token'], $state)) {
        unset($_SESSION['oauth_state']);
        throw new RuntimeException('Invalid OAuth state token');
    }

    $provider = $storedState['provider'];
    unset($_SESSION['oauth_state']); // Clear state after verification

    // 🚫 It may have been switched off since the person left for the provider
    if (!Auth::canConnectProvider((string) $provider)) {
        $unavailable = 'Signing in with that provider is not available on this site.';
        if (Auth::isAuthenticated() && empty($storedState['reauth'])) {
            $_SESSION['error'] = $unavailable;
            redirect('/account?tab=linked-accounts');
        } else {
            redirect(signInPageUrl($returnTo, $unavailable));
        }
        exit;
    }

    // 🔌 Provider class resolution
    // Convention: provider key 'foo' -> class 'FooOAuth' in
    // providers/FooOAuth.php (GoogleOAuth, MicrosoftOAuth, YahooOAuth, …).
    // FG-008: when NO dedicated class file exists for the requested key,
    // fall back to the config-driven generic OpenID Connect connector
    // (GenericOidcProvider), constructed with the provider key itself so it
    // reads its settings from oauth.{provider}.* — this is what lets an
    // admin register additional named generic-OIDC identity providers
    // (the single 'oidc' slot, a 'lastpass' template, or any other key)
    // purely via settings, with no matching PHP class required. See
    // GenericOidcProvider.php's file-level "MULTIPLE NAMED INSTANCES"
    // docblock section, and the matching fallback in oauth/authorize.php.
    $providersDir = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR .
                   'auth' . DIRECTORY_SEPARATOR . 'providers' . DIRECTORY_SEPARATOR;
    $providerClass = ucfirst($provider) . 'OAuth';
    $providerFile = $providersDir . $providerClass . '.php';

    if (file_exists($providerFile)) {
        require_once $providerFile;

        if (!class_exists($providerClass)) {
            throw new RuntimeException("Provider class not found: {$providerClass}");
        }

        $oauth = new $providerClass();
    } elseif (file_exists($providersDir . 'GenericOidcProvider.php')) {
        require_once $providersDir . 'GenericOidcProvider.php';

        $oauth = new GenericOidcProvider($provider);
    } else {
        throw new RuntimeException("Provider not found: {$provider}");
    }

    // 🔄 Exchange authorization code for access token
    $tokenData = $oauth->exchangeCodeForToken($authorizationCode);

    // 👤 Get user information from provider
    if ($provider === 'apple') {
        // Apple uses ID token
        $userData = $oauth->getUserInfo($tokenData['id_token']);

        // 📝 Process additional user data from authorization response (only on first sign-in)
        if (!empty($requestData['user'])) {
            $authUserData = $oauth->processAuthorizationResponse($requestData);
            $userData = array_merge($userData, $authUserData);
        }
    } else {
        // Standard OAuth providers use access token
        $userData = $oauth->getUserInfo($tokenData['access_token']);
    }

    // 📧 Validate email exists
    if (empty($userData['email'])) {
        throw new RuntimeException('Email address not provided by OAuth provider. Please ensure you grant email permission.');
    }

    // 🔁 Signing in again, asked for by an app: only an account that is already
    //    connected to SIGNula will do
    $reauth = !empty($storedState['reauth']);
    if ($reauth && !$oauth->findUserByProviderAccount($userData['provider_id'])) {
        redirect(signInPageUrl($returnTo,
            'That ' . $oauth->getDisplayName() . ' account is not connected to SIGNula. Sign in another way.'));
        exit;
    }

    // 🔍 Check if this is account linking (user already logged in)
    $isLinking = !$reauth && Auth::isAuthenticated();
    $currentUser = $isLinking ? Auth::getCurrentUser() : null;

    if ($isLinking) {
        // 🔗 ACCOUNT LINKING MODE
        // User is already logged in and wants to link this OAuth account
        Auth::stopIfSignInHeld();

        $currentUserID = $currentUser['userID'];

        // 🔐 Only a connection started by this account, just after signing in
        if ((int) ($storedState['linkUser'] ?? 0) !== (int) $currentUserID) {
            $_SESSION['error'] = 'Nothing was connected. Start again from your account page.';
            redirect('/account?tab=linked-accounts');
        }

        // ✅ Check if this provider account is already linked to another user
        $existingLink = $oauth->findUserByProviderAccount($userData['provider_id']);

        if ($existingLink && $existingLink !== $currentUserID) {
            throw new RuntimeException('This ' . $oauth->getDisplayName() . ' account is already linked to another SIGNula account.');
        }

        // 🔗 Link account
        $linked = $oauth->linkAccount($currentUserID, $userData, $tokenData);

        if (!$linked) {
            throw new RuntimeException('Failed to link ' . $oauth->getDisplayName() . ' account.');
        }

        // ✅ Success - redirect to account settings
        $_SESSION['success'] = $oauth->getDisplayName() . ' account linked successfully!';
        redirect('/account?tab=linked-accounts');

    } else {
        // 🔐 SIGN-IN MODE
        // User is not logged in, attempting to sign in with OAuth

        // 🔍 Check if provider account is already linked to a SIGNula user
        $existingUserID = $oauth->findUserByProviderAccount($userData['provider_id']);

        if ($existingUserID) {
            // ✅ Provider account already linked - sign in existing user
            $user = Database::fetchOne(
                "SELECT * FROM tblUsers WHERE userID = ? AND deletedAt IS NULL",
                [$existingUserID],
                'i'
            );

            if (!$user) {
                throw new RuntimeException('User account not found');
            }

            // 🔄 Update OAuth tokens
            $oauth->linkAccount($existingUserID, $userData, $tokenData);

            // 🔐 Account status, MFA and the session all come from the shared
            //    sign-in path (a failure redirects or throws, never reports success).
            signInFromProvider((int) $existingUserID, $returnTo);

            // 📝 Log activity
            ActivityLogger::log($existingUserID, 'oauth_login', 'auth', 'info',
                "Logged in via {$provider}", ['provider' => $provider]);

            // ✅ Back to where they were going
            redirect($returnTo !== '' ? $returnTo : '/dashboard');

        } else {
            // 🆕 NEW USER - Check if email already exists with password-based account

            $existingEmailUser = Database::fetchOne(
                "SELECT userID, email, username FROM tblUsers WHERE email = ? AND deletedAt IS NULL",
                [$userData['email']],
                's'
            );

            if ($existingEmailUser) {
                // 📧 An account already has this e-mail address. Whether it is
                //    linked without asking is Auth's decision (off by default).
                $userID = $existingEmailUser['userID'];

                if (Auth::mayAutoLinkSocialAccount($provider, $userData['email_verified'] ?? false, (int) $userID)) {
                    // 🔗 Link OAuth account
                    $oauth->linkAccount($userID, $userData, $tokenData);

                    signInFromProvider((int) $userID, $returnTo);

                    // 📝 Log activity
                    ActivityLogger::log($userID, 'oauth_auto_linked', 'auth', 'info',
                        "OAuth account auto-linked via verified email", ['provider' => $provider]);

                    // ✅ Redirect with message
                    $_SESSION['success'] = $oauth->getDisplayName() . ' account linked to your existing SIGNula account!';
                    redirect($returnTo !== '' ? $returnTo : '/dashboard');

                } else {
                    // ✋ Sign in first, then link from Settings → Connected accounts.
                    // Store email in session (not URL) to avoid exposing PII in browser history/logs
                    $_SESSION['info'] = 'An account with this email address already exists. Sign in to it first, then link your ' .
                                       $oauth->getDisplayName() . ' account under Settings, Connected accounts.';
                    $_SESSION['prefill_email'] = $userData['email'];
                    redirect('/login?redirect=' . urlencode($returnTo !== '' ? $returnTo : '/settings/connected-accounts'));
                }

            } else {
                // 🆕 CREATE NEW USER ACCOUNT

                // 🎂 The age rule (#170): somebody not yet checked is asked, and
                //    then starts again at the provider. Nothing about them is
                //    kept: not in the database, the session or a log.
                $age = AgeGate::forNewAccount();
                if ($age === null) {
                    redirect('/age-check?' . http_build_query(array_filter(
                        ['provider' => $provider, 'redirect' => $returnTo]
                    )));
                    // redirect() only ends the request while headers can still
                    // be sent. After any output it returns, and the account
                    // would be made without an age answer.
                    exit;
                }

                // 🧒 Under-18s (#170): no part of a surname is kept
                $under18 = ($age['childUntil'] ?? null) !== null;

                // 📝 Generate username from email or name
                $baseUsername = !empty($userData['first_name'])
                    ? strtolower($userData['first_name']
                        . ($under18 ? '' : substr($userData['last_name'] ?? '', 0, 1)))
                    : strtolower(explode('@', $userData['email'])[0]);

                $baseUsername = preg_replace('/[^a-z0-9]/', '', $baseUsername);

                // 🔍 Ensure username is unique
                $username = $baseUsername;
                $counter = 1;
                while (true) {
                    $exists = Database::fetchOne(
                        "SELECT userID FROM tblUsers WHERE username = ?",
                        [$username],
                        's'
                    );

                    if (!$exists) {
                        break;
                    }

                    $username = $baseUsername . $counter;
                    $counter++;
                }

                // 👤 Create new user account
                $displayName = $userData['name'] ?: ($userData['first_name'] . ' ' . $userData['last_name']);
                $displayName = trim($displayName) ?: $username;
                if ($under18) {
                    $displayName = trim((string) ($userData['first_name'] ?? '')) ?: $username;
                }

                $userUUID = bin2hex(random_bytes(16));

                $insertQuery = "
                    INSERT INTO tblUsers
                    (userUUID, username, email, displayName, passwordHash,
                     emailVerified, accountStatus, createdAt)
                    VALUES (?, ?, ?, ?, NULL, ?, 'active', NOW())
                ";

                // Some providers send the text "false", which PHP treats as true.
                $emailVerified = filter_var($userData['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN) ? 1 : 0;

                Database::query(
                    $insertQuery,
                    [$userUUID, $username, $userData['email'], $displayName, $emailVerified],
                    'ssssi'
                );

                $userID = Database::getLastInsertId();

                if (!$userID) {
                    throw new RuntimeException('Failed to create user account');
                }

                // 🎂 Where the account stands (empty when the rule is off)
                if ($age !== []) {
                    Database::query(
                        "UPDATE tblUsers SET ageStatus = ?, childUntil = ? WHERE userID = ?",
                        [$age['ageStatus'], $age['childUntil'], $userID],
                        'ssi'
                    );
                }
                if ($under18 && !empty($userData['first_name'])) {
                    Database::query(
                        "UPDATE tblUsers SET firstName = ? WHERE userID = ?",
                        [mb_substr(trim((string) $userData['first_name']), 0, 100), $userID],
                        'si'
                    );
                }

                // 🔗 Link OAuth account
                $oauth->linkAccount($userID, $userData, $tokenData);

                // 🎂 A parent's code is tied to the account before it is used.
                //    Without that it stays waiting, and the age gate holds it
                AgeGate::accountCreated((int) $userID);

                // 📝 Log activity
                ActivityLogger::log($userID, 'oauth_registration', 'auth', 'info',
                    "New account created via {$provider}", ['provider' => $provider]);

                // The provider did not vouch for the address: check it ourselves
                if ($emailVerified === 0 && !empty($userData['email'])) {
                    Auth::startEmailVerification((int) $userID, $userData['email']);
                }

                signInFromProvider((int) $userID, $returnTo);

                // ✅ Redirect to dashboard with welcome message
                $_SESSION['success'] = 'Welcome to SIGNula! Your account has been created successfully.'
                    . ($emailVerified === 0 ? ' Check your email to confirm your address.' : '');
                redirect($returnTo !== '' ? $returnTo : '/dashboard');
            }
        }
    }

} catch (Exception $e) {
    // ❌ Error handling
    app_log('OAuth callback error: ' . $e->getMessage());
    ErrorLogger::logError('Exception', $e->getMessage(), $e->getFile(), $e->getLine());

    // 👤 User-friendly error message (don't expose internal details to users)
    // Detailed error is already logged above via error_log() and ErrorLogger
    $error = 'Authentication failed. Please try again or use a different sign-in method.';

    // 🔙 Redirect to login with error
    redirect(signInPageUrl($returnTo, $error));
}

// 🔙 Fallback redirect (should not reach here)
redirect('/login');
