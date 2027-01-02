<?php
/**
 * ============================================================================
 * 🔐 SIGNula - Authentication System
 * ============================================================================
 *
 * Purpose: Core authentication and user management
 * PHP Version: 8.3+
 *
 * Features:
 * - User registration and login
 * - Password and passwordless authentication
 * - Session management
 * - Account lockout protection
 * - Email verification
 * - Password reset
 *
 * @package    SIGNula
 * @subpackage Authentication
 * @version    1.0.0
 * @link       https://SIGNula.id
 * ============================================================================
 */

// 🚫 Prevent direct access
if (!defined('SIGNULA_INIT')) {
    http_response_code(403);
    die('Direct access not permitted');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'AgeGate.php';

// App logout hooks (not every entry point uses the autoloader)
require_once __DIR__ . '/LogoutService.php';
require_once __DIR__ . '/SignInGate.php';

/**
 * 🔐 Authentication Class
 *
 * Handles all authentication-related operations including login,
 * registration, password reset, and session management.
 */
class Auth
{
    /**
     * @var int|null Currently authenticated user ID
     */
    private static ?int $currentUserID = null;

    /**
     * @var array|null Currently authenticated user data
     */
    public static ?array $currentUser = null;

    // ========================================================================
    // 👤 USER REGISTRATION
    // ========================================================================

    /**
     * 📝 Register New User
     *
     * Creates new user account with email verification.
     *
     * @param string $email Email address
     * @param string $username Username
     * @param string $password Password (optional for passwordless accounts)
     * @param array $additionalData Additional user data
     * @return array Registration result ['success' => bool, 'userID' => int|null, 'message' => string]
     *
     * @example
     * ```php
     * $result = Auth::register('user@example.com', 'username', 'password123');
     * ```
     */
    public static function register(
        string $email,
        string $username,
        string $password = '',
        array $additionalData = []
    ): array {
        try {
            // 🎂 The age rule (#170), before anything is looked up or stored
            $age = AgeGate::forNewAccount();
            if ($age === null) {
                return ['success' => false, 'userID' => null, 'message' => AgeRule::ready()
                    ? 'Please start again from the sign-up page.'
                    : AgeGate::UNAVAILABLE_MESSAGE];
            }

            // 🧹 Sanitize inputs
            $email = SecurityUtils::sanitizeEmail($email);
            $username = SecurityUtils::sanitizeString($username);

            // ✅ Validate inputs
            if (!$email) {
                return ['success' => false, 'userID' => null, 'message' => 'Invalid email address'];
            }

            if (strlen($username) < 3 || strlen($username) > 30) {
                return ['success' => false, 'userID' => null, 'message' => 'Username must be between 3 and 30 characters'];
            }

            // Check if email already exists
            $existingUser = Database::fetchOne(
                "SELECT userID FROM tblUsers WHERE email = ?",
                [$email],
                's'
            );

            if ($existingUser) {
                return ['success' => false, 'userID' => null, 'message' => 'Email address already registered'];
            }

            // Check if username already exists
            $existingUsername = Database::fetchOne(
                "SELECT userID FROM tblUsers WHERE username = ?",
                [$username],
                's'
            );

            if ($existingUsername) {
                return ['success' => false, 'userID' => null, 'message' => 'Username already taken'];
            }

            // 🔒 Validate and hash password (if provided)
            $passwordHash = null;
            if (!empty($password)) {
                $validation = SecurityUtils::validatePassword($password);
                if (!$validation['valid']) {
                    return [
                        'success' => false,
                        'userID' => null,
                        'message' => implode(', ', $validation['errors'])
                    ];
                }

                $passwordHash = SecurityUtils::hashPassword($password);
            }

            // 🆔 Generate UUID for user
            $userUUID = self::generateUUID();

            // 🧒 Under-18s (#170): no surname is kept, and nobody joins an
            //    organisation by their e-mail address alone
            $under18 = ($age['childUntil'] ?? null) !== null;
            if ($under18) {
                $additionalData['lastName'] = null;
                $firstName = trim((string) ($additionalData['firstName'] ?? ''));
                $additionalData['displayName'] = $firstName !== '' ? $firstName : $username;
            }

            // 🏢 Check for organization by email domain
            $organizationID = null;
            $autoEnrolled = false;
            try {
                $orgData = $under18 ? null : Organization::findByEmailDomain($email);
                if ($orgData) {
                    // Check if auto-enrollment is enabled for this domain
                    $domain = substr(strrchr($email, '@'), 1);
                    $domainData = Database::fetchOne(
                        "SELECT autoEnroll FROM tblOrganizationDomains
                         WHERE domain = ? AND organizationID = ? AND isVerified = TRUE",
                        [$domain, $orgData['organizationID']],
                        'si'
                    );

                    if ($domainData && $domainData['autoEnroll']) {
                        $organizationID = $orgData['organizationID'];
                        $autoEnrolled = true;
                    }
                }
            } catch (Exception $e) {
                // Log but don't fail registration
                ErrorLogger::logError('Warning', 'Organization detection failed: ' . $e->getMessage(), __FILE__, __LINE__);
            }

            // 🗄️ Begin transaction
            Database::beginTransaction();

            // 📝 Insert user
            $query = "
                INSERT INTO tblUsers (
                    userUUID, username, email, passwordHash,
                    firstName, lastName, displayName,
                    organizationID, accountStatus, accountTier, createdAt
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'pending', 'free', NOW())
            ";

            Database::query($query, [
                $userUUID,
                $username,
                $email,
                $passwordHash,
                $additionalData['firstName'] ?? null,
                $additionalData['lastName'] ?? null,
                $additionalData['displayName'] ?? $username,
                $organizationID
            ], 'sssssssi');

            $userID = Database::getLastInsertId();

            // 🎂 Where the new account stands under the age rule (empty when it is off)
            if ($age !== []) {
                Database::query(
                    "UPDATE tblUsers SET ageStatus = ?, childUntil = ? WHERE userID = ?",
                    [$age['ageStatus'], $age['childUntil'], $userID],
                    'ssi'
                );
            }

            // 🏢 Add to organization members if auto-enrolled
            if ($organizationID && $autoEnrolled) {
                Database::query(
                    "INSERT INTO tblOrganizationMembers (organizationID, userID, role, joinedAt)
                     VALUES (?, ?, 'member', NOW())",
                    [$organizationID, $userID],
                    'ii'
                );

                ActivityLogger::log($userID, 'organization_auto_enrolled', 'organization', 'info',
                    'User auto-enrolled in organization', ['organization_id' => $organizationID]);
            }

            // 📧 Generate email verification token
            $verificationToken = SecurityUtils::generateToken();
            $verificationCode = SecurityUtils::generateNumericCode(6);
            $expiryDays = getSetting('email_verification.token_lifetime_days', 7);

            $tokenQuery = "
                INSERT INTO tblVerificationTokens (
                    userID, token, tokenType, email, code,
                    ipAddress, userAgent, expiresAt
                ) VALUES (?, ?, 'email_verification', ?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL ? DAY))
            ";

            Database::query($tokenQuery, [
                $userID,
                $verificationToken,
                $email,
                $verificationCode,
                getClientIP(),
                getUserAgent(),
                $expiryDays
            ], 'isssssi');

            // 📝 Log activity
            ActivityLogger::log($userID, 'registration', 'auth', 'info', 'New user registered', [
                'email' => $email,
                'username' => $username
            ]);

            // ✅ Commit transaction
            Database::commit();

            // 🎂 One age check, one account; a parent's code is tied to it now
            $approved = AgeGate::accountCreated((int) $userID);

            // 📧 Send verification email
            EmailService::sendVerificationEmail($email, $verificationToken, $verificationCode,
                (string) ($additionalData['returnTo'] ?? ''));

            return [
                'success' => true,
                'userID' => $userID,
                'message' => 'Registration successful. Please check your email to verify your account.'
                    . ($approved ? '' : ' It still needs a parent\'s or guardian\'s approval: sign in to ask for it.')
            ];

        } catch (Exception $e) {
            // ↩️ Rollback on error
            if (Database::isConnected()) {
                Database::rollback();
            }

            ErrorLogger::logError('Exception', $e->getMessage(), $e->getFile(), $e->getLine(), [
                'email' => $email ?? 'unknown',
                'username' => $username ?? 'unknown'
            ]);

            return [
                'success' => false,
                'userID' => null,
                'message' => 'Registration failed. Please try again later.'
            ];
        }
    }

    // ========================================================================
    // 🔑 USER LOGIN
    // ========================================================================

    /**
     * 🔓 User Login
     *
     * Authenticates user with email/username and password.
     *
     * @param string $identifier Email or username
     * @param string $password Password
     * @param bool $rememberMe Remember me option
     * @return array Login result ['success' => bool, 'userID' => int|null, 'message' => string, 'requiresMFA' => bool]
     */
    public static function login(string $identifier, string $password, bool $rememberMe = false): array
    {
        try {
            // 🚦 Check rate limiting
            $clientIP = getClientIP();
            $maxAttempts = getSetting('security.login.max_attempts', 5);
            $lockoutDuration = getSetting('security.login.lockout_duration', 1800);

            if (!SecurityUtils::checkRateLimit($clientIP, 'login', $maxAttempts, $lockoutDuration)) {
                ActivityLogger::log(null, 'login_rate_limited', 'security', 'warning',
                    'Login rate limit exceeded', ['ip' => $clientIP]);

                return [
                    'success' => false,
                    'userID' => null,
                    'message' => 'Too many login attempts. Please try again later.',
                    'requiresMFA' => false
                ];
            }

            // 🔍 Find user by email or username
            $identifier = SecurityUtils::sanitizeString($identifier);

            $query = "
                SELECT userID, userUUID, username, email, passwordHash,
                       displayName, accountStatus, accountTier,
                       failedLoginAttempts, lastFailedLogin,
                       TIMESTAMPDIFF(SECOND, NOW(), lockedUntil) AS lockSecondsLeft,
                       emailVerified, requiresPasswordChange
                FROM tblUsers
                WHERE (email = ? OR username = ?)
                AND deletedAt IS NULL
            ";

            $user = Database::fetchOne($query, [$identifier, $identifier], 'ss');

            if (!$user) {
                // 📝 Log failed attempt
                ActivityLogger::log(null, 'login_failed', 'auth', 'warning',
                    'Login failed: User not found', ['identifier' => $identifier]);

                return [
                    'success' => false,
                    'userID' => null,
                    'message' => 'Invalid credentials',
                    'requiresMFA' => false
                ];
            }

            // 🔒 Check account status
            if ($user['accountStatus'] === 'locked') {
                ActivityLogger::log($user['userID'], 'login_locked', 'security', 'warning',
                    'Login attempt on locked account');

                return [
                    'success' => false,
                    'userID' => null,
                    'message' => 'Account is locked. Please contact support.',
                    'requiresMFA' => false
                ];
            }

            if ($user['accountStatus'] === 'suspended') {
                return [
                    'success' => false,
                    'userID' => null,
                    'message' => 'Account is suspended. Please contact support.',
                    'requiresMFA' => false
                ];
            }

            // ⏳ Temporary lock after repeated wrong passwords. The password is
            //    not even checked while it lasts. It applies to passwords only,
            //    so a stranger guessing cannot block passkey or social sign-in.
            if ((int) ($user['lockSecondsLeft'] ?? 0) > 0) {
                $minutes = (int) ceil($user['lockSecondsLeft'] / 60);

                ActivityLogger::log($user['userID'], 'login_locked', 'security', 'warning',
                    'Password sign-in attempt during a temporary lock');

                return [
                    'success' => false,
                    'userID' => null,
                    'message' => "Too many wrong passwords. Try again in {$minutes} minute" .
                                 ($minutes === 1 ? '' : 's') . ', or reset your password.',
                    'requiresMFA' => false
                ];
            }

            // Note: Email verification is now checked after login via requireAuth()
            // Users can login but cannot access features until verified

            // ✅ Verify password
            if (empty($user['passwordHash']) || !SecurityUtils::verifyPassword($password, $user['passwordHash'])) {
                // 📈 Increment failed attempts
                self::handleFailedLogin($user['userID']);

                ActivityLogger::log($user['userID'], 'login_failed', 'auth', 'warning',
                    'Login failed: Invalid password');

                return [
                    'success' => false,
                    'userID' => null,
                    'message' => 'Invalid credentials',
                    'requiresMFA' => false
                ];
            }

            // 🔄 Check if password needs rehash
            if (SecurityUtils::needsRehash($user['passwordHash'])) {
                $newHash = SecurityUtils::hashPassword($password);
                Database::query(
                    "UPDATE tblUsers SET passwordHash = ? WHERE userID = ?",
                    [$newHash, $user['userID']],
                    'si'
                );
            }

            // 🔐 Password accepted. MFA, account status and session creation are
            //    shared with every other way of signing in — see signIn().
            return self::signIn((int) $user['userID'], $rememberMe, $_GET['redirect'] ?? '/dashboard');

        } catch (Exception $e) {
            ErrorLogger::logError('Exception', $e->getMessage(), $e->getFile(), $e->getLine());

            return [
                'success' => false,
                'userID' => null,
                'message' => 'Login failed. Please try again later.',
                'requiresMFA' => false
            ];
        }
    }

    // ========================================================================
    // 🚪 THE ONE SIGN-IN PATH
    // ========================================================================

    /**
     * 🚪 Sign in a user whose first factor has already been checked
     *
     * Password, passkey, emailed link and social sign-in all end here, so that
     * none of them can skip the account-status check or multi-factor
     * authentication. The CALLER must already have proved who the user is.
     *
     * When MFA applies (and this device is not trusted) no session is created:
     * the pending state is stored and the caller must send the browser to
     * /mfa/verify.
     *
     * @param int   $userID     The proven user
     * @param bool  $rememberMe Whether to set the persistent cookie
     * @param mixed $redirect   Where to go after MFA (sanitised here)
     *
     * @return array{success: bool, userID: int|null, message: string, requiresMFA: bool}
     */
    public static function signIn(int $userID, bool $rememberMe = false, mixed $redirect = '/dashboard'): array
    {
        $failed = static fn (string $message): array => [
            'success' => false,
            'userID' => null,
            'message' => $message,
            'requiresMFA' => false
        ];

        $blocked = self::accountBlockReason($userID);
        if ($blocked !== null) {
            ActivityLogger::log($userID, 'login_blocked', 'security', 'warning',
                'Sign-in refused: ' . $blocked);

            return $failed($blocked);
        }

        if (MFA::isEnabled($userID)) {
            // 🍪 Check if device is trusted (skip MFA for trusted devices)
            if (!MFA::isDeviceTrusted($userID)) {
                // A new session id for the pending state (session fixation).
                if (session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
                    session_regenerate_id(true);
                }

                $_SESSION['mfa_user_id'] = $userID;
                $_SESSION['mfa_required'] = true;
                $_SESSION['mfa_remember_me'] = $rememberMe;
                // Sanitised BEFORE it is stored (mfa/verify.php sanitises again).
                $_SESSION['redirect_after_login'] = sanitizeRedirectUrl($redirect);

                ActivityLogger::log($userID, 'mfa_challenge_issued', 'auth', 'info',
                    'MFA verification required for login');

                return [
                    'success' => true,
                    'userID' => $userID,
                    'message' => 'MFA verification required',
                    'requiresMFA' => true
                ];
            }

            ActivityLogger::log($userID, 'mfa_skipped_trusted_device', 'auth', 'info',
                'MFA skipped for trusted device');
        }

        // completeLogin() creates the tblUserSessions row. If it fails there is
        // no session, so success must not be reported.
        if (self::completeLogin($userID, $rememberMe) !== true) {
            ActivityLogger::log($userID, 'login_failed', 'auth', 'error',
                'Login failed: completeLogin() could not establish a session');

            ErrorLogger::logError('Warning',
                'completeLogin() returned false after successful credential check for userID ' . $userID,
                __FILE__, __LINE__);

            return $failed('Login failed. Please try again later.');
        }

        return [
            'success' => true,
            'userID' => $userID,
            'message' => 'Login successful',
            'requiresMFA' => false
        ];
    }

    /**
     * 🔗 May a social sign-in be linked to this existing account unasked?
     *
     * By default no: the person signs in first and links from their settings.
     * A global admin may turn on auth.social.auto_link_verified_email, which
     * then applies to Google and Apple only, when the provider says the e-mail
     * address is verified. Microsoft, Facebook and the rest never link this
     * way, because their answer does not reliably prove who owns the address.
     * An account that is blocked, or that uses MFA, is never linked unasked.
     * Nor is one whose own e-mail address was never verified: anyone can
     * register with somebody else's address and wait for them to arrive.
     *
     * @param string $provider      Provider key
     * @param mixed  $emailVerified The provider's claim (bool, or "true"/"false")
     * @param int    $userID        The account with the matching e-mail
     */
    public static function mayAutoLinkSocialAccount(string $provider, mixed $emailVerified, int $userID): bool
    {
        return filter_var(getSetting('auth.social.auto_link_verified_email', false), FILTER_VALIDATE_BOOLEAN)
            && in_array($provider, ['google', 'apple'], true)
            && filter_var($emailVerified, FILTER_VALIDATE_BOOLEAN)
            && self::accountBlockReason($userID) === null
            && (int) (Database::fetchOne("SELECT emailVerified FROM tblUsers WHERE userID = ?",
                [$userID], 'i')['emailVerified'] ?? 0) === 1
            && !MFA::isEnabled($userID);
    }

    /**
     * ⛔ Why this account may not sign in, or null if it may
     *
     * 'pending' accounts may sign in; unverified e-mail is handled afterwards
     * by requireAuth().
     *
     * @param int $userID User ID
     * @return string|null Message to show, or null
     */
    private static function accountBlockReason(int $userID): ?string
    {
        // ageStatus exists only once migration 064 has run
        $age = AgeRule::ready() ? ', ageStatus' : '';
        $user = Database::fetchOne(
            "SELECT accountStatus{$age} FROM tblUsers WHERE userID = ? AND deletedAt IS NULL",
            [$userID],
            'i'
        );

        if (!$user || $user['accountStatus'] === 'deleted') {
            return 'This account is not available.';
        }
        if ($user['accountStatus'] === 'locked') {
            return 'Account is locked. Please contact support.';
        }
        if ($user['accountStatus'] === 'suspended') {
            return 'Account is suspended. Please contact support.';
        }
        // The age rule (#170) closed it, or a parent withdrew their approval
        if (in_array($user['ageStatus'] ?? null, ['refused', 'withdrawn'], true)) {
            return 'This account cannot be used. Please contact support.';
        }

        return null;
    }

    /**
     * ✅ Complete Login Process
     *
     * Finalizes login after password (and optionally MFA) verification.
     *
     * @param int $userID User ID
     * @param bool $rememberMe Remember me option
     * @return bool Success status
     */
    private static function completeLogin(int $userID, bool $rememberMe = false): bool
    {
        try {
            // ⛔ Re-checked here because MFA completion arrives by this route:
            //    the account may have been suspended since the first factor.
            if (self::accountBlockReason($userID) !== null) {
                return false;
            }

            // 🔄 Reset failed login attempts
            Database::query(
                "UPDATE tblUsers SET failedLoginAttempts = 0, lastFailedLogin = NULL,
                        lockedUntil = NULL, lockoutCount = 0 WHERE userID = ?",
                [$userID],
                'i'
            );

            // 🎫 Create session
            $sessionToken = SecurityUtils::generateToken();
            $deviceInfo = self::getDeviceInfo();

            $sessionLifetime = $rememberMe ?
                getSetting('security.session.remember_lifetime', 2592000) : // 30 days
                getSetting('security.session.lifetime', 86400); // 24 hours

            $expiresAt = date('Y-m-d H:i:s', time() + $sessionLifetime);

            // 🔁 Is this browser already signed in? (signing in again)
            $previous = null;
            if (!empty($_SESSION['session_id']) && !empty($_SESSION['session_token'])) {
                $previous = Database::fetchOne(
                    "SELECT sessionID, userID FROM tblUserSessions
                     WHERE sessionID = ? AND sessionToken = ? AND isActive = TRUE AND expiresAt > NOW()",
                    [(int) $_SESSION['session_id'], hash('sha256', (string) $_SESSION['session_token'])],
                    'is'
                );
            }

            if (!empty($previous) && (int) $previous['userID'] === $userID) {
                // The same person: the session carries on with a new token and a
                // new sign-in time, so apps signed in from it still follow it
                $sessionID = (int) $previous['sessionID'];
                Database::query(
                    "UPDATE tblUserSessions SET sessionToken = ?, ipAddress = ?, userAgent = ?,
                            createdAt = NOW(), expiresAt = ? WHERE sessionID = ?",
                    [hash('sha256', $sessionToken), getClientIP(), getUserAgent(), $expiresAt, $sessionID],
                    'ssssi'
                );
            } else {
                $sessionQuery = "
                    INSERT INTO tblUserSessions (
                        sessionToken, userID, deviceType, deviceName,
                        ipAddress, userAgent, browserName, browserVersion,
                        osName, osVersion, isMobile, expiresAt
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ";

                Database::query($sessionQuery, [
                    hash('sha256', $sessionToken),
                    $userID,
                    $deviceInfo['deviceType'],
                    $deviceInfo['deviceName'],
                    getClientIP(),
                    getUserAgent(),
                    $deviceInfo['browserName'],
                    $deviceInfo['browserVersion'],
                    $deviceInfo['osName'],
                    $deviceInfo['osVersion'],
                    $deviceInfo['isMobile'],
                    $expiresAt
                ], 'sissssssssis'); // 🐛 B-055: last char must be 's' — $expiresAt is a
                // "Y-m-d H:i:s" DATETIME *string*, not an integer. The old 'i' caused
                // mysqli to coerce it via PHP's leading-numeric-substring int cast
                // (e.g. "2026-07-10 01:23:45" -> 2026), which fails strict-mode MySQL
                // with "Incorrect datetime value: '2026'" and silently produced NO
                // session row. Params in order: sessionToken(s), userID(i),
                // deviceType(s), deviceName(s), ipAddress(s), userAgent(s),
                // browserName(s), browserVersion(s), osName(s), osVersion(s),
                // isMobile(i), expiresAt(s) => "s i ssssssss i s" = "sissssssssis" (12 chars).

                $sessionID = Database::getLastInsertId();

                // Somebody else's session in this browser ends, as on sign-out
                if (!empty($previous)) {
                    Database::query(
                        "UPDATE tblUserSessions SET isActive = FALSE WHERE sessionID = ?",
                        [(int) $previous['sessionID']],
                        'i'
                    );
                    LogoutService::sessionsEnded((int) $previous['userID'], [(int) $previous['sessionID']]);
                    if (!$rememberMe && isset($_COOKIE['signula_session']) && !headers_sent()) {
                        setcookie('signula_session', '', time() - 3600, '/');
                    }
                }
            }
            self::$currentUserID = null;
            self::$currentUser = null;

            // 🔄 Regenerate session ID to prevent session fixation attacks
            // @see https://www.php.net/manual/en/function.session-regenerate-id.php
            session_regenerate_id(true);

            // 💾 Store in PHP session
            $_SESSION['user_id'] = $userID;
            // 🐛 B-065: ALSO set a camelCase alias. All 13 settings/*.php pages
            // (profile, security, mfa, passkeys, privacy, …) read the user id
            // as `$_SESSION['userID']` directly (e.g. `$userID = $_SESSION['userID'];`),
            // but every browser login flow (password Auth::login(), OAuth
            // Auth::loginOAuth(), and browser MFA completion via mfa/verify.php)
            // funnels through THIS method, which only ever wrote the snake_case
            // `user_id`. Result: for a genuinely-logged-in user, `$userID` came
            // out null on those pages → AvatarService::resolve(null) TypeError →
            // fatal BEFORE the page ever reached its layout. Writing BOTH keys
            // makes the legacy camelCase readers work unchanged while every
            // existing `user_id` reader (Auth, SessionGuard, BaseController,
            // Auth/MFA API controllers) is untouched. NEVER remove `user_id`.
            $_SESSION['userID'] = $userID;
            $_SESSION['session_id'] = $sessionID;
            $_SESSION['session_token'] = $sessionToken;
            unset($_SESSION['logout_token']); // a new sign-in gets its own

            // 🍪 Set cookie for remember me
            if ($rememberMe) {
                setcookie(
                    'signula_session',
                    $sessionToken,
                    [
                        'expires' => time() + $sessionLifetime,
                        'path' => '/',
                        'domain' => '',
                        'secure' => ENVIRONMENT === 'production',
                        'httponly' => true,
                        'samesite' => 'Lax'
                    ]
                );
            }

            // 📝 Update last login
            Database::query(
                "UPDATE tblUsers SET lastLoginAt = NOW(), lastLoginIP = ?, lastLoginUserAgent = ? WHERE userID = ?",
                [getClientIP(), getUserAgent(), $userID],
                'ssi'
            );

            // 📝 Log successful login
            ActivityLogger::log($userID, 'login_success', 'auth', 'info', 'User logged in successfully', [
                'session_id' => $sessionID,
                'remember_me' => $rememberMe
            ]);

            return true;

        } catch (Exception $e) {
            ErrorLogger::logError('Exception', $e->getMessage(), $e->getFile(), $e->getLine());
            return false;
        }
    }

    /**
     * 🔑 Create the session after a second factor
     *
     * Public wrapper around completeLogin(), used by mfa/verify.php once the
     * second factor has passed. A FIRST factor (including a social provider)
     * must go through signIn() instead, which applies MFA.
     *
     * @param int  $userID     The authenticated user's ID
     * @param bool $rememberMe Whether to set a persistent remember-me cookie
     *
     * @return bool True if login session was created successfully
     *
     * @see https://www.php.net/manual/en/function.session-regenerate-id.php
     */
    public static function loginOAuth(int $userID, bool $rememberMe = false): bool
    {
        return self::completeLogin($userID, $rememberMe);
    }

    /**
     * ❌ Handle Failed Login Attempt
     *
     * Increments failed login counter and locks account if necessary.
     *
     * @param int $userID User ID
     */
    private static function handleFailedLogin(int $userID): void
    {
        try {
            // Increment failed attempts
            Database::query(
                "UPDATE tblUsers SET failedLoginAttempts = failedLoginAttempts + 1, lastFailedLogin = NOW() WHERE userID = ?",
                [$userID],
                'i'
            );

            // Lock for a while once the limit is reached. Each further lock is
            // twice as long (15, 30, 60 minutes...) up to the maximum. The
            // status column is left alone: 'locked' there means an admin did it.
            $maxAttempts = max(1, (int) getSetting('security.login.max_attempts', 5));
            $baseMinutes = max(1, (int) getSetting('security.login.lockout_minutes', 15));
            $maxMinutes = max($baseMinutes, (int) getSetting('security.login.lockout_max_minutes', 1440));

            // One statement, so simultaneous failures start only one lock.
            Database::query(
                "UPDATE tblUsers
                 SET lockoutCount = lockoutCount + 1,
                     lockedUntil = NOW() + INTERVAL LEAST(?, ? * POW(2, LEAST(lockoutCount - 1, 20))) MINUTE,
                     failedLoginAttempts = 0
                 WHERE userID = ? AND failedLoginAttempts >= ?",
                [$maxMinutes, $baseMinutes, $userID, $maxAttempts],
                'iiii'
            );

            if (Database::getAffectedRows() === 1) {
                $lock = Database::fetchOne(
                    "SELECT lockedUntil, TIMESTAMPDIFF(MINUTE, NOW(), lockedUntil) AS minutes FROM tblUsers WHERE userID = ?",
                    [$userID],
                    'i'
                );
                $lockoutMinutes = (int) $lock['minutes'];

                ActivityLogger::log($userID, 'account_locked', 'security', 'critical',
                    "Password sign-in locked for {$lockoutMinutes} minutes after repeated failures");

                // 📧 Send lockout notification email
                $userDetails = Database::fetchOne(
                    "SELECT email, firstName, lastName FROM tblUsers WHERE userID = ?",
                    [$userID],
                    'i'
                );

                if ($userDetails) {
                    $baseURL = getSetting('url.base', 'https://signula.id');
                    $displayName = trim($userDetails['firstName'] . ' ' . $userDetails['lastName']) ?: 'User';
                    $lockedUntil = $lock['lockedUntil'] . ' UTC';

                    $emailVariables = [
                        'displayName' => $displayName,
                        'email' => $userDetails['email'],
                        'failedAttempts' => $maxAttempts,
                        'lockedUntil' => $lockedUntil,
                        'lockoutMinutes' => $lockoutMinutes,
                        'ipAddress' => $_SERVER['REMOTE_ADDR'] ?? 'Unknown',
                        'resetPasswordUrl' => "{$baseURL}/forgot-password"
                    ];

                    EmailService::sendTemplateEmail(
                        $userDetails['email'],
                        'account_lockout',
                        $emailVariables,
                        $userID,
                        1  // High priority
                    );
                }
            }

        } catch (Exception $e) {
            ErrorLogger::logError('Exception', $e->getMessage(), $e->getFile(), $e->getLine());
        }
    }

    // ========================================================================
    // 🚪 USER LOGOUT
    // ========================================================================

    /**
     * 🚪 Logout User
     *
     * Terminates current session and logs out user.
     *
     * @return bool Success status
     */
    public static function logout(): bool
    {
        try {
            $userID = self::getCurrentUserID();
            $sessionID = $_SESSION['session_id'] ?? null;

            // 🗑️ Invalidate session in database
            if ($sessionID) {
                Database::query(
                    "UPDATE tblUserSessions SET isActive = FALSE WHERE sessionID = ?",
                    [$sessionID],
                    'i'
                );
            }

            // 🚪 Tell the apps used in this session
            if ($userID && $sessionID) {
                LogoutService::sessionsEnded((int) $userID, [(int) $sessionID]);
            }

            // 📝 Log logout
            if ($userID) {
                ActivityLogger::log($userID, 'logout', 'auth', 'info', 'User logged out');
            }

            // 🧹 Clear session
            $_SESSION = [];

            // 🍪 Delete cookie
            if (isset($_COOKIE['signula_session'])) {
                setcookie('signula_session', '', time() - 3600, '/');
            }

            // 💥 Destroy session
            session_destroy();

            return true;

        } catch (Exception $e) {
            ErrorLogger::logError('Exception', $e->getMessage(), $e->getFile(), $e->getLine());
            return false;
        }
    }

    // ========================================================================
    // ✅ SESSION VALIDATION
    // ========================================================================

    /**
     * ✅ Check if User is Authenticated
     *
     * @return bool Authentication status
     */
    public static function isAuthenticated(): bool
    {
        return self::getCurrentUserID() !== null;
    }

    /**
     * 👤 Get Current User ID
     *
     * @return int|null User ID or null if not authenticated
     */
    public static function getCurrentUserID(): ?int
    {
        if (self::$currentUserID !== null) {
            return self::$currentUserID;
        }

        // Check PHP session
        if (!empty($_SESSION['user_id']) && !empty($_SESSION['session_token'])) {
            $sessionToken = hash('sha256', $_SESSION['session_token']);

            $session = Database::fetchOne(
                "SELECT userID FROM tblUserSessions WHERE sessionToken = ? AND isActive = TRUE AND expiresAt > NOW()",
                [$sessionToken],
                's'
            );

            if ($session) {
                self::$currentUserID = (int)$session['userID'];
                return self::$currentUserID;
            }
        }

        // Check cookie (for remember me)
        if (!empty($_COOKIE['signula_session'])) {
            $sessionToken = hash('sha256', $_COOKIE['signula_session']);

            $session = Database::fetchOne(
                "SELECT userID, sessionID FROM tblUserSessions WHERE sessionToken = ? AND isActive = TRUE AND expiresAt > NOW()",
                [$sessionToken],
                's'
            );

            if ($session) {
                // Restore session
                $_SESSION['user_id'] = $session['userID'];
                // 🐛 B-065: camelCase alias for the 13 settings/*.php pages that
                // read `$_SESSION['userID']` (see completeLogin() above for the
                // full rationale). Cast to int to match what those pages then
                // pass into typed APIs like AvatarService::resolve(int $userID).
                $_SESSION['userID'] = (int)$session['userID'];
                $_SESSION['session_id'] = $session['sessionID'];
                $_SESSION['session_token'] = $_COOKIE['signula_session'];

                self::$currentUserID = (int)$session['userID'];
                return self::$currentUserID;
            }
        }

        return null;
    }

    /**
     * Send the normal "confirm your email address" message with a new token,
     * for an account whose address nobody has checked yet.
     */
    public static function startEmailVerification(int $userID, string $email): void
    {
        $token = SecurityUtils::generateToken();
        $code = SecurityUtils::generateNumericCode(6);
        $days = (int) getSetting('email_verification.token_lifetime_days', 7);

        Database::query(
            "INSERT INTO tblVerificationTokens
                (userID, token, tokenType, email, code, ipAddress, userAgent, expiresAt)
             VALUES (?, ?, 'email_verification', ?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL ? DAY))",
            [$userID, $token, $email, $code, getClientIP(), getUserAgent(), $days],
            'isssssi'
        );

        EmailService::sendVerificationEmail($email, $token, $code);
    }

    /**
     * Cancel every link and code already emailed to this account. Called when
     * the address changes: whoever reads the old inbox must not be able to
     * confirm the new address, reset the password or sign in.
     */
    public static function voidEmailedTokens(int $userID): void
    {
        Database::query(
            "UPDATE tblVerificationTokens SET isUsed = TRUE, usedAt = NOW()
             WHERE userID = ? AND tokenType IN ('email_verification', 'password_reset', 'email_otp', 'mfa_setup', 'email_change')
               AND isUsed = FALSE",
            [$userID],
            'i'
        );
        Database::query(
            "UPDATE tblPasswordlessTokens SET isUsed = 1, used = 1 WHERE userID = ? AND isUsed = 0",
            [$userID],
            'i'
        );
    }

    /** The providers oauth/authorize accepts for signing in and connecting */
    public const SIGN_IN_PROVIDERS = ['google', 'microsoft', 'facebook', 'apple', 'oidc', 'lastpass'];

    /**
     * May this provider be used, for signing in or connecting? Only when it is
     * switched on and has what it needs to start. oauth/authorize and
     * oauth/callback refuse on it, and every button asks it too.
     */
    public static function canConnectProvider(string $provider): bool
    {
        $needs = match ($provider) {
            // Apple signs its own requests with the private key, so has no stored secret
            'apple' => ['client_id', 'team_id', 'key_id', 'private_key'],
            'oidc', 'lastpass' => ['client_id', 'client_secret', 'issuer'],
            default => ['client_id', 'client_secret'],
        };
        foreach ($needs as $name) {
            if (empty(self::providerSetting($provider, $name))) {
                return false;
            }
        }

        return in_array($provider, self::SIGN_IN_PROVIDERS, true)
            && getSetting("oauth.{$provider}.enabled", '0') == '1';
    }

    /**
     * A sign-in provider's setting. The settings page used to save Facebook's
     * as app_id and app_secret, so those are still read when the usual name is empty.
     */
    public static function providerSetting(string $provider, string $name): string
    {
        $value = (string) getSetting("oauth.{$provider}.{$name}", '');
        $older = ['client_id' => 'app_id', 'client_secret' => 'app_secret'];
        if ($value === '' && $provider === 'facebook' && isset($older[$name])) {
            $value = (string) getSetting("oauth.facebook.{$older[$name]}", '');
        }

        return $value;
    }

    public const PASSKEYS_OFF = 'Passkeys are turned off on this site.';

    /** May passkeys be added and used? On unless an administrator turns it off */
    public static function passkeysEnabled(): bool
    {
        return filter_var(getSetting('auth.webauthn.enabled', true), FILTER_VALIDATE_BOOLEAN);
    }

    /** For the passkey addresses: refuse the request when passkeys are off */
    public static function refuseIfPasskeysOff(): void
    {
        if (self::passkeysEnabled()) {
            return;
        }
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => self::PASSKEYS_OFF, 'message' => self::PASSKEYS_OFF,
            'errors' => [self::PASSKEYS_OFF], 'meta' => ['timestamp' => gmdate('c'), 'version' => 'v1',
            'request_id' => bin2hex(random_bytes(16))]]);
        exit;
    }

    /** How long a sign-in counts as proof for adding another way to sign in */
    public const RECENT_SIGN_IN_SECONDS = 600;

    /**
     * Did this person sign in, in this browser, in the last few minutes?
     * Asked before adding another way into the account. Judged on the database
     * clock, which also stamps the sign-in.
     */
    public static function signedInRecently(int $userID): bool
    {
        return Database::fetchOne(
            "SELECT 1 AS x FROM tblUserSessions
             WHERE sessionID = ? AND userID = ? AND createdAt > DATE_SUB(NOW(), INTERVAL ? SECOND)",
            [(int) ($_SESSION['session_id'] ?? 0), $userID, self::RECENT_SIGN_IN_SECONDS],
            'iii'
        ) !== null;
    }

    /** May a signed-in person be asked to sign in again on the way to $returnTo? */
    public static function isReauthReturn(string $returnTo): bool
    {
        return str_starts_with($returnTo, '/oauth/authorize-idp?')
            || str_starts_with($returnTo, '/oauth/authorize?')
            || $returnTo === '/auth/passkey-register'
            || $returnTo === '/settings/billing';
    }

    /** The sign-in page, asking somebody already signed in to prove it is them */
    public static function reauthUrl(string $returnTo): string
    {
        return '/login?reauth=1&redirect=' . urlencode($returnTo);
    }

    /**
     * Would the account still have a way to sign in after unlinking a social
     * account? A password, another linked account whose provider can be used
     * (canConnectProvider) or an active passkey, while passkeys are on, counts.
     * E-mailed sign-in links are not counted: they depend on mail arriving.
     * Every unlink route must ask this first.
     *
     * @param int      $userID    The account
     * @param string   $provider  Provider being unlinked
     * @param int|null $accountID Only this one link is being removed; null
     *                            means every link to that provider
     */
    public static function canUnlinkSocialAccount(int $userID, string $provider, ?int $accountID = null): bool
    {
        [$others, $value, $type] = $accountID === null
            ? ['provider <> ?', $provider, 's']
            : ['oauthAccountID <> ?', $accountID, 'i'];

        return self::getPasswordHash($userID) !== ''
            || self::hasUsableLink($userID, $others, $value, $type)
            || self::hasUsablePasskey($userID, 0);
    }

    /** The same question before removing a passkey */
    public static function canRemovePasskey(int $userID, int $credentialID): bool
    {
        // While passkeys are off a stored one is not a way in, so nothing is lost
        return !self::passkeysEnabled()
            || self::getPasswordHash($userID) !== ''
            || self::hasUsableLink($userID, 'provider <> ?', '', 's')
            || self::hasUsablePasskey($userID, $credentialID);
    }

    private static function hasUsableLink(int $userID, string $condition, string|int $value, string $type): bool
    {
        $links = Database::fetchAll(
            "SELECT DISTINCT provider FROM tblOAuthAccounts WHERE userID = ? AND {$condition}",
            [$userID, $value], "i{$type}"
        ) ?: [];
        foreach ($links as $link) {
            if (self::canConnectProvider((string) $link['provider'])) {
                return true;
            }
        }

        return false;
    }

    private static function hasUsablePasskey(int $userID, int $exceptCredentialID): bool
    {
        return self::passkeysEnabled() && Database::fetchOne(
            "SELECT 1 AS x FROM tblWebAuthnCredentials
             WHERE userID = ? AND isActive = 1 AND credentialID <> ? LIMIT 1",
            [$userID, $exceptCredentialID], 'ii'
        ) !== null;
    }

    /**
     * The stored password hash, or '' when the account has none.
     * getCurrentUser() leaves it out on purpose, so pages that must check the
     * current password ask for it here.
     */
    public static function getPasswordHash(int $userID): string
    {
        $row = Database::fetchOne("SELECT passwordHash FROM tblUsers WHERE userID = ?", [$userID], 'i');

        return (string) ($row['passwordHash'] ?? '');
    }

    /**
     * 🔐 Ask a signed-in person for their password again.
     *
     * Every "type your password to continue" step must use this rather than
     * password_verify(): wrong answers count towards the same temporary
     * lock-out as the sign-in page, so a borrowed session or app token cannot
     * be used to guess the password without limit.
     *
     * @return array{success: bool, message: string}
     */
    public static function confirmPassword(int $userID, string $password): array
    {
        $user = Database::fetchOne(
            "SELECT passwordHash, TIMESTAMPDIFF(SECOND, NOW(), lockedUntil) AS lockedSeconds
             FROM tblUsers WHERE userID = ? AND deletedAt IS NULL",
            [$userID],
            'i'
        );

        if ($user && (int) $user['lockedSeconds'] > 0) {
            $minutes = (int) ceil($user['lockedSeconds'] / 60);
            return ['success' => false,
                'message' => "Too many wrong passwords. Try again in {$minutes} minutes."];
        }

        if (!$user || empty($user['passwordHash'])
            || !SecurityUtils::verifyPassword($password, $user['passwordHash'])) {
            if ($user) {
                self::handleFailedLogin($userID);
            }
            return ['success' => false, 'message' => 'Password is incorrect.'];
        }

        Database::query("UPDATE tblUsers SET failedLoginAttempts = 0 WHERE userID = ?", [$userID], 'i');

        return ['success' => true, 'message' => ''];
    }

    /**
     * 👥 Get Current User Data
     *
     * 🐛 B-053 fix (HIGH): the SELECT below previously omitted the 4 admin/
     * partner-context flags (`isSuperAdmin`, `isAdmin`, `isPartnerAdmin`,
     * `partnerID`) that 50 call sites across web/public_html read straight off
     * this array (e.g. `$userInfo['isSuperAdmin']`, `(int)($userInfo['partnerID']
     * ?? 0)`). Every admin/partner gate therefore failed CLOSED (undefined
     * array key -> falsy/0), 403'ing real admins. This method now enriches the
     * base tblUsers row with those 4 keys — ADDITIVELY, so every pre-existing
     * key/consumer keeps working unchanged.
     *
     * @return array|null User data or null if not authenticated
     */
    public static function getCurrentUser(): ?array
    {
        if (self::$currentUser !== null) {
            return self::$currentUser;
        }

        $userID = self::getCurrentUserID();

        if ($userID === null) {
            return null;
        }

        // 🔑 `isSuperAdmin` is a REAL tblUsers column (BOOLEAN NOT NULL DEFAULT
        // FALSE, added by _database/migrations/009_multi_tier_admin.sql, with
        // its own idx_super_admin index) — this is the SIGNula-owner "god mode"
        // flag, global and NOT tied to any partner.
        $query = "
            SELECT userID, userUUID, username, email, firstName, lastName,
                   displayName, profilePicture, phoneNumber, locale, timezone,
                   accountStatus, accountTier, emailVerified, lastLoginAt, createdAt,
                   isSuperAdmin
            FROM tblUsers
            WHERE userID = ? AND deletedAt IS NULL
        ";

        $user = Database::fetchOne($query, [$userID], 'i');

        if ($user === null) {
            return null;
        }

        // 🔢 mysqli returns BOOLEAN columns as the string '0'/'1' — normalise
        // to a real PHP bool so `$userInfo['isSuperAdmin']` truthiness checks
        // behave exactly as the 28 call sites across web/public_html expect.
        $user['isSuperAdmin'] = (bool)(int)$user['isSuperAdmin'];

        // 🤝 `partnerID` is NOT a tblUsers column — it is derived from the
        // user's ACTIVE partner-team membership in tblPartnerTeamMembers
        // (see _database/migrations/009_multi_tier_admin.sql). A user can, in
        // principle, belong to more than one partner's team; we resolve a
        // single "primary" membership (root-admin memberships preferred, then
        // lowest partnerID for a stable/deterministic pick) since the 50
        // consumers all treat `partnerID` as a single active-partner-context
        // value (e.g. `(int)($userInfo['partnerID'] ?? 0)`).
        //
        // Mirrors AccessControl::isAdmin()/isPartnerAdmin() semantics
        // (web/_backend/AccessControl.php): isAdmin = isSuperAdmin() ||
        // has-any-active-membership; isPartnerAdmin (in THIS additive,
        // membership-count sense) = has-any-active-membership. We deliberately
        // do NOT instantiate AccessControl here (its constructor takes
        // ($db, $sessionManager) and pulling it into Auth risks an
        // Auth <-> SessionManager <-> AccessControl load cycle) — this is a
        // single, self-contained, resilient (zero-row-safe) prepared query.
        $membership = Database::fetchOne(
            "
                SELECT m.partnerID, m.role, m.isRootAdmin
                FROM tblPartnerTeamMembers m
                JOIN tblPartners p ON p.partnerID = m.partnerID AND p.status = 'active'
                WHERE m.userID = ? AND m.status = 'active'
                ORDER BY m.role IN ('root-admin', 'admin') DESC, m.isRootAdmin DESC, m.partnerID ASC
                LIMIT 1
            ",
            [$userID],
            'i'
        );

        $hasActiveMembership = ($membership !== null);

        // 🚩 Enriched, DERIVED flags — additive keys only, every pre-existing
        // key above is untouched.
        $user['partnerID']      = $hasActiveMembership ? (int)$membership['partnerID'] : null;
        $user['isPartnerAdmin'] = $hasActiveMembership
            && in_array($membership['role'], ['root-admin', 'admin'], true);
        $user['isAdmin']        = $user['isSuperAdmin'] || $hasActiveMembership;

        // 💾 Cache the FULLY ENRICHED array (not the raw DB row) so repeat
        // calls within the same request stay consistent with this first
        // resolution.
        self::$currentUser = $user;

        return self::$currentUser;
    }

    /**
     * 🔄 Require Authentication
     *
     * Redirects to login if not authenticated.
     * Also enforces the age check (#170) and email verification.
     *
     * @param string $redirectTo URL to redirect after login
     * @param bool $skipVerificationCheck Skip email verification check
     * @param bool $skipAgeCheck Only for pages a person must reach before
     *                           answering: exporting or deleting their data
     */
    public static function requireAuth(
        string $redirectTo = '',
        bool $skipVerificationCheck = false,
        bool $skipAgeCheck = false
    ): void {
        if (!self::isAuthenticated()) {
            $loginURL = '/login';

            if (!empty($redirectTo)) {
                $loginURL .= '?redirect=' . urlencode($redirectTo);
            } else {
                $currentURL = getCurrentURL();
                $loginURL .= '?redirect=' . urlencode($currentURL);
            }

            redirect($loginURL);
        }

        // 🎂 Asked before anything else is shown
        if (!$skipAgeCheck) {
            self::stopIfAgeCheckDue();
        }

        // 📧 Check email verification requirement
        if (!$skipVerificationCheck && self::requiresEmailVerification()) {
            redirect('/verify-required');
        }
    }

    /** 🎂 Does the signed-in account still owe the age check an answer? (#170) */
    public static function requiresAgeCheck(): bool
    {
        return AgeRule::isDue(self::getCurrentUserID());
    }

    /**
     * 🎂 End the request if the age check is due: a page goes to /age-check,
     * an AJAX or API address answers 403. Does nothing for a visitor who is
     * not signed in, so it goes after the sign-in check.
     */
    private static function stopIfAgeCheckDue(bool $json = false): void
    {
        if (!self::requiresAgeCheck()) {
            return;
        }
        if ($json) {
            if (!headers_sent()) {
                http_response_code(403);
                header('Content-Type: application/json; charset=utf-8');
            }
            $message = 'Please open SIGNula and answer the age check first.';
            echo json_encode(['success' => false, 'error' => $message, 'message' => $message]);
            exit;
        }
        $back = sanitizeRedirectUrl($_SERVER['REQUEST_URI'] ?? null, '');
        redirect('/age-check' . ($back !== '' ? '?redirect=' . urlencode($back) : ''));
        exit; // redirect() returns once output has started
    }

    /**
     * 📧 Check if Current User Requires Email Verification
     *
     * @return bool True if verification is required
     */
    public static function requiresEmailVerification(): bool
    {
        return SignInGate::emailConfirmationDue(self::getCurrentUserID());
    }

    /**
     * 🚧 End the request if the signed-in account still owes the age check
     * (#170) or has to confirm its e-mail address (#181): a page is sent to
     * where that is done, an AJAX or API address answers 403. Does nothing for
     * a visitor who is not signed in, so it goes after the sign-in check.
     *
     * @param string|null $back Where to return to afterwards; this address if null
     */
    public static function stopIfSignInHeld(bool $json = false, ?string $back = null): void
    {
        $hold = SignInGate::holds(self::getCurrentUserID());
        if ($hold === null) {
            return;
        }
        if ($json) {
            if (!headers_sent()) {
                http_response_code(403);
                header('Content-Type: application/json; charset=utf-8');
            }
            $message = SignInGate::message($hold);
            echo json_encode(['success' => false, 'error' => $message, 'message' => $message]);
            exit;
        }
        $back = sanitizeRedirectUrl($back ?? $_SERVER['REQUEST_URI'] ?? null, '');
        redirect(($hold === SignInGate::AGE ? '/age-check' : '/verify-required')
            . ($back !== '' ? '?redirect=' . urlencode($back) : ''));
        exit; // redirect() returns once output has started
    }

    // ========================================================================
    // 🔧 UTILITY FUNCTIONS
    // ========================================================================

    /**
     * 🆔 Generate UUID v4
     *
     * @return string UUID
     */
    private static function generateUUID(): string
    {
        $data = random_bytes(16);
        $data[6] = chr(ord($data[6]) & 0x0f | 0x40); // Version 4
        $data[8] = chr(ord($data[8]) & 0x3f | 0x80); // Variant

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }

    /**
     * 📱 Get Device Information
     *
     * @return array Device information
     */
    private static function getDeviceInfo(): array
    {
        $userAgent = getUserAgent();

        // Basic device detection (can be enhanced with a library)
        $deviceInfo = [
            'deviceType' => 'web',
            'deviceName' => 'Web Browser',
            'browserName' => 'Unknown',
            'browserVersion' => '',
            'osName' => 'Unknown',
            'osVersion' => '',
            'isMobile' => false
        ];

        // Detect mobile
        if (preg_match('/mobile|android|iphone|ipad|ipod/i', $userAgent)) {
            $deviceInfo['isMobile'] = true;
            $deviceInfo['deviceType'] = preg_match('/ipad|tablet/i', $userAgent) ? 'tablet' : 'mobile_ios';
        }

        // Detect browser
        if (preg_match('/Firefox\/([0-9.]+)/i', $userAgent, $matches)) {
            $deviceInfo['browserName'] = 'Firefox';
            $deviceInfo['browserVersion'] = $matches[1];
        } elseif (preg_match('/Chrome\/([0-9.]+)/i', $userAgent, $matches)) {
            $deviceInfo['browserName'] = 'Chrome';
            $deviceInfo['browserVersion'] = $matches[1];
        } elseif (preg_match('/Safari\/([0-9.]+)/i', $userAgent, $matches)) {
            $deviceInfo['browserName'] = 'Safari';
            $deviceInfo['browserVersion'] = $matches[1];
        }

        // Detect OS
        if (preg_match('/Windows NT ([0-9.]+)/i', $userAgent, $matches)) {
            $deviceInfo['osName'] = 'Windows';
            $deviceInfo['osVersion'] = $matches[1];
        } elseif (preg_match('/Mac OS X ([0-9._]+)/i', $userAgent, $matches)) {
            $deviceInfo['osName'] = 'macOS';
            $deviceInfo['osVersion'] = str_replace('_', '.', $matches[1]);
        } elseif (preg_match('/Linux/i', $userAgent)) {
            $deviceInfo['osName'] = 'Linux';
        }

        return $deviceInfo;
    }

    // ========================================================================
    // 🔐 PASSWORD MANAGEMENT
    // ========================================================================

    /**
     * 🔄 Change Password (Authenticated User)
     *
     * Validates current password, checks password history, updates password,
     * records in history, and sends security notification email.
     *
     * @param int    $userID          The user's ID
     * @param string $currentPassword The user's current password (plaintext for verification)
     * @param string $newPassword     The new password (plaintext, will be hashed)
     * @return array ['success' => bool, 'message' => string]
     *
     * @see https://cheatsheetseries.owasp.org/cheatsheets/Authentication_Cheat_Sheet.html#implement-proper-password-strength-controls
     */
    public static function changePassword(
        int $userID,
        string $currentPassword,
        string $newPassword
    ): array {
        try {
            // 🔍 Fetch user's current password hash
            $user = Database::fetchOne(
                "SELECT userID, email, displayName, passwordHash FROM tblUsers WHERE userID = ? AND deletedAt IS NULL",
                [$userID],
                'i'
            );

            if (!$user) {
                return ['success' => false, 'message' => 'User not found.'];
            }

            // ✅ Verify current password (counted and limited)
            $check = self::confirmPassword($userID, $currentPassword);
            if (!$check['success']) {
                // 📝 Log failed attempt
                if (class_exists('ActivityLogger')) {
                    ActivityLogger::log(
                        (int) $userID,
                        'password_change_failed',
                        'security',
                        'warning',
                        'Incorrect current password provided during password change'
                    );
                }
                return ['success' => false, 'message' => $check['message'], 'code' => 'wrong_password'];
            }

            // 🔒 Validate new password strength
            $validation = SecurityUtils::validatePassword($newPassword);
            if (!$validation['valid']) {
                return ['success' => false, 'message' => implode(' ', $validation['errors'])];
            }

            // 🚫 Check new password isn't the same as current
            if (password_verify($newPassword, $user['passwordHash'])) {
                return ['success' => false, 'message' => 'New password must be different from your current password.'];
            }

            // 🔍 Check password history for reuse
            $historyCheck = self::checkPasswordHistory($userID, $newPassword);
            if (!$historyCheck['allowed']) {
                return ['success' => false, 'message' => $historyCheck['message']];
            }

            // 🔄 Begin transaction
            Database::beginTransaction();

            // 📝 Record current password in history BEFORE changing it
            self::recordPasswordHistory($userID, $user['passwordHash'], 'user', 'change');

            // 🔐 Hash and update new password
            $newHash = SecurityUtils::hashPassword($newPassword);
            Database::query(
                "UPDATE tblUsers SET passwordHash = ?, updatedAt = NOW() WHERE userID = ?",
                [$newHash, $userID],
                'si'
            );

            // 🔒 Apps signed in with the old password must sign in again
            TokenService::revokeAllForUser((int) $userID, TokenService::REASON_PASSWORD_CHANGE);

            // 🚪 Every other website session ends; the one making the change
            //    stays (a call made with an app token has none, so all end)
            $keep = (int) ($_SESSION['user_id'] ?? 0) === $userID ? (int) ($_SESSION['session_id'] ?? 0) : 0;
            Database::query(
                "UPDATE tblUserSessions SET isActive = FALSE WHERE userID = ? AND sessionID <> ?",
                [$userID, $keep],
                'ii'
            );

            // ✅ Commit transaction
            Database::commit();

            // 🚪 Tell apps (the session kept above stays signed in)
            LogoutService::everythingEnded($userID, 'password_change', $keep ?: null);

            // 📝 Log success
            if (class_exists('ActivityLogger')) {
                ActivityLogger::log(
                    (int) $userID,
                    'password_changed',
                    'security',
                    'info',
                    'Password changed successfully via settings page'
                );
            }

            // 📧 Send security notification email
            self::sendPasswordChangedNotification($userID, $user['email'], $user['displayName'] ?? '', 'Settings page');

            return ['success' => true, 'message' => 'Password changed successfully!'];

        } catch (Exception $e) {
            if (Database::isConnected()) {
                Database::rollback();
            }

            if (class_exists('ErrorLogger')) {
                ErrorLogger::logError('Exception', $e->getMessage(), $e->getFile(), $e->getLine());
            }

            return ['success' => false, 'message' => 'An error occurred while changing your password. Please try again.'];
        }
    }

    /**
     * 🔍 Check Password History for Reuse
     *
     * Verifies that the new password hasn't been used recently by comparing
     * against the last N stored hashes (N is configurable via
     * security.password.history_count setting).
     *
     * @param int    $userID      The user's ID
     * @param string $newPassword The candidate new password (plaintext)
     * @return array ['allowed' => bool, 'message' => string]
     *
     * @see https://pages.nist.gov/800-63-3/sp800-63b.html — NIST password guidelines
     */
    public static function checkPasswordHistory(int $userID, string $newPassword): array
    {
        // 📊 Get the configured history count
        $historyCount = (int) getSetting('security.password.history_count', 5);

        // 🔓 If history check is disabled (0), allow all passwords
        if ($historyCount <= 0) {
            return ['allowed' => true, 'message' => ''];
        }

        try {
            // 🔍 Fetch the last N password hashes for this user
            $previousHashes = Database::fetchAll(
                "SELECT passwordHash FROM tblPasswordHistory
                 WHERE userID = ?
                 ORDER BY createdAt DESC
                 LIMIT ?",
                [$userID, $historyCount],
                'ii'
            );

            if (empty($previousHashes)) {
                return ['allowed' => true, 'message' => ''];
            }

            // 🔐 Check the new password against each historical hash
            // password_verify() handles different algorithms/costs automatically
            // @see https://www.php.net/manual/en/function.password-verify.php
            foreach ($previousHashes as $entry) {
                if (password_verify($newPassword, $entry['passwordHash'])) {
                    return [
                        'allowed' => false,
                        'message' => 'You cannot reuse one of your last ' . $historyCount . ' passwords. Please choose a different password.'
                    ];
                }
            }

            return ['allowed' => true, 'message' => ''];

        } catch (Exception $e) {
            // 📝 Log error but don't block the password change
            if (class_exists('ErrorLogger')) {
                ErrorLogger::logError('Exception', 'Password history check failed: ' . $e->getMessage(), $e->getFile(), $e->getLine());
            }
            return ['allowed' => true, 'message' => ''];
        }
    }

    /**
     * 💾 Record Password in History
     *
     * Stores the current password hash in tblPasswordHistory before it is
     * replaced. Also cleans up old entries beyond the configured limit.
     *
     * @param int    $userID       The user's ID
     * @param string $passwordHash The password hash being replaced (NOT the new one)
     * @param string $changedBy    Who initiated: 'user', 'admin', 'system'
     * @param string $changedVia   How: 'change', 'reset', 'admin_reset', 'mass_reset'
     * @return void
     */
    public static function recordPasswordHistory(
        int $userID,
        string $passwordHash,
        string $changedBy = 'user',
        string $changedVia = 'change'
    ): void {
        try {
            // 💾 Insert the current (soon-to-be-old) password hash
            Database::query(
                "INSERT INTO tblPasswordHistory (userID, passwordHash, changedBy, changedVia, ipAddress, userAgent)
                 VALUES (?, ?, ?, ?, ?, ?)",
                [$userID, $passwordHash, $changedBy, $changedVia, getClientIP(), getUserAgent()],
                'isssss'
            );

            // 🧹 Clean up old entries beyond the configured limit
            $historyCount = (int) getSetting('security.password.history_count', 5);
            if ($historyCount > 0) {
                // Keep only the most recent N entries
                Database::query(
                    "DELETE FROM tblPasswordHistory
                     WHERE userID = ? AND historyID NOT IN (
                         SELECT historyID FROM (
                             SELECT historyID FROM tblPasswordHistory
                             WHERE userID = ?
                             ORDER BY createdAt DESC
                             LIMIT ?
                         ) AS recent
                     )",
                    [$userID, $userID, $historyCount],
                    'iii'
                );
            }
        } catch (Exception $e) {
            // 📝 Log but don't fail — history is a security enhancement, not critical path
            if (class_exists('ErrorLogger')) {
                ErrorLogger::logError('Exception', 'Failed to record password history: ' . $e->getMessage(), $e->getFile(), $e->getLine());
            }
        }
    }

    /**
     * 📧 Send Password Changed Notification Email
     *
     * Sends a security alert email to the user after their password is
     * changed or reset, including the method, IP, and device info.
     *
     * @param int    $userID       The user's ID
     * @param string $email        The user's email address
     * @param string $displayName  The user's display name
     * @param string $changeMethod How the password was changed (e.g. 'Settings page', 'Password reset link')
     * @return void
     *
     * @see web/private_html/email/EmailService.php — sendTemplateEmail()
     */
    public static function sendPasswordChangedNotification(
        int $userID,
        string $email,
        string $displayName,
        string $changeMethod
    ): void {
        // 🔍 Check if notifications are enabled
        $notifyOnChange = getSetting('security.password.notify_on_change', 'true');
        $notifyOnReset  = getSetting('security.password.notify_on_reset', 'true');

        // 📧 Determine if we should send based on the method
        $shouldNotify = ($changeMethod === 'Password reset link')
            ? ($notifyOnReset === 'true' || $notifyOnReset === '1')
            : ($notifyOnChange === 'true' || $notifyOnChange === '1');

        if (!$shouldNotify) {
            return;
        }

        try {
            $baseURL = getSetting('url.base', 'https://SIGNula.id');

            $variables = [
                'displayName'  => $displayName ?: 'User',
                'changedAt'    => date('j M Y, g:i A T'),
                'changeMethod' => $changeMethod,
                'ipAddress'    => getClientIP(),
                'userAgent'    => getUserAgent(),
                'resetUrl'     => $baseURL . '/forgot-password',
            ];

            if (class_exists('EmailService')) {
                EmailService::sendTemplateEmail($email, 'password_changed_notification', $variables);
            }
        } catch (Exception $e) {
            // 📝 Log but don't fail — notification is informational
            if (class_exists('ErrorLogger')) {
                ErrorLogger::logError('Exception', 'Failed to send password changed notification: ' . $e->getMessage(), $e->getFile(), $e->getLine());
            }
        }
    }
}

// ✅ Auth class loaded successfully
