<?php
/**
 * SIGNula - Universal Single Sign-On Authentication System
 *
 * Copyright (c) 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
 *
 * This software is proprietary and confidential. Unauthorized copying,
 * distribution, or use is strictly prohibited.
 *
 * @package SIGNula
 * @version 2.3.0-beta
 */

/**
 * ============================================================================
 * 💳 SIGNula - PayPal Payment Provider
 * ============================================================================
 *
 * Purpose: PayPal REST API v2 integration for payment processing, subscriptions,
 *          webhooks, and refunds. Uses raw cURL (no Composer/SDK dependency).
 * PHP Version: 8.3+
 *
 * Features:
 * - OAuth 2.0 access token management with caching and expiry
 * - Order creation (one-time payments) via PayPal Checkout
 * - Order capture (complete payments after buyer approval)
 * - Subscription/billing plan creation and management
 * - Webhook signature verification for secure event handling
 * - Refund processing (full and partial)
 * - Sandbox and live mode support (configurable via database settings)
 * - Idempotency key support for safe retries
 * - Comprehensive error handling and activity logging
 *
 * @see https://developer.paypal.com/docs/api/overview/                     (API Overview)
 * @see https://developer.paypal.com/docs/api/reference/get-an-access-token/ (Authentication)
 * @see https://developer.paypal.com/docs/api/orders/v2/                    (Orders API v2)
 * @see https://developer.paypal.com/docs/api/subscriptions/v1/             (Subscriptions API)
 * @see https://developer.paypal.com/docs/api/payments/v2/                  (Payments/Refunds)
 * @see https://developer.paypal.com/docs/api/webhooks/v1/                  (Webhooks)
 *
 * v2.4.0 Changes:
 * - Added optional $credentials parameter to apiRequest() and getAccessToken()
 * - Added getPartnerAccessToken() for partner API key flow (Level 2, Option 2a)
 * - Per-client-ID token caching to support multiple partners in one request lifecycle
 * - Backward compatible — all existing calls continue to use global SIGNula keys
 *
 * @package    SIGNula
 * @subpackage Payments
 * @version    1.1.0
 * @since      2.3.0-beta
 *
 * Copyright (c) 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
 * ============================================================================
 */

// 🚫 Prevent direct access — all SIGNula files must be loaded via the bootstrap
// @see https://www.php.net/manual/en/function.defined.php
if (!defined('SIGNULA_INIT')) {
    http_response_code(403);
    die('Direct access not permitted');
}

// 📦 Load the PaymentManager class (core payment recording, subscriptions, discounts)
// This file resides in the same directory as PayPalProvider
$paymentManagerPath = __DIR__ . DIRECTORY_SEPARATOR . 'PaymentManager.php';
if (file_exists($paymentManagerPath)) {
    require_once $paymentManagerPath;
} else {
    // ⚠️ PaymentManager is essential for recording payments and managing subscriptions
    app_log('[SIGNula] PayPalProvider: PaymentManager.php not found at ' . $paymentManagerPath);
    throw new RuntimeException('PaymentManager.php is required but was not found');
}

// 🛡️ Load the BillingMode TEST-MODE guard (G-002 Stage S1 — see BillingMode.php
// for the full rationale). Every money-moving method below calls
// BillingMode::assertTestMode('paypal') before making any PayPal API request.
$billingModePath = __DIR__ . DIRECTORY_SEPARATOR . 'BillingMode.php';
if (file_exists($billingModePath)) {
    require_once $billingModePath;
} else {
    // ⚠️ The guard is a hard safety requirement — refuse to load without it
    app_log('[SIGNula] PayPalProvider: BillingMode.php not found at ' . $billingModePath);
    throw new RuntimeException('BillingMode.php is required but was not found');
}

/**
 * 💳 PayPalProvider
 *
 * Static utility class providing all PayPal REST API v2 interactions for SIGNula.
 * All methods are public static following the project-wide convention (no instances).
 *
 * Configuration is read from the tblSettings database table via getSetting():
 *   - payment.paypal.enabled       (0 or 1)
 *   - payment.paypal.client_id     (isSensitive=1, encrypted in DB)
 *   - payment.paypal.client_secret (isSensitive=1, encrypted in DB)
 *   - payment.paypal.mode          ('sandbox' or 'live')
 *   - payment.paypal.webhook_id    (isSensitive=1, encrypted in DB)
 *
 * @see https://developer.paypal.com/docs/api/overview/
 */
class PayPalProvider
{
    /**
     * How long a subscription nobody has approved still stops another payment,
     * when PayPal will not cancel it. PayPal does not document how long the
     * approval page stays usable: confirm in the sandbox (step 12).
     */
    public const APPROVAL_OPEN_SECONDS = 10800;

    /** The messages handleWebhookEvent() acts on, so the webhook must send them */
    public const WEBHOOK_EVENTS = [
        'PAYMENT.CAPTURE.COMPLETED', 'PAYMENT.CAPTURE.DENIED', 'PAYMENT.CAPTURE.REFUNDED', 'PAYMENT.SALE.COMPLETED',
        'PAYMENT.SALE.REFUNDED', 'BILLING.SUBSCRIPTION.ACTIVATED', 'BILLING.SUBSCRIPTION.PAYMENT.FAILED',
        'BILLING.SUBSCRIPTION.SUSPENDED', 'BILLING.SUBSCRIPTION.CANCELLED', 'BILLING.SUBSCRIPTION.EXPIRED',
    ];

    // ========================================================================
    // 🔧 STATIC PROPERTIES (Token Cache)
    // ========================================================================

    /**
     * @var string|null Cached OAuth 2.0 access token
     * Avoids repeated token requests within the same PHP execution lifecycle.
     * @see https://developer.paypal.com/docs/api/reference/get-an-access-token/
     */
    private static ?string $cachedAccessToken = null;

    /**
     * @var int Timestamp (Unix) when the cached access token expires.
     * Token is considered expired if current time >= this value.
     * PayPal tokens typically last ~32,400 seconds (9 hours).
     */
    private static int $tokenExpiresAt = 0;


    // ========================================================================
    // 🔧 CONSTANTS
    // ========================================================================

    /** @var string PayPal Sandbox API base URL */
    const SANDBOX_BASE_URL = 'https://api-m.sandbox.paypal.com';

    /** @var string PayPal Live (Production) API base URL */
    const LIVE_BASE_URL = 'https://api-m.paypal.com';

    /** @var string Brand name displayed to buyers during PayPal checkout */
    const BRAND_NAME = 'SIGNula';

    /** @var int cURL connection timeout in seconds */
    const CURL_CONNECT_TIMEOUT = 10;

    /** @var int cURL request timeout in seconds */
    const CURL_TIMEOUT = 30;

    /** @var int How long after a capture was asked for before an order that shows none is given up */
    const CAPTURE_SETTLE_SECONDS = 900;

    /** @var int Safety margin (in seconds) subtracted from token expiry to avoid edge-case failures */
    const TOKEN_EXPIRY_BUFFER = 60;

    // ========================================================================
    // 🔒 PRIVATE HELPERS
    // ========================================================================

    /**
     * 🌐 Get PayPal API Base URL
     *
     * Determines the correct PayPal API endpoint based on the configured mode
     * (sandbox or live) stored in the database setting 'payment.paypal.mode'.
     *
     * @return string The base URL for PayPal API requests
     *
     * @see https://developer.paypal.com/docs/api/overview/#make-api-calls
     *
     * @example
     * ```php
     * // Returns 'https://api-m.sandbox.paypal.com' in sandbox mode
     * // Returns 'https://api-m.paypal.com' in live/production mode
     * $baseURL = self::getBaseURL();
     * ```
     */
    private static function getBaseURL(): string
    {
        // 🔍 Retrieve the PayPal mode from database settings
        // Valid values: 'sandbox' (for testing) or 'live' (for production)
        $mode = getSetting('payment.paypal.mode', 'sandbox');

        // 🔀 Return the appropriate base URL based on mode
        if ($mode === 'live') {
            return self::LIVE_BASE_URL;
        }

        // 🛡️ Default to sandbox for safety — prevents accidental production charges
        return self::SANDBOX_BASE_URL;
    }

    /**
     * 🔑 Get PayPal OAuth 2.0 Access Token
     *
     * Authenticates with the PayPal API using client credentials (OAuth 2.0).
     * Implements token caching to avoid unnecessary API calls within the same
     * PHP execution context. Tokens are cached with an expiry buffer to prevent
     * edge-case failures from clock skew or network latency.
     *
     * PayPal access tokens typically expire after ~32,400 seconds (9 hours),
     * but we subtract TOKEN_EXPIRY_BUFFER seconds as a safety margin.
     *
     * @return string Valid access token for PayPal API requests
     * @throws RuntimeException If authentication fails or credentials are missing
     *
     * @see https://developer.paypal.com/docs/api/reference/get-an-access-token/
     * @see https://developer.paypal.com/docs/api/overview/#authentication
     *
     * @example
     * ```php
     * $token = self::getAccessToken();
     * // Use in Authorization header: "Bearer {$token}"
     * ```
     */
    private static function getAccessToken(?array $credentials = null): string
    {
        // 🏢 If partner credentials are provided, use a separate token flow
        // Partner tokens are NOT cached in the global static properties to avoid cross-contamination
        if ($credentials !== null && !empty($credentials['client_id']) && !empty($credentials['client_secret'])) {
            return self::getPartnerAccessToken($credentials);
        }

        // ⏱️ Check if we have a cached token that hasn't expired
        // We use a buffer to avoid using a token that's about to expire
        if (self::$cachedAccessToken !== null && time() < self::$tokenExpiresAt) {
            return self::$cachedAccessToken;
        }

        // 🔐 PayPal API credentials. getSetting() returns them decrypted.
        $clientID = (string) getSetting('payment.paypal.client_id', '');
        $clientSecret = (string) getSetting('payment.paypal.client_secret', '');

        // ✅ Validate that credentials are present
        if (empty($clientID) || empty($clientSecret)) {
            throw new RuntimeException(
                'PayPal API credentials not configured. '
                . 'Ensure payment.paypal.client_id and payment.paypal.client_secret are set in tblSettings.'
            );
        }

        // 🌐 Build the token endpoint URL
        $url = self::getBaseURL() . '/v1/oauth2/token';

        // 🔧 Initialise cURL for the OAuth token request
        // @see https://www.php.net/manual/en/function.curl-init.php
        $ch = curl_init();

        // 📋 Configure cURL options for PayPal OAuth
        // PayPal uses HTTP Basic Auth with base64-encoded client_id:client_secret
        // @see https://developer.paypal.com/docs/api/reference/get-an-access-token/
        curl_setopt_array($ch, [
            CURLOPT_URL            => $url,
            CURLOPT_RETURNTRANSFER => true,                              // 📥 Return response as string
            CURLOPT_POST           => true,                              // 📤 Use POST method
            CURLOPT_POSTFIELDS     => 'grant_type=client_credentials',   // 🔑 OAuth 2.0 client credentials grant
            CURLOPT_HTTPHEADER     => [
                'Accept: application/json',                              // 📄 Request JSON response
                'Accept-Language: en_US',                                // 🌍 Language preference
                'Content-Type: application/x-www-form-urlencoded',       // 📝 Form-encoded body
            ],
            CURLOPT_USERPWD        => $clientID . ':' . $clientSecret,   // 🔐 Basic Auth credentials
            CURLOPT_SSL_VERIFYPEER => true,                              // 🔒 Verify SSL certificate (CRITICAL for security)
            CURLOPT_SSL_VERIFYHOST => 2,                                 // 🔒 Verify SSL hostname matches certificate
            CURLOPT_CONNECTTIMEOUT => self::CURL_CONNECT_TIMEOUT,        // ⏱️ Connection timeout
            CURLOPT_TIMEOUT        => self::CURL_TIMEOUT,                // ⏱️ Total request timeout
        ]);

        // 🚀 Execute the request
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        $curlErrno = curl_errno($ch);
        curl_close($ch);

        // ❌ Handle cURL-level errors (network failures, DNS resolution, timeouts, etc.)
        if ($curlErrno !== 0) {
            // 📝 Log the error for debugging
            ActivityLogger::log(
                null,
                'paypal_auth_error',
                'payment',
                'error',
                'PayPal OAuth token request failed (cURL error): ' . $curlError,
                [
                    'curlErrno'  => $curlErrno,
                    'curlError'  => $curlError,
                    'endpoint'   => '/v1/oauth2/token',
                ]
            );

            throw new RuntimeException('PayPal API connection failed: ' . $curlError);
        }

        // 📦 Decode the JSON response
        $data = json_decode($response, true);

        // ❌ Handle HTTP-level errors (authentication failures, rate limiting, etc.)
        if ($httpCode !== 200 || !isset($data['access_token'])) {
            // 📝 Log the error for debugging (do NOT log credentials)
            $errorMessage = $data['error_description'] ?? $data['error'] ?? 'Unknown error';

            ActivityLogger::log(
                null,
                'paypal_auth_error',
                'payment',
                'error',
                'PayPal OAuth token request failed (HTTP ' . $httpCode . '): ' . $errorMessage,
                [
                    'httpCode'     => $httpCode,
                    'error'        => $data['error'] ?? 'unknown',
                    'errorMessage' => $errorMessage,
                    'endpoint'     => '/v1/oauth2/token',
                ]
            );

            // The status says whether PayPal refused the sign-in or was just unwell
            throw new RuntimeException('PayPal authentication failed: ' . $errorMessage, (int) $httpCode);
        }

        // ✅ Cache the access token with a safety buffer before expiry
        // PayPal returns 'expires_in' as seconds from now (typically 32400 = 9 hours)
        self::$cachedAccessToken = $data['access_token'];
        self::$tokenExpiresAt = time() + (int)($data['expires_in'] ?? 3600) - self::TOKEN_EXPIRY_BUFFER;

        return self::$cachedAccessToken;
    }

    /**
     * 🏢 Get PayPal OAuth 2.0 Access Token for Partner Credentials
     *
     * Separate token flow for partner-provided API keys (Level 2, Option 2a).
     * Partner tokens are NOT cached in the global static properties to avoid
     * cross-contamination between SIGNula's own tokens and partner tokens.
     *
     * Uses a per-client-ID cache keyed by the client_id to support multiple
     * partners making requests in the same PHP lifecycle.
     *
     * @param array $credentials Partner credentials: ['client_id' => '...', 'client_secret' => '...']
     * @return string Valid access token for the partner's PayPal account
     * @throws RuntimeException If authentication fails
     *
     * @since 2.4.0-beta
     * @see https://developer.paypal.com/docs/api/reference/get-an-access-token/
     */
    private static array $partnerTokenCache = [];

    private static function getPartnerAccessToken(array $credentials): string
    {
        $clientID = $credentials['client_id'];
        $clientSecret = $credentials['client_secret'];

        // ⏱️ Check per-partner token cache
        $cacheKey = md5($clientID);
        if (isset(self::$partnerTokenCache[$cacheKey]) && time() < self::$partnerTokenCache[$cacheKey]['expiresAt']) {
            return self::$partnerTokenCache[$cacheKey]['token'];
        }

        // 🌐 Build the token endpoint URL
        $url = self::getBaseURL() . '/v1/oauth2/token';

        // 🔧 Initialise cURL for the OAuth token request
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL            => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => 'grant_type=client_credentials',
            CURLOPT_HTTPHEADER     => [
                'Accept: application/json',
                'Accept-Language: en_US',
                'Content-Type: application/x-www-form-urlencoded',
            ],
            CURLOPT_USERPWD        => $clientID . ':' . $clientSecret,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => self::CURL_CONNECT_TIMEOUT,
            CURLOPT_TIMEOUT        => self::CURL_TIMEOUT,
        ]);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        $curlErrno = curl_errno($ch);
        curl_close($ch);

        if ($curlErrno !== 0) {
            throw new RuntimeException('PayPal partner API connection failed: ' . $curlError);
        }

        $data = json_decode($response, true);

        if ($httpCode !== 200 || !isset($data['access_token'])) {
            $errorMessage = $data['error_description'] ?? $data['error'] ?? 'Unknown error';
            throw new RuntimeException('PayPal partner authentication failed: ' . $errorMessage);
        }

        // ✅ Cache the partner token
        self::$partnerTokenCache[$cacheKey] = [
            'token'     => $data['access_token'],
            'expiresAt' => time() + (int)($data['expires_in'] ?? 3600) - self::TOKEN_EXPIRY_BUFFER,
        ];

        return $data['access_token'];
    }

    /**
     * 🌐 Make an Authenticated PayPal API Request
     *
     * Generic method for all PayPal REST API calls. Handles authentication,
     * request building, JSON serialisation, error handling, and logging.
     *
     * Supports all HTTP methods (GET, POST, PATCH, DELETE) with optional
     * request body and idempotency key for safe retries.
     *
     * @param string      $method         HTTP method (GET, POST, PATCH, DELETE)
     * @param string      $endpoint       API endpoint path (e.g., '/v2/checkout/orders')
     * @param array|null  $data           Request body data (will be JSON-encoded for POST/PATCH)
     * @param string|null $idempotencyKey Optional PayPal-Request-Id for idempotent requests
     * @return array Decoded JSON response, or error array with 'error' key
     *
     * @see https://developer.paypal.com/docs/api/reference/api-requests/
     * @see https://developer.paypal.com/docs/api/reference/api-responses/
     *
     * @example
     * ```php
     * // GET request
     * $order = self::apiRequest('GET', '/v2/checkout/orders/' . $orderID);
     *
     * // POST request with body and idempotency key
     * $result = self::apiRequest('POST', '/v2/checkout/orders', $orderData, 'unique-key-123');
     * ```
     */
    private static function apiRequest(
        string $method,
        string $endpoint,
        ?array $data = null,
        ?string $idempotencyKey = null,
        ?array $credentials = null,
        ?string $body = null
    ): array {
        try {
            // 🔑 Obtain a valid access token (uses cache if available)
            // If partner credentials are provided (Level 2, Option 2a), use partner token flow
            $accessToken = self::getAccessToken($credentials);
        } catch (RuntimeException $e) {
            // ❌ Authentication failure — return error array rather than throwing
            return [
                'error'        => true,
                'message'      => 'Authentication failed: ' . $e->getMessage(),
                'signInStatus' => $e->getCode(),
            ];
        }

        // 🌐 Build the full URL: base URL + endpoint path
        $url = self::getBaseURL() . $endpoint;

        // 📋 Build request headers
        // @see https://developer.paypal.com/docs/api/reference/api-requests/#http-request-headers
        $headers = [
            'Authorization: Bearer ' . $accessToken,    // 🔐 OAuth 2.0 Bearer token
            'Content-Type: application/json',            // 📄 JSON request body
            'Accept: application/json',                  // 📄 JSON response expected
            'Prefer: return=representation',             // 📦 Return full resource in response
        ];

        // 🔄 Add idempotency key if provided — ensures safe retries for POST requests
        // @see https://developer.paypal.com/docs/api/reference/api-requests/#paypal-request-id
        if ($idempotencyKey !== null) {
            $headers[] = 'PayPal-Request-Id: ' . $idempotencyKey;
        }

        // 🔧 Initialise cURL handle
        $ch = curl_init();

        // 📋 Configure base cURL options
        curl_setopt_array($ch, [
            CURLOPT_URL            => $url,
            CURLOPT_RETURNTRANSFER => true,                          // 📥 Return response as string
            CURLOPT_HTTPHEADER     => $headers,                      // 📋 Request headers
            CURLOPT_SSL_VERIFYPEER => true,                          // 🔒 Verify SSL certificate
            CURLOPT_SSL_VERIFYHOST => 2,                             // 🔒 Verify SSL hostname
            CURLOPT_CONNECTTIMEOUT => self::CURL_CONNECT_TIMEOUT,    // ⏱️ Connection timeout
            CURLOPT_TIMEOUT        => self::CURL_TIMEOUT,            // ⏱️ Total request timeout
        ]);

        // 🔀 Configure HTTP method and body
        // PayPal uses JSON for request bodies (unlike Stripe which uses form-encoded)
        $upperMethod = strtoupper($method);
        switch ($upperMethod) {
            case 'GET':
                curl_setopt($ch, CURLOPT_HTTPGET, true);
                break;

            case 'POST':
                curl_setopt($ch, CURLOPT_POST, true);
                if ($body !== null || $data !== null) {
                    curl_setopt($ch, CURLOPT_POSTFIELDS, $body ?? json_encode($data));
                }
                break;

            case 'PATCH':
                curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'PATCH');
                if ($data !== null) {
                    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
                }
                break;

            case 'DELETE':
                curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'DELETE');
                break;

            default:
                // ⚠️ Unsupported HTTP method
                curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $upperMethod);
                if ($data !== null) {
                    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
                }
                break;
        }

        // 🚀 Execute the request
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        $curlErrno = curl_errno($ch);
        curl_close($ch);

        // ❌ Handle cURL-level errors (network failures, DNS, timeouts)
        if ($curlErrno !== 0) {
            ActivityLogger::log(
                null,
                'paypal_api_error',
                'payment',
                'error',
                'PayPal API request failed (cURL error): ' . $curlError,
                [
                    'method'     => $upperMethod,
                    'endpoint'   => $endpoint,
                    'curlErrno'  => $curlErrno,
                    'curlError'  => $curlError,
                ]
            );

            return [
                'error'   => true,
                'message' => 'PayPal API connection error: ' . $curlError,
            ];
        }

        // 📦 Decode the JSON response body
        // Some endpoints (like capture with 204 No Content) may return empty body
        $decoded = !empty($response) ? json_decode($response, true) : [];

        // ❌ Handle HTTP error responses (4xx, 5xx)
        // @see https://developer.paypal.com/docs/api/reference/api-responses/#http-status-codes
        if ($httpCode >= 400) {
            // 📝 Extract PayPal error details from response
            $errorName = $decoded['name'] ?? 'UNKNOWN_ERROR';
            $errorMessage = $decoded['message'] ?? 'Unknown PayPal API error';
            $errorDetails = $decoded['details'] ?? [];

            // 📝 Log the error for debugging and auditing
            ActivityLogger::log(
                null,
                'paypal_api_error',
                'payment',
                'error',
                'PayPal API error (HTTP ' . $httpCode . '): ' . $errorName . ' - ' . $errorMessage,
                [
                    'method'       => $upperMethod,
                    'endpoint'     => $endpoint,
                    'httpCode'     => $httpCode,
                    'errorName'    => $errorName,
                    'errorMessage' => $errorMessage,
                    'errorDetails' => $errorDetails,
                ]
            );

            return [
                'error'        => true,
                'httpCode'     => $httpCode,
                'errorName'    => $errorName,
                'message'      => $errorMessage,
                'errorDetails' => $errorDetails,
            ];
        }

        // ✅ Successful response — return decoded JSON
        return $decoded ?? [];
    }

    // ========================================================================
    // ✅ PUBLIC METHODS
    // ========================================================================

    /** What PayPal holds about one webhook. 'error' is set when it could not be read */
    public static function readWebhook(string $id): array
    {
        return self::apiRequest('GET', '/v1/notifications/webhooks/' . rawurlencode($id));
    }

    /**
     * 🔍 Check if PayPal is Enabled
     *
     * Verifies that PayPal payment processing is enabled and properly configured
     * by checking the database setting and ensuring API credentials are present.
     *
     * @return bool True if PayPal is enabled and client_id is configured
     *
     * @example
     * ```php
     * if (PayPalProvider::isEnabled()) {
     *     // Show PayPal payment button
     * }
     * ```
     */
    public static function isEnabled(): bool
    {
        // 🔍 Check the enabled flag in tblSettings
        $enabled = getSetting('payment.paypal.enabled', '0');

        // 🔍 Also verify that the client_id is actually configured (non-empty)
        // This prevents showing PayPal as an option when credentials haven't been set up
        $clientID = getSetting('payment.paypal.client_id', '');

        return ($enabled === '1' || $enabled === 1 || $enabled === true) && !empty($clientID);
    }

    /**
     * 🛒 Create a PayPal Order (One-Time Payment)
     *
     * Creates a PayPal checkout order for a one-time payment. The buyer will
     * be redirected to PayPal to approve the payment, then returned to the
     * return_url where you capture the order with captureOrder().
     *
     * Flow: createOrder() -> buyer approves on PayPal -> captureOrder()
     *
     * @param float  $amount      Payment amount (will be formatted to 2 decimal places)
     * @param string $currency    ISO 4217 currency code (e.g., 'GBP', 'USD', 'EUR')
     * @param string $description Brief description of the purchase shown to buyer
     * @param array  $options     Optional parameters:
     *                            - 'return_url'  (string) URL to redirect after approval
     *                            - 'cancel_url'  (string) URL to redirect if buyer cancels
     *                            - 'custom_id'   (string) Your internal reference (e.g., invoiceNumber)
     *                            - 'userID'      (int)    User ID for payment recording
     *                            - 'metadata'    (array)  Additional metadata to store
     * @return array Result array with keys:
     *               - success (bool)
     *               - orderID (string) PayPal order ID
     *               - approvalURL (string) URL to redirect buyer to
     *               - paymentID (int) Internal payment record ID
     *               OR error keys on failure
     *
     * @see https://developer.paypal.com/docs/api/orders/v2/#orders_create
     * @see https://developer.paypal.com/docs/checkout/standard/integrate/
     *
     * @example
     * ```php
     * $result = PayPalProvider::createOrder(29.99, 'GBP', 'SIGNula Pro Monthly', [
     *     'return_url' => 'https://signula.id/payments/complete',
     *     'cancel_url' => 'https://signula.id/payments/cancel',
     *     'custom_id'  => 'SIG-20260213-00001',
     *     'userID'     => 42,
     * ]);
     *
     * if ($result['success']) {
     *     // Redirect buyer to $result['approvalURL']
     *     header('Location: ' . $result['approvalURL']);
     * }
     * ```
     */
    public static function createOrder(
        float $amount,
        string $currency,
        string $description,
        array $options = []
    ): array {
        try {
            // 🛡️ TEST-MODE GUARD (G-002 §0/§9.1) — checked FIRST, before any other
            // logic or PayPal API call. If billing.test_mode_guard is ON and
            // payment.paypal.mode is 'live', this throws BillingModeException,
            // which the catch(\Exception) block below converts into the usual
            // ['success' => false, 'message' => …] response — no HTTP call is
            // ever reached. @see BillingMode::assertTestMode()
            BillingMode::assertTestMode('paypal');

            // 🔍 Verify PayPal is enabled before attempting API call
            if (!self::isEnabled()) {
                return [
                    'success' => false,
                    'message' => 'PayPal is not enabled or not configured',
                ];
            }

            // 💰 Format amount to 2 decimal places as required by PayPal API
            // @see https://developer.paypal.com/docs/api/orders/v2/#definition-money
            $formattedAmount = number_format($amount, 2, '.', '');

            // 📋 Build the order request body
            // @see https://developer.paypal.com/docs/api/orders/v2/#orders_create
            $orderData = [
                // 🎯 CAPTURE intent means payment is captured immediately after buyer approval
                // Use AUTHORIZE if you want to capture later (e.g., after shipping)
                'intent' => 'CAPTURE',

                // 🛒 Purchase units — each unit represents a payable item/group
                'purchase_units' => [
                    [
                        // 💰 Amount details
                        'amount' => [
                            'currency_code' => strtoupper($currency),
                            'value'         => $formattedAmount,
                        ],

                        // 📝 Description visible to the buyer on PayPal
                        'description' => mb_substr($description, 0, 127),  // PayPal limit: 127 chars
                    ],
                ],

                // 🔗 Payment source with redirect URLs and display preferences
                'payment_source' => [
                    'paypal' => [
                        'experience_context' => [
                            // 🏷️ Brand name displayed on PayPal checkout page
                            'brand_name'          => self::BRAND_NAME,

                            // 🌐 Locale for the PayPal checkout experience
                            'locale'              => 'en-GB',

                            // 🎯 PAY_NOW shows "Pay Now" button instead of "Continue"
                            'user_action'         => 'PAY_NOW',

                            // 📤 NO_SHIPPING hides shipping address collection
                            // (SIGNula is a digital service — no physical shipping)
                            'shipping_preference' => 'NO_SHIPPING',

                            // 🔗 URL to return the buyer after they approve the payment
                            'return_url'          => $options['return_url'] ?? getSetting('payment.paypal.return_url', 'https://signula.id/payments/complete'),

                            // 🔗 URL to return the buyer if they cancel
                            'cancel_url'          => $options['cancel_url'] ?? getSetting('payment.paypal.cancel_url', 'https://signula.id/payments/cancel'),
                        ],
                    ],
                ],
            ];

            // 🏷️ Add custom_id if provided (your internal reference, returned in webhooks)
            if (!empty($options['custom_id'])) {
                $orderData['purchase_units'][0]['custom_id'] = $options['custom_id'];
            }

            // 🔄 Generate an idempotency key to prevent duplicate orders on retry
            // @see https://developer.paypal.com/docs/api/reference/api-requests/#paypal-request-id
            $idempotencyKey = 'order_' . ($options['custom_id'] ?? uniqid('sig_', true));

            // 🚀 Send the create order request to PayPal
            $response = self::apiRequest('POST', '/v2/checkout/orders', $orderData, $idempotencyKey);

            // ❌ Handle API-level errors
            if (isset($response['error']) && $response['error'] === true) {
                return [
                    'success' => false,
                    'message' => $response['message'] ?? 'Failed to create PayPal order',
                ];
            }

            // 🔍 Extract the approval URL from the response links
            // PayPal returns a 'links' array with HATEOAS links; the buyer's one is named
            // 'approve', or 'payer-action' when payment_source was sent
            // @see https://developer.paypal.com/docs/api/reference/api-responses/#hateoas-links
            $approvalURL = null;
            if (isset($response['links']) && is_array($response['links'])) {
                foreach ($response['links'] as $link) {
                    if (in_array($link['rel'] ?? '', ['approve', 'payer-action'], true)) {
                        $approvalURL = $link['href'];
                        break;
                    }
                }
            }

            // ❌ If no approval URL found, something went wrong
            if (empty($approvalURL)) {
                ActivityLogger::log(
                    $options['userID'] ?? null,
                    'paypal_order_error',
                    'payment',
                    'error',
                    'PayPal order created but no approval URL found',
                    [
                        'orderID'  => $response['id'] ?? 'unknown',
                        'response' => $response,
                    ]
                );

                return [
                    'success' => false,
                    'message' => 'PayPal order created but approval URL not found in response',
                ];
            }

            // 💾 Record the pending payment in our database via PaymentManager
            $paymentRecord = PaymentManager::recordPayment(
                (int)($options['userID'] ?? 0),
                $amount,
                'paypal',
                'paypal',
                [
                    'transactionID'  => $response['id'] ?? null,
                    'description'    => $description,
                    'currency'       => $currency,
                    'subscriptionID' => $options['subscriptionID'] ?? null,
                    'discountCode'   => $options['discountCode'] ?? null,
                    'discountAmount' => $options['discountAmount'] ?? 0,
                    'metadata'       => array_merge(
                        $options['metadata'] ?? [],
                        [
                            'paypal_order_id' => $response['id'] ?? null,
                            'paypal_status'   => $response['status'] ?? 'CREATED',
                        ]
                    ),
                ]
            );

            // 📝 Log the successful order creation
            // Without a record the money could not be matched to anyone, so the
            // buyer is not sent on to pay
            if (!($paymentRecord['success'] ?? false)) {
                return [
                    'success' => false,
                    'message' => 'The order could not be recorded, so no payment has been taken',
                ];
            }

            ActivityLogger::log(
                $options['userID'] ?? null,
                'paypal_order_created',
                'payment',
                'info',
                'PayPal order created: ' . ($response['id'] ?? 'unknown') . ' for ' . $currency . ' ' . $formattedAmount,
                [
                    'orderID'     => $response['id'] ?? null,
                    'amount'      => $formattedAmount,
                    'currency'    => $currency,
                    'description' => $description,
                    'paymentID'   => $paymentRecord['paymentID'] ?? null,
                ]
            );

            // ✅ Return success with all relevant identifiers
            return [
                'success'     => true,
                'orderID'     => $response['id'],
                'approvalURL' => $approvalURL,
                'status'      => $response['status'] ?? 'CREATED',
                'paymentID'   => $paymentRecord['paymentID'] ?? null,
            ];

        } catch (\Exception $e) {
            // ❌ Catch-all error handling
            ActivityLogger::log(
                $options['userID'] ?? null,
                'paypal_order_error',
                'payment',
                'error',
                'Exception creating PayPal order: ' . $e->getMessage(),
                [
                    'amount'   => $amount,
                    'currency' => $currency,
                ]
            );

            return [
                'success' => false,
                'message' => 'An error occurred while creating the PayPal order',
            ];
        }
    }

    /**
     * 💰 Capture a PayPal Order (Complete Payment)
     *
     * Captures (finalises) a PayPal order after the buyer has approved it.
     * This is the second step in the payment flow: createOrder() -> approve -> captureOrder().
     *
     * After capturing, the funds are transferred from the buyer to your PayPal account.
     * The capture contains the transaction ID needed for refunds.
     *
     * @param string $orderID PayPal order ID (returned from createOrder())
     * @return array Result array with keys:
     *               - success (bool)
     *               - transactionID (string) PayPal capture/transaction ID
     *               - status (string) Capture status (COMPLETED, PENDING, etc.)
     *               - payerEmail (string) Buyer's PayPal email
     *               OR error keys on failure
     *
     * @see https://developer.paypal.com/docs/api/orders/v2/#orders_capture
     *
     * @example
     * ```php
     * // After buyer returns from PayPal approval
     * $result = PayPalProvider::captureOrder($_GET['token']); // PayPal passes order ID as 'token'
     *
     * if ($result['success']) {
     *     echo "Payment complete! Transaction: " . $result['transactionID'];
     * }
     * ```
     */
    public static function captureOrder(string $orderID): array
    {
        try {
            // 🛡️ TEST-MODE GUARD (G-002 §0/§9.1) — checked FIRST, before any other
            // logic or PayPal API call. If billing.test_mode_guard is ON and
            // payment.paypal.mode is 'live', this throws BillingModeException,
            // which the catch(\Exception) block below converts into the usual
            // ['success' => false, 'message' => …] response — no HTTP call is
            // ever reached. @see BillingMode::assertTestMode()
            BillingMode::assertTestMode('paypal');

            // 🔍 Validate the order ID
            if (empty($orderID)) {
                return [
                    'success' => false,
                    'message' => 'Order ID is required',
                ];
            }

            // 🚀 Send the capture request to PayPal
            // POST with empty body — PayPal captures the full authorized amount
            // @see https://developer.paypal.com/docs/api/orders/v2/#orders_capture
            $response = self::apiRequest('POST', '/v2/checkout/orders/' . urlencode($orderID) . '/capture');

            // ❌ Handle API-level errors
            if (isset($response['error']) && $response['error'] === true) {
                // 📝 Log the capture failure
                ActivityLogger::log(
                    null,
                    'paypal_capture_error',
                    'payment',
                    'error',
                    'PayPal order capture failed for order: ' . $orderID,
                    [
                        'orderID'  => $orderID,
                        'response' => $response,
                    ]
                );

                // Only PayPal refusing this order says no money moved. Anything
                // else (no answer, or captured already) means: go and look
                $issue = $response['errorDetails'][0]['issue'] ?? '';
                $refused = ($response['httpCode'] ?? 0) === 422 && $issue !== 'ORDER_ALREADY_CAPTURED';
                $found = null;
                if (!$refused) {
                    $order = self::getOrderDetails($orderID);
                    $found = self::settleOrder($orderID, $order);
                    // An expired order: PayPal has none to take money for
                    $refused = $found === null && self::noSuchOrder($response) && self::noSuchOrder($order);
                }

                return $found ?? [
                    'success' => false,
                    'notTaken' => $refused,
                    'subscriptionActive' => false,
                    'message' => $response['message'] ?? 'Failed to capture PayPal order',
                ];
            }

            return self::settleOrder($orderID, $response) ?? [
                'success' => false,
                'notTaken' => false,
                'subscriptionActive' => false,
                'message' => 'PayPal did not say whether the order was captured',
            ];

        } catch (\Exception $e) {
            // ❌ Catch-all error handling
            ActivityLogger::log(
                null,
                'paypal_capture_error',
                'payment',
                'error',
                'Exception capturing PayPal order: ' . $e->getMessage(),
                ['orderID' => $orderID]
            );

            return [
                'success' => false,
                'notTaken' => false,
                'subscriptionActive' => false,
                'message' => 'An error occurred while capturing the PayPal order',
            ];
        }
    }

    /**
     * Record what PayPal says about an order's capture.
     *
     * @param array $response A capture answer or the order's details
     * @return array|null Null when it holds no capture
     */
    private static function settleOrder(string $orderID, array $response): ?array
    {
        $capture = $response['purchase_units'][0]['payments']['captures'][0] ?? null;
        if (!is_array($capture) || empty($capture['status'])) {
            return null;
        }

        $transactionID = (string)($capture['id'] ?? '');
        $captureStatus = $capture['status'];
        $captureAmount = $capture['amount']['value'] ?? null;
        $captureCurrency = $capture['amount']['currency_code'] ?? null;
        $notTaken = in_array($captureStatus, ['DECLINED', 'FAILED'], true);
        $purchase = ['success' => false, 'subscriptionActive' => false];

        // The provider's message may have got here first, so the row can
        // already carry the capture ID
        $payment = Database::fetchOne(
            "SELECT paymentID FROM tblPayments WHERE transactionID IN (?, ?) ORDER BY paymentID DESC LIMIT 1",
            [$orderID, $transactionID],
            'ss'
        ) ?? Database::fetchOne( // the row carries an earlier, refused capture's ID
            "SELECT paymentID FROM tblPayments WHERE paymentProvider = 'paypal'
                AND JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.paypal_order_id')) = ? ORDER BY paymentID DESC LIMIT 1",
            [$orderID],
            's'
        );

        if ($payment && ($captureStatus === 'COMPLETED' || $captureStatus === 'PARTIALLY_REFUNDED')) {
            $purchase = PaymentManager::completePurchase(
                (int)$payment['paymentID'],
                $transactionID, // The capture ID (used for refunds later)
                $captureAmount,
                $captureCurrency
            );
            // Whatever part PayPal says it has given back
            foreach ($response['purchase_units'][0]['payments']['refunds'] ?? [] as $refund) {
                if (($refund['status'] ?? '') === 'COMPLETED' && !empty($refund['id']) && isset($refund['amount']['value'])) {
                    PaymentManager::recordProviderRefund((int)$payment['paymentID'], null,
                        (float)$refund['amount']['value'], (string)$refund['id'], 'Refunded via PayPal');
                }
            }
        } elseif ($payment && $captureStatus === 'REFUNDED') {
            // Taken and given back before it was recorded here: no plan is owed
            Database::query(
                "UPDATE tblPayments SET status = 'refunded', transactionID = ?, refundAmount = amount,
                        refundedAt = NOW(), refundReason = 'Refunded via PayPal'
                  WHERE paymentID = ? AND status IN ('pending', 'processing', 'failed')",
                [$transactionID, (int)$payment['paymentID']],
                'si'
            );
        } elseif ($payment && ($captureStatus === 'PENDING' || $notTaken)) {
            // Keep the capture ID: PayPal's later message about it is matched by it
            Database::query(
                "UPDATE tblPayments SET status = ?, transactionID = ? WHERE paymentID = ? AND (status IN ('pending', 'processing')
                    OR (status = 'failed' AND JSON_EXTRACT(metadata, '$.capture_asked') IS NOT NULL))",
                [$notTaken ? 'failed' : 'processing', $transactionID, (int)$payment['paymentID']],
                'ssi'
            );
        }

        ActivityLogger::log(
            null,
            'paypal_order_captured',
            'payment',
            $captureStatus === 'COMPLETED' ? 'info' : 'warning',
            'PayPal order captured: ' . $orderID . ' | Status: ' . $captureStatus
                . ' | Amount: ' . ($captureCurrency ?? '') . ' ' . ($captureAmount ?? '0.00'),
            [
                'orderID'       => $orderID,
                'transactionID' => $transactionID,
                'captureStatus' => $captureStatus,
                'amount'        => $captureAmount,
                'currency'      => $captureCurrency,
            ]
        );

        return [
            'success'       => ($captureStatus === 'COMPLETED'),
            'notTaken'      => $notTaken,
            'recorded'      => $purchase['success'],
            'subscriptionActive' => $purchase['subscriptionActive'],
            'orderID'       => $orderID,
            'transactionID' => $transactionID,
            'status'        => $captureStatus,
            'amount'        => $captureAmount,
            'currency'      => $captureCurrency,
        ];
    }

    /**
     * The buyer is back from PayPal: capture their order if it can be used, and
     * say what became of their money. Safe to call again for the same order.
     *
     * @return array outcome: done, ended (paid, and the plan is no longer active), paid_no_plan, refunded, pending, stopped (no
     *               money taken), declined (the same, and worth trying again) or
     *               unknown; message (why it stopped); cycle
     */
    public static function finishCheckout(int $userID, string $orderID): array
    {
        // Every open payment, this order's included until it is told apart below
        $open = PaymentManager::openPayPalIDs($userID);
        return self::oneAtATime($userID, static fn (): array => self::finishLockedCheckout($userID, $orderID, $open))
            ?? ['outcome' => 'unknown', 'message' => '', 'cycle' => ''];
    }

    /**
     * Ask PayPal what became of the buyer's earlier orders whose outcome is not
     * yet known, and record the answers. Asked before new money is taken.
     *
     * @return string|null What to tell the buyer when one had been taken: no new
     *                     money may then be asked for in this request
     */
    public static function settleEarlierOrders(int $userID): ?string
    {
        // Listed before waiting: another request may record one meanwhile
        $open = PaymentManager::openPayPalIDs($userID);
        self::oneAtATime($userID, static function () use ($userID): bool {
            self::settleOpenOrders($userID, 0);
            return true;
        });
        return PaymentManager::takenNotice($open);
    }

    /**
     * One at a time for each buyer, so a check still holds when the money is
     * captured. Null when another request did not finish in time.
     */
    private static function oneAtATime(int $userID, callable $work): mixed
    {
        $lock = 'signula_buy_' . $userID;
        if ((int)(Database::fetchOne('SELECT GET_LOCK(?, 30) AS got', [$lock], 's')['got'] ?? 0) !== 1) {
            return null;
        }
        try {
            return $work();
        } finally {
            Database::fetchOne('SELECT RELEASE_LOCK(?) AS done', [$lock], 's');
        }
    }

    /**
     * Settle the open orders (PaymentManager::OPEN_PAYPAL_SQL). One that PayPal
     * shows no capture for, long enough after it was asked, is given up: it is
     * never captured by this site again, so it no longer stops another purchase.
     * While PayPal cannot be read it stays open.
     */
    private static function settleOpenOrders(int $userID, int $exceptPaymentID): void
    {
        $rows = Database::fetchAll(
            'SELECT paymentID, status, metadata FROM tblPayments WHERE userID = ? AND paymentID <> ? AND '
                . PaymentManager::OPEN_PAYPAL_SQL,
            [$userID, $exceptPaymentID],
            'ii'
        );
        foreach ($rows as $row) {
            $paymentID = (int)$row['paymentID'];
            $metadata = json_decode((string)$row['metadata'], true) ?: [];
            $orderID = (string)($metadata['paypal_order_id'] ?? '');
            if ($orderID === '') {
                continue;
            }
            $order = self::getOrderDetails($orderID);
            $result = self::settleOrder($orderID, $order);
            if ($result !== null) {
                if ($result['notTaken']) {
                    self::nothingWasTaken($paymentID);
                }
            } elseif ($row['status'] !== 'processing' && !self::askedRecently($metadata) && self::nothingTaken($order)) {
                // 'failed' still accepts PayPal's message, should money turn up.
                // The status is checked again: a message may have just arrived
                Database::query(
                    "UPDATE tblPayments SET status = 'failed', metadata = JSON_SET(metadata, '$.abandoned', 1)
                      WHERE paymentID = ? AND status IN ('pending', 'failed')",
                    [$paymentID],
                    'i'
                );
                if (Database::getAffectedRows() > 0) {
                    PaymentManager::releasePurchaseDiscount($paymentID);
                }
            }
        }
    }

    /** PayPal refused this capture: give the code back and stop waiting for an outcome */
    private static function nothingWasTaken(int $paymentID): void
    {
        PaymentManager::releasePurchaseDiscount($paymentID);
        Database::query(
            "UPDATE tblPayments SET metadata = JSON_REMOVE(metadata, '$.capture_asked') WHERE paymentID = ?",
            [$paymentID],
            'i'
        );
    }

    /** A capture asked for moments ago may not show at PayPal yet */
    private static function askedRecently(array $metadata): bool
    {
        return (int)($metadata['capture_asked'] ?? 0) > time() - self::CAPTURE_SETTLE_SECONDS;
    }

    /** Whether PayPal's answer about an order with no capture says none was taken */
    private static function nothingTaken(array $order): bool
    {
        // The second case: PayPal no longer has the order, so it cannot be captured
        return in_array($order['status'] ?? '', ['CREATED', 'APPROVED', 'PAYER_ACTION_REQUIRED', 'VOIDED'], true)
            || self::noSuchOrder($order);
    }

    private static function noSuchOrder(array $answer): bool
    {
        return ($answer['httpCode'] ?? 0) === 404 && ($answer['errorName'] ?? '') === 'RESOURCE_NOT_FOUND';
    }

    /**
     * Record what became of a capture that is not on record here, found through
     * the order PayPal says it belongs to
     */
    private static function settleCapture(string $captureID): void
    {
        $capture = self::apiRequest('GET', '/v2/payments/captures/' . urlencode($captureID));
        $orderID = (string)($capture['supplementary_data']['related_ids']['order_id'] ?? '');
        if ($orderID !== '') {
            self::settleOrder($orderID, self::getOrderDetails($orderID));
        }
    }

    private static function finishLockedCheckout(int $userID, string $orderID, array $open): array
    {
        $find = static fn (): ?array => Database::fetchOne(
            "SELECT paymentID, status, subscriptionID, metadata FROM tblPayments
              WHERE userID = ? AND JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.paypal_order_id')) = ?",
            [$userID, $orderID],
            'is'
        );
        $payment = $find();
        if (!$payment) {
            return ['outcome' => 'unknown', 'message' => '', 'cycle' => ''];
        }
        $paymentID = (int)$payment['paymentID'];
        $metadata = json_decode((string)$payment['metadata'], true) ?: [];
        $answer = static function (string $outcome, string $message = '') use ($metadata): array {
            return ['outcome' => $outcome, 'message' => $message, 'cycle' => (string)($metadata['billing_cycle'] ?? '')];
        };
        $recorded = static function (?array $row) use ($answer): ?array {
            return match ($row['status'] ?? '') {
                'completed', 'partially_refunded' => $answer(match (true) {
                    empty($row['subscriptionID']) => 'paid_no_plan',
                    // Cancelled or run out since: not to be called active
                    !Database::fetchOne(
                        'SELECT s.subscriptionID FROM tblSubscriptions s WHERE s.subscriptionID = ? AND ' . SubscriptionRenewals::runningSql('s'),
                        [(int)$row['subscriptionID']],
                        'i'
                    ) => 'ended',
                    default => 'done',
                }),
                'refunded' => $answer('refunded'),
                default => null,
            };
        };
        if ($already = $recorded($payment)) {
            return $already;
        }

        // Earlier orders first: what became of them decides whether this one may go on
        self::settleOpenOrders($userID, $paymentID);
        $notice = PaymentManager::takenNotice(array_diff($open, [$paymentID]));
        // One started since this order was made must not be left to be approved too
        if ($notice === null && $payment['status'] !== 'processing' && empty($metadata['abandoned'])
            && self::openChoices($userID) !== []) {
            $notice = self::clearEarlierSubscriptions($userID, null)['stop'];
        }

        $result = null;
        $stop = '';
        if ($notice !== null) {
            $stop = $notice;
            // Said once, so a reload must not then take this order's money
            Database::query(
                "UPDATE tblPayments SET metadata = JSON_SET(metadata, '$.abandoned', 1)
                  WHERE paymentID = ? AND status = 'pending' AND JSON_EXTRACT(metadata, '$.capture_asked') IS NULL",
                [$paymentID],
                'i'
            );
        } elseif (!empty($metadata['abandoned'])) {
            $stop = 'That PayPal order is no longer in use.';
        } elseif ($payment['status'] !== 'processing') {
            $stop = PaymentManager::purchaseBlocker($userID, (int)($metadata['tier_id'] ?? 0), $paymentID) ?? '';
            if ($stop === '' && !PaymentManager::claimPurchaseDiscount($paymentID)) {
                $stop = 'That discount code has been used up.';
            }
        }

        if ($payment['status'] === 'processing' || $stop !== '') {
            // Never say nothing was taken without asking: an earlier try may have
            $order = self::getOrderDetails($orderID);
            $result = self::settleOrder($orderID, $order);
            if ($result === null) {
                if ($stop === '' || self::askedRecently($metadata) || !self::nothingTaken($order)) {
                    return $answer('unknown');
                }
                PaymentManager::releasePurchaseDiscount($paymentID);
                return $answer('stopped', $stop);
            }
        } else {
            // Saved first, so a lost answer is never mistaken for an order nobody paid
            Database::query(
                "UPDATE tblPayments SET metadata = JSON_SET(metadata, '$.capture_asked', ?) WHERE paymentID = ?",
                [time(), $paymentID],
                'ii'
            );
            $result = self::captureOrder($orderID);
        }

        if ($result['notTaken']) {
            self::nothingWasTaken($paymentID);
        }

        // The record decides: PayPal's message may have finished the job
        if ($already = $recorded($find())) {
            return $already;
        }
        if ($result['notTaken']) {
            return $answer('declined');
        }
        return $answer(match ($result['status'] ?? '') {
            'PENDING' => 'pending',
            'COMPLETED' => 'paid_no_plan',
            default => 'unknown',
        });
    }

    /**
     * 🔍 Get PayPal Order Details
     *
     * Retrieves the full details of a PayPal order by its ID. Useful for
     * checking order status, verifying payment amounts, or displaying
     * order information to the user.
     *
     * @param string $orderID PayPal order ID
     * @return array Full order details from PayPal, or error array
     *
     * @see https://developer.paypal.com/docs/api/orders/v2/#orders_get
     *
     * @example
     * ```php
     * $details = PayPalProvider::getOrderDetails('5O190127TN364715T');
     * echo "Order status: " . ($details['status'] ?? 'unknown');
     * ```
     */
    public static function getOrderDetails(string $orderID): array
    {
        // 🔍 Validate the order ID
        if (empty($orderID)) {
            return [
                'error'   => true,
                'message' => 'Order ID is required',
            ];
        }

        // 🚀 GET request to retrieve order details
        // @see https://developer.paypal.com/docs/api/orders/v2/#orders_get
        return self::apiRequest('GET', '/v2/checkout/orders/' . urlencode($orderID));
    }

    // ========================================================================
    // 🔁 SUBSCRIPTIONS: automatic renewal (#220)
    // ========================================================================
    //
    // Nothing is switched on until money has arrived. Creating a subscription
    // writes only the buyer's choice (tblRenewalChoices). Our plan is made by
    // activateSubscription(), from the buyer's verified return or from a
    // PayPal message, whichever gets there first.

    /**
     * Start a PayPal subscription for the buyer to approve.
     *
     * @param array $options 'userID' (required), 'autoRenew' (must be true: a
     *                       purchase that does not renew is a one-off order),
     *                       'wording' (what the buyer agreed to, required),
     *                       'price' (what they were shown; refused if it has
     *                       changed), 'email', 'firstName', 'lastName'
     * @return array success, and either subscriptionID, approvalURL, planID,
     *               status and choiceID, or message
     */
    public static function createSubscription(
        int $tierID,
        string $billingCycle,
        string $returnURL,
        string $cancelURL,
        array $options = []
    ): array {
        $no = static fn (string $message): array => ['success' => false, 'message' => $message];
        try {
            // 🛡️ Refuses live mode while the test-mode guard is on, before anything else
            BillingMode::assertTestMode('paypal');

            if (!self::isEnabled()) {
                return $no('PayPal is not enabled or not configured');
            }
            $userID = (int) ($options['userID'] ?? 0);
            if ($userID <= 0 || !in_array($billingCycle, ['monthly', 'yearly'], true)) {
                return $no('A buyer and a monthly or yearly plan are required');
            }
            $tier = PaymentManager::getTier($tierID);
            if (!$tier) {
                return $no('Invalid subscription tier (ID: ' . $tierID . ')');
            }
            $quote = PaymentManager::quote($tier, $billingCycle);
            if ((float) $quote['price'] <= 0) {
                return $no('Cannot create a PayPal subscription for a free tier');
            }
            if (isset($options['price']) && number_format((float) $options['price'], 2, '.', '') !== $quote['price']) {
                return $no('The price of this plan has changed. Please look at it again before paying.');
            }
            $wording = trim((string) ($options['wording'] ?? ''));
            if (($options['autoRenew'] ?? false) !== true || $wording === '') {
                return $no('Automatic renewal needs the buyer\'s agreement and the words they agreed to');
            }
            $terms = $quote + ['tierID' => $tierID, 'cycle' => $billingCycle, 'wording' => $wording];

            return self::oneAtATime($userID, static fn (): array => self::startSubscription(
                $userID, $tier, $terms, $returnURL, $cancelURL, $options
            )) ?? $no('Another payment of yours is being handled. Please try again in a moment.');
        } catch (\Throwable $e) {
            ActivityLogger::log(
                $options['userID'] ?? null,
                'paypal_subscription_error',
                'payment',
                'error',
                'Exception creating PayPal subscription: ' . $e->getMessage(),
                ['tierID' => $tierID, 'billingCycle' => $billingCycle]
            );
            return $no('An error occurred while creating the PayPal subscription');
        }
    }

    /** createSubscription() once this buyer's lock is held */
    private static function startSubscription(
        int $userID,
        array $tier,
        array $terms,
        string $returnURL,
        string $cancelURL,
        array $options
    ): array {
        $no = static fn (string $message): array => ['success' => false, 'message' => $message];
        $made = static fn (string $id, string $url, string $plan, int $choiceID): array => [
            'success' => true, 'subscriptionID' => $id, 'approvalURL' => $url, 'planID' => $plan,
            'status' => 'APPROVAL_PENDING', 'choiceID' => $choiceID,
        ];
        $same = static fn (array $row): bool => (int) $row['tierID'] === $terms['tierID']
            && $row['billingCycle'] === $terms['cycle'] && $row['price'] === $terms['price']
            && $row['currency'] === $terms['currency'] && $row['taxRate'] === $terms['taxRate']
            && $row['wording'] === $terms['wording'];

        $blocker = PaymentManager::runningPlanBlocker($userID, 'PayPal') ?? PaymentManager::unsettledPayPal($userID);
        if ($blocker !== null) {
            return $no($blocker);
        }

        // An earlier subscription the buyer may still approve, or has paid for
        $earlier = self::clearEarlierSubscriptions($userID, $same);
        if ($earlier['stop'] !== null) {
            return $no($earlier['stop']);
        }
        if ($earlier['reuse'] !== null) {
            [$choice, $url] = $earlier['reuse'];
            return $made((string) $choice['providerSubscriptionID'], $url, (string) $choice['providerPlanID'],
                (int) $choice['choiceID']);
        }

        $planID = self::billingPlan($tier, $terms);
        if ($planID === null) {
            return $no('Failed to create PayPal billing plan');
        }

        // A choice whose PayPal answer was lost is sent again under the same
        // request id, so PayPal gives the same subscription back
        $row = null;
        foreach (Database::fetchAll(
            "SELECT * FROM tblRenewalChoices WHERE userID = ? AND provider = 'paypal' AND subscriptionID IS NULL
                AND closedAt IS NULL AND providerSubscriptionID IS NULL AND agreedAt > (UTC_TIMESTAMP() - INTERVAL 1 HOUR)",
            [$userID],
            'i'
        ) as $candidate) {
            if ($same($candidate) && $candidate['providerPlanID'] === $planID) {
                $row = $candidate;
            }
        }
        if ($row === null) {
            Database::query(
                "INSERT INTO tblRenewalChoices (userID, tierID, billingCycle, autoRenew, price, taxAmount, taxRate,
                    currency, wording, agreedAt, provider, providerPlanID)
                 VALUES (?, ?, ?, 1, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), 'paypal', ?)",
                [$userID, $terms['tierID'], $terms['cycle'], $terms['price'], $terms['taxAmount'], $terms['taxRate'],
                    $terms['currency'], $terms['wording'], $planID],
                'iisssssss'
            );
            $row = Database::fetchOne('SELECT * FROM tblRenewalChoices WHERE choiceID = ?', [Database::getLastInsertId()], 'i');
        }
        $choiceID = (int) $row['choiceID'];

        $data = [
            'plan_id'   => $planID,
            'custom_id' => self::customID($choiceID),
            'application_context' => [
                'brand_name'          => self::BRAND_NAME,
                'locale'              => 'en-GB',
                'shipping_preference' => 'NO_SHIPPING',
                'user_action'         => 'SUBSCRIBE_NOW',
                'return_url'          => $returnURL,
                'cancel_url'          => $cancelURL,
            ],
        ];
        $subscriber = [];
        $name = array_filter([
            'given_name' => (string) ($options['firstName'] ?? ''),
            'surname'    => (string) ($options['lastName'] ?? ''),
        ]);
        if ($name !== []) {
            $subscriber['name'] = $name;
        }
        if (!empty($options['email'])) {
            $subscriber['email_address'] = (string) $options['email'];
        }
        if ($subscriber !== []) {
            $data['subscriber'] = $subscriber;
        }

        $answer = self::apiRequest('POST', '/v1/billing/subscriptions', $data,
            self::requestID('subscription', (string) $choiceID, (string) $row['agreedAt']));
        $id = (string) ($answer['id'] ?? '');
        $url = self::approvalLink($answer);
        if (isset($answer['error']) || $id === '' || $url === null) {
            return $no('Failed to create PayPal subscription. Nothing has been taken.');
        }
        Database::query('UPDATE tblRenewalChoices SET providerSubscriptionID = ? WHERE choiceID = ?', [$id, $choiceID], 'si');

        ActivityLogger::log($userID, 'paypal_subscription_created', 'payment', 'info',
            'PayPal subscription started, awaiting the buyer: ' . $id,
            ['paypalSubscriptionID' => $id, 'planID' => $planID, 'choiceID' => $choiceID]);

        return $made($id, $url, $planID, $choiceID);
    }

    /**
     * Before money is taken another way: see to any subscription the buyer
     * started and did not finish, so they cannot also approve it later.
     *
     * @return string|null Why no payment may be taken now, or null
     */
    public static function settleEarlierSubscriptions(int $userID, bool $cancelUnpaid = false): ?string
    {
        if (self::openChoices($userID) === []) {
            return null;
        }
        $done = self::oneAtATime($userID, static fn (): array => self::clearEarlierSubscriptions($userID, null, null, $cancelUnpaid));

        return $done === null
            ? 'Another payment of yours is being handled. Please try again in a moment.'
            : $done['stop'];
    }

    /**
     * The daily check's look at one subscription left unfinished: switched on if
     * it has been paid, cancelled and closed if it cannot succeed.
     *
     * @param bool $cancelUnpaid Also cancel one approved but not yet paid (the
     *                           account is to be deleted)
     * @return bool False when it could not be settled and is still open
     */
    public static function tidyUnfinished(int $userID, int $choiceID, bool $cancelUnpaid): bool
    {
        $done = self::oneAtATime($userID, static fn (): array => self::clearEarlierSubscriptions(
            $userID, null, $choiceID, $cancelUnpaid
        ));

        return $done !== null && ($done['stop'] === null || $done['stop'] === PaymentManager::PAID_AND_ON);
    }

    /** The buyer's PayPal subscriptions that were started and not finished with */
    private static function openChoices(int $userID): array
    {
        return Database::fetchAll(
            "SELECT *, TIMESTAMPDIFF(SECOND, agreedAt, UTC_TIMESTAMP()) AS age FROM tblRenewalChoices
              WHERE userID = ? AND provider = 'paypal' AND subscriptionID IS NULL
                AND closedAt IS NULL AND providerSubscriptionID IS NOT NULL ORDER BY choiceID",
            [$userID],
            'i'
        );
    }

    /**
     * With the buyer's lock held. One that has taken money is switched on; one
     * that cannot take any more is closed; one that might is cancelled at
     * PayPal first, and while that fails nothing else is sold. One nobody
     * approved is given up after APPROVAL_OPEN_SECONDS whatever PayPal says.
     *
     * @param callable|null $reusable Whether a choice has the terms now wanted,
     *                                so its approval page can be used again
     * @return array{stop: ?string, reuse: ?array{0: array, 1: string}}
     */
    private static function clearEarlierSubscriptions(int $userID, ?callable $reusable, ?int $onlyChoiceID = null,
        bool $cancelUnpaid = false): array
    {
        $stop = static fn (string $why): array => ['stop' => $why, 'reuse' => null];
        foreach (self::openChoices($userID) as $choice) {
            if ($onlyChoiceID !== null && (int) $choice['choiceID'] !== $onlyChoiceID) {
                continue;
            }
            $id = (string) $choice['providerSubscriptionID'];
            $old = (int) $choice['age'] > self::APPROVAL_OPEN_SECONDS;
            $there = self::readSubscription($id);
            if (isset($there['error'])) {
                if (($there['httpCode'] ?? 0) === 404) {
                    self::closeChoice((int) $choice['choiceID']);
                    continue;
                }
                // With PayPal switched off, an old one must not block for good
                if ($old && !self::isEnabled()) {
                    continue;
                }
                return $stop('PayPal could not be asked about an earlier subscription of yours. Please try again later.');
            }
            $status = (string) ($there['status'] ?? '');
            if ((float) ($there['billing_info']['last_payment']['amount']['value'] ?? 0) > 0) {
                $done = self::activateLocked((int) $choice['choiceID'], null);
                return $stop($done['outcome'] === 'active'
                    ? PaymentManager::PAID_AND_ON
                    : 'An earlier PayPal subscription of yours has taken a payment. Please contact support before paying again.');
            }
            $failed = (int) ($there['billing_info']['failed_payments_count'] ?? 0) > 0;
            if (!$cancelUnpaid && ($status === 'APPROVED' || ($status === 'ACTIVE' && !$failed))) {
                return $stop('PayPal is still processing an earlier subscription of yours. Please try again later.');
            }
            if ($status === 'APPROVAL_PENDING' && !$old && $reusable !== null && $reusable($choice)) {
                $url = self::approvalLink($there);
                if ($url !== null) {
                    return ['stop' => null, 'reuse' => [$choice, $url]];
                }
            }
            if (!in_array($status, ['CANCELLED', 'EXPIRED'], true)) {
                $cancelled = self::cancelSubscription($id, 'Replaced by a newer choice')['success'];
                if (!$cancelled && !($status === 'APPROVAL_PENDING' && $old)) {
                    return $stop('You started a PayPal subscription and did not finish it, and PayPal has not let us cancel it. '
                        . 'So that you do not pay twice, finish it (tick "Renew automatically" and use PayPal for the same '
                        . 'plan) or try again in a few hours.');
                }
            }
            self::closeChoice((int) $choice['choiceID']);
        }

        return ['stop' => null, 'reuse' => null];
    }

    /**
     * What has happened to a subscription the buyer left without finishing, for
     * the cancel page. Reads only; changes nothing.
     *
     * @return array{state: string, id: string} 'none' (nothing unfinished),
     *         'not_paid', 'approved' (PayPal may still take money), 'paid' or 'unknown'
     */
    public static function unfinishedSubscription(int $userID, string $paypalSubID = ''): array
    {
        $choice = null;
        if ($paypalSubID !== '') {
            $choice = self::choiceFor($paypalSubID);
            $choice = $choice !== null && (int) $choice['userID'] === $userID ? $choice : null;
        }
        $open = $choice === null ? self::openChoices($userID) : [];
        $choice ??= $open === [] ? null : $open[count($open) - 1];
        if ($choice === null) {
            return ['state' => 'none', 'id' => ''];
        }
        $id = (string) $choice['providerSubscriptionID'];
        $there = self::readSubscription($id);
        if (isset($there['error'])) {
            return ['state' => ($there['httpCode'] ?? 0) === 404 ? 'not_paid' : 'unknown', 'id' => $id];
        }
        if ((float) ($there['billing_info']['last_payment']['amount']['value'] ?? 0) > 0) {
            return ['state' => 'paid', 'id' => $id];
        }

        return ['state' => in_array($there['status'] ?? '', ['APPROVED', 'ACTIVE'], true) ? 'approved' : 'not_paid', 'id' => $id];
    }

    /**
     * The buyer has come back from PayPal. Only their own subscription is looked
     * at; what happens is decided from what PayPal says, not the address.
     *
     * @return array{outcome: string, subscriptionID?: int} See activateSubscription()
     */
    public static function finishSubscription(int $userID, string $paypalSubID): array
    {
        $own = Database::fetchOne(
            "SELECT choiceID FROM tblRenewalChoices WHERE provider = 'paypal' AND providerSubscriptionID = ? AND userID = ?",
            [$paypalSubID, $userID],
            'si'
        );
        if (!$own) {
            return ['outcome' => 'unknown'];
        }
        $result = self::activateSubscription($paypalSubID);
        if ($result['outcome'] === 'waiting') {
            if ((self::readSubscription($paypalSubID)['status'] ?? '') === 'APPROVAL_PENDING') {
                $result['outcome'] = 'unapproved';
            }
        } elseif ($result['outcome'] === 'active') {
            // What the page may say: PayPal is asked, as it may have been cancelled there
            $plan = Database::fetchOne('SELECT autoRenew, currentPeriodEnd FROM tblSubscriptions WHERE subscriptionID = ?',
                [$result['subscriptionID']], 'i');
            $status = (string) (self::readSubscription($paypalSubID)['status'] ?? '');
            $result['until'] = (string) $plan['currentPeriodEnd'];
            $result['renews'] = match (true) {
                (int) $plan['autoRenew'] !== 1, in_array($status, ['CANCELLED', 'EXPIRED', 'SUSPENDED'], true) => false,
                $status === '' => null, // PayPal could not be asked
                default => true,
            };
        }

        return $result;
    }

    /**
     * Switch our plan on for a PayPal subscription that has taken money. Safe to
     * call any number of times, from any side.
     *
     * Outcomes: 'active' (on, now or already), 'waiting' (no money yet),
     * 'ended' (the plan it paid for is over), 'duplicate' (money for a plan the
     * buyer replaced or did not need: cancelled at PayPal),
     * 'replaced' (the buyer chose again: cancelled at PayPal), 'refused' (does
     * not match what was agreed), 'retry' (ask again later), 'unknown' (not a
     * subscription we started).
     *
     * @param array|null $sale A verified payment message: amount, currency, time
     * @return array{outcome: string, subscriptionID?: int}
     */
    public static function activateSubscription(string $paypalSubID, ?array $sale = null): array
    {
        $choice = self::choiceFor($paypalSubID);
        if ($choice === null) {
            return ['outcome' => 'unknown'];
        }
        $choiceID = (int) $choice['choiceID'];

        return self::oneAtATime((int) $choice['userID'], static fn (): array => self::activateLocked($choiceID, $sale))
            ?? ['outcome' => 'retry'];
    }

    /** activateSubscription() once the buyer's lock is held */
    private static function activateLocked(int $choiceID, ?array $sale): array
    {
        $choice = Database::fetchOne('SELECT * FROM tblRenewalChoices WHERE choiceID = ?', [$choiceID], 'i');
        $id = (string) $choice['providerSubscriptionID'];
        $userID = (int) $choice['userID'];
        $plan = Database::fetchOne('SELECT * FROM tblSubscriptions WHERE paymentProviderSubscriptionID = ?', [$id], 's');
        if ($plan && $plan['subscriptionStatus'] !== 'pending') {
            Database::query('UPDATE tblRenewalChoices SET subscriptionID = ? WHERE choiceID = ? AND subscriptionID IS NULL',
                [$plan['subscriptionID'], $choiceID], 'ii');
            $over = in_array($plan['subscriptionStatus'], ['cancelled', 'expired'], true)
                || SubscriptionRenewals::state((int) $plan['subscriptionID']) === 'over';
            return ['outcome' => $over ? 'ended' : 'active', 'subscriptionID' => (int) $plan['subscriptionID']];
        }

        $there = self::readSubscription($id);
        if (isset($there['error'])) {
            return ['outcome' => 'retry'];
        }
        $refuse = static function (string $why) use ($userID, $id): array {
            ActivityLogger::log($userID, 'paypal_subscription_refused', 'payment', 'critical',
                'PayPal subscription ' . $id . ' was not switched on: ' . $why, ['paypalSubscriptionID' => $id]);
            return ['outcome' => 'refused'];
        };
        if (($there['id'] ?? '') !== $id || ($there['custom_id'] ?? '') !== self::customID($choiceID)
            || ($there['plan_id'] ?? '') !== $choice['providerPlanID']) {
            return $refuse('it does not match what the buyer agreed to');
        }

        $status = (string) ($there['status'] ?? '');
        $money = $sale ?? [
            'amount'   => $there['billing_info']['last_payment']['amount']['value'] ?? 0,
            'currency' => $there['billing_info']['last_payment']['amount']['currency_code'] ?? '',
            'time'     => $there['billing_info']['last_payment']['time'] ?? null,
        ];
        if ((float) $money['amount'] <= 0) {
            if ($choice['closedAt'] !== null) {
                self::cancelSubscription($id, 'Replaced by a newer choice');
                return ['outcome' => 'replaced'];
            }
            return ['outcome' => in_array($status, ['CANCELLED', 'EXPIRED'], true) ? 'replaced' : 'waiting'];
        }
        if (number_format((float) $money['amount'], 2, '.', '') !== $choice['price']
            || strtoupper((string) $money['currency']) !== $choice['currency']) {
            return $refuse('the amount taken is not the price agreed');
        }

        if ($choice['closedAt'] !== null || PaymentManager::runningPlanBlocker($userID, 'PayPal') !== null) {
            // Money has been taken for a second plan. Stop any more of it
            self::cancelSubscription($id, 'This account already has a plan');
            self::closeChoice($choiceID);
            ActivityLogger::log($userID, 'paypal_subscription_duplicate', 'payment', 'critical',
                'PayPal subscription ' . $id . ' took money for a plan the buyer replaced or did not need. It has been asked'
                    . ' to cancel; the payment needs looking at.',
                ['paypalSubscriptionID' => $id]);
            return ['outcome' => 'duplicate'];
        }

        if (!$plan) {
            $created = PaymentManager::createSubscription($userID, (int) $choice['tierID'], (string) $choice['billingCycle'],
                'paypal', ['paymentProviderSubscriptionID' => $id, 'trialDays' => 0]);
            if (!($created['success'] ?? false)) {
                ActivityLogger::log($userID, 'paypal_subscription_no_plan', 'payment', 'critical',
                    'PayPal subscription ' . $id . ' has taken money but its plan could not be made',
                    ['paypalSubscriptionID' => $id]);
                return ['outcome' => 'retry'];
            }
            $plan = Database::fetchOne('SELECT * FROM tblSubscriptions WHERE subscriptionID = ?', [$created['subscriptionID']], 'i');
        }
        $subscriptionID = (int) $plan['subscriptionID'];

        $paidAt = strtotime((string) ($money['time'] ?? '')) ?: time();
        $start = gmdate('Y-m-d', $paidAt);
        $end = self::paidUntil($there, $paidAt, (string) $choice['billingCycle']);
        // Cancelled already: what was paid for is given, and nothing renews
        $renews = in_array($status, ['CANCELLED', 'EXPIRED'], true) ? 0 : (int) $choice['autoRenew'];
        Database::query(
            "UPDATE tblSubscriptions SET amount = ?, currency = ?, autoRenew = ?, startDate = ?, currentPeriodStart = ?,
                currentPeriodEnd = ?, nextBillingDate = ?, metadata = JSON_SET(COALESCE(metadata, JSON_OBJECT()), '$.renewalChoiceID', ?)
              WHERE subscriptionID = ?",
            [$choice['price'], $choice['currency'], $renews, $start, $start, $end, $end, $choiceID, $subscriptionID],
            'ssissssii'
        );
        // Last, so that a half-made plan is finished by the next caller
        Database::query("UPDATE tblSubscriptions SET subscriptionStatus = 'active' WHERE subscriptionID = ? AND subscriptionStatus = 'pending'",
            [$subscriptionID], 'i');
        Database::query('UPDATE tblRenewalChoices SET subscriptionID = ? WHERE choiceID = ?',
            [$subscriptionID, $choiceID], 'ii');

        ActivityLogger::log($userID, 'paypal_subscription_active', 'payment', 'info',
            'PayPal subscription ' . $id . ' is on, paid to ' . $end,
            ['paypalSubscriptionID' => $id, 'subscriptionID' => $subscriptionID]);

        return ['outcome' => 'active', 'subscriptionID' => $subscriptionID];
    }

    /**
     * Stop PayPal taking payments for now; it can be started again there.
     *
     * @return array{success: bool, message: string}
     */
    public static function suspendSubscription(string $paypalSubID, string $reason): array
    {
        return self::changeSubscription($paypalSubID, 'suspend', $reason, ['SUSPENDED', 'CANCELLED', 'EXPIRED']);
    }

    /**
     * Stop PayPal taking payments for good.
     *
     * @return array{success: bool, message: string}
     */
    public static function cancelSubscription(string $paypalSubID, string $reason): array
    {
        return self::changeSubscription($paypalSubID, 'cancel', $reason, ['CANCELLED', 'EXPIRED']);
    }

    /**
     * No test-mode guard here: stopping payments must never be refused. A refusal
     * from PayPal is success when it shows the subscription already stopped.
     */
    private static function changeSubscription(string $id, string $action, string $reason, array $doneIf): array
    {
        if ($id === '') {
            return ['success' => false, 'message' => 'No PayPal subscription given'];
        }
        $path = '/v1/billing/subscriptions/' . rawurlencode($id) . '/' . $action;
        $answer = self::apiRequest('POST', $path, ['reason' => mb_substr($reason, 0, 127)]);
        if (!isset($answer['error']) || in_array(self::readSubscription($id)['status'] ?? '', $doneIf, true)) {
            return ['success' => true, 'message' => 'PayPal subscription ' . $action . ' done'];
        }
        ActivityLogger::log(null, 'paypal_subscription_' . $action . '_failed', 'payment', 'error',
            'PayPal did not ' . $action . ' subscription ' . $id, ['paypalSubscriptionID' => $id]);
        return ['success' => false, 'message' => 'PayPal did not ' . $action . ' the subscription'];
    }

    /**
     * Turn payments back on for a suspended subscription. It takes money later,
     * so unlike stopping it is refused when PayPal is off or the mode guard says.
     *
     * @return array{success: bool, message: string}
     */
    public static function resumeSubscription(string $paypalSubID, string $reason): array
    {
        BillingMode::assertTestMode('paypal');
        if (!self::isEnabled()) {
            return ['success' => false, 'message' => 'PayPal is not enabled'];
        }
        return self::changeSubscription($paypalSubID, 'activate', $reason, ['ACTIVE']);
    }

    /**
     * The payments taken on a subscription since a date. Null when PayPal cannot be asked.
     *
     * @return array<int, array>|null
     */
    public static function listPayments(string $id, string $since): ?array
    {
        $from = (strtotime($since . ' UTC') ?: time()) - 3 * 86400;
        $answer = self::apiRequest('GET', '/v1/billing/subscriptions/' . rawurlencode($id) . '/transactions?'
            . http_build_query(['start_time' => gmdate('Y-m-d\TH:i:s\Z', $from), 'end_time' => gmdate('Y-m-d\TH:i:s\Z')]));

        return isset($answer['error']) ? null : array_values((array) ($answer['transactions'] ?? []));
    }

    /** What PayPal holds about one subscription; has 'error' when it could not be read */
    public static function readSubscription(string $id): array
    {
        return self::apiRequest('GET', '/v1/billing/subscriptions/' . rawurlencode($id));
    }

    private static function choiceFor(string $paypalSubID): ?array
    {
        return $paypalSubID === '' ? null : Database::fetchOne(
            "SELECT * FROM tblRenewalChoices WHERE provider = 'paypal' AND providerSubscriptionID = ?",
            [$paypalSubID],
            's'
        );
    }

    /** Given up or replaced: never switched on. Money taken for it is recorded and flagged */
    private static function closeChoice(int $choiceID): void
    {
        Database::query('UPDATE tblRenewalChoices SET closedAt = UTC_TIMESTAMP() WHERE choiceID = ? AND closedAt IS NULL',
            [$choiceID], 'i');
    }

    private static function customID(int $choiceID): string
    {
        return 'choice:' . $choiceID;
    }

    private static function approvalLink(array $answer): ?string
    {
        foreach ((array) ($answer['links'] ?? []) as $link) {
            if (in_array($link['rel'] ?? '', ['approve', 'payer-action'], true) && !empty($link['href'])) {
                return (string) $link['href'];
            }
        }
        return null;
    }

    /** The same request gives the same id, so PayPal does it once */
    private static function requestID(string ...$parts): string
    {
        return 'sig-' . substr(hash('sha256', implode('|', array_merge([self::account()], $parts))), 0, 32);
    }

    /** Which PayPal account products and plans belong to */
    private static function account(): string
    {
        return substr(hash('sha256', (string) getSetting('payment.paypal.client_id', '')), 0, 16);
    }

    private static function mode(): string
    {
        return getSetting('payment.paypal.mode', 'sandbox') === 'live' ? 'live' : 'sandbox';
    }

    /**
     * The billing plan for these exact terms, made once. A new price makes a new
     * plan, so existing subscribers keep theirs.
     */
    private static function billingPlan(array $tier, array $terms): ?string
    {
        $key = [self::mode(), self::account(), $terms['tierID'], $terms['cycle'], $terms['currency'], $terms['price'], $terms['taxRate']];
        $find = static fn (): ?string => Database::fetchOne(
            "SELECT providerPlanID FROM tblProviderPlans WHERE provider = 'paypal' AND providerMode = ? AND providerAccount = ?
                AND tierID = ? AND billingCycle = ? AND currency = ? AND price = ? AND taxRate = ?",
            $key,
            'ssissss'
        )['providerPlanID'] ?? null;
        if (($planID = $find()) !== null) {
            return $planID;
        }

        // One maker at a time, so there is one product and one plan per price
        if ((int) (Database::fetchOne("SELECT GET_LOCK('signula_paypal_plans', 30) AS got")['got'] ?? 0) !== 1) {
            return null;
        }
        try {
            if (($planID = $find()) !== null) {
                return $planID;
            }
            $productID = self::product();
            if ($productID === null) {
                return null;
            }
            $data = [
                'product_id' => $productID,
                'name'       => self::BRAND_NAME . ' - ' . $tier['tierName'] . ' (' . ucfirst($terms['cycle']) . ')',
                'status'     => 'ACTIVE',
                'billing_cycles' => [[
                    'frequency'      => ['interval_unit' => $terms['cycle'] === 'yearly' ? 'YEAR' : 'MONTH', 'interval_count' => 1],
                    'tenure_type'    => 'REGULAR',
                    'sequence'       => 1,
                    'total_cycles'   => 0, // until cancelled
                    'pricing_scheme' => ['fixed_price' => ['value' => $terms['price'], 'currency_code' => $terms['currency']]],
                ]],
                'payment_preferences' => [
                    // Missed money is not added to a later payment: that time was not given
                    'auto_bill_outstanding'     => false,
                    // PayPal stops trying after this many failures in a row
                    'payment_failure_threshold' => 2,
                ],
            ];
            // No 'taxes': a PayPal plan's rate could never change, and our
            // invoice is the VAT document
            $answer = self::apiRequest('POST', '/v1/billing/plans', $data,
                self::requestID('plan', $productID, ...array_map('strval', $key)));
            $planID = (string) ($answer['id'] ?? '');
            if (isset($answer['error']) || $planID === '') {
                return null;
            }
            Database::query(
                "INSERT INTO tblProviderPlans (provider, providerMode, providerAccount, tierID, billingCycle, currency,
                    price, taxRate, providerProductID, providerPlanID) VALUES ('paypal', ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                array_merge($key, [$productID, $planID]),
                'ssissssss'
            );
            return $planID;
        } finally {
            Database::fetchOne("SELECT RELEASE_LOCK('signula_paypal_plans') AS done");
        }
    }

    /** The one product all plans belong to; call with the plan lock held */
    private static function product(): ?string
    {
        $key = 'payment.paypal.product.' . self::mode() . '.' . self::account();
        $row = Database::fetchOne('SELECT settingValue FROM tblSettings WHERE settingKey = ?', [$key], 's');
        if (!empty($row['settingValue'])) {
            return (string) $row['settingValue'];
        }
        $answer = self::apiRequest('POST', '/v1/catalogs/products',
            ['name' => self::BRAND_NAME, 'type' => 'SERVICE', 'category' => 'SOFTWARE'], self::requestID('product'));
        $id = (string) ($answer['id'] ?? '');
        if (isset($answer['error']) || $id === '') {
            return null;
        }
        Database::query(
            "INSERT INTO tblSettings (settingKey, settingValue, settingType, settingCategory, isSensitive, description)
             VALUES (?, ?, 'string', 'payment', 0, 'PayPal product the subscription plans belong to')
             ON DUPLICATE KEY UPDATE settingValue = VALUES(settingValue)",
            [$key, $id],
            'ss'
        );
        return $id;
    }

    /**
     * The last day a payment made at $paidAt pays for. PayPal's next billing
     * time when it is about one cycle after the payment; otherwise (PayPal has
     * not moved it on, or has moved past this payment) one cycle from the payment.
     */
    private static function paidUntil(array $details, int $paidAt, string $cycle): string
    {
        $one = strtotime($cycle === 'yearly' ? '+1 year' : '+1 month', $paidAt);
        $next = strtotime((string) ($details['billing_info']['next_billing_time'] ?? ''));

        return gmdate('Y-m-d', $next !== false && $next > $paidAt + 86400 && $next <= $one + 3 * 86400 ? $next : $one);
    }

    /**
     * 🔒 Verify PayPal Webhook Signature
     *
     * Verifies the authenticity of a PayPal webhook event by sending the
     * event headers and payload to PayPal's signature verification endpoint.
     * This prevents processing forged/spoofed webhook events.
     *
     * IMPORTANT: Always verify webhooks before processing them!
     *
     * @param string $payload  Raw JSON payload body from the webhook request
     * @param array  $headers  HTTP request headers (typically from getallheaders())
     *                         Required headers from PayPal:
     *                         - PAYPAL-AUTH-ALGO
     *                         - PAYPAL-CERT-URL
     *                         - PAYPAL-TRANSMISSION-ID
     *                         - PAYPAL-TRANSMISSION-SIG
     *                         - PAYPAL-TRANSMISSION-TIME
     * @return bool True if the webhook signature is valid, false otherwise
     *
     * @see https://developer.paypal.com/docs/api/webhooks/v1/#verify-webhook-signature_post
     * @see https://developer.paypal.com/docs/api-basics/notifications/webhooks/
     *
     * @example
     * ```php
     * $payload = file_get_contents('php://input');
     * $headers = getallheaders();
     *
     * if (PayPalProvider::verifyWebhookSignature($payload, $headers)) {
     *     $event = json_decode($payload, true);
     *     PayPalProvider::handleWebhookEvent($event);
     * } else {
     *     http_response_code(401);
     *     die('Invalid webhook signature');
     * }
     * ```
     */
    public static function verifyWebhookSignature(string $payload, array $headers): bool
    {
        try {
            // 🔍 Normalise header keys to uppercase for consistent access
            // Different web servers may provide headers in different cases
            $normalizedHeaders = [];
            foreach ($headers as $key => $value) {
                $normalizedHeaders[strtoupper($key)] = $value;
            }

            // 🔍 Extract required PayPal headers
            $authAlgo        = $normalizedHeaders['PAYPAL-AUTH-ALGO'] ?? '';
            $certURL         = $normalizedHeaders['PAYPAL-CERT-URL'] ?? '';
            $transmissionID  = $normalizedHeaders['PAYPAL-TRANSMISSION-ID'] ?? '';
            $transmissionSig = $normalizedHeaders['PAYPAL-TRANSMISSION-SIG'] ?? '';
            $transmissionTime = $normalizedHeaders['PAYPAL-TRANSMISSION-TIME'] ?? '';

            // ❌ Validate all required headers are present
            if (empty($authAlgo) || empty($certURL) || empty($transmissionID)
                || empty($transmissionSig) || empty($transmissionTime)
            ) {
                ActivityLogger::log(
                    null,
                    'paypal_webhook_invalid',
                    'payment',
                    'warning',
                    'PayPal webhook verification failed: missing required headers',
                    [
                        'hasAuthAlgo'        => !empty($authAlgo),
                        'hasCertURL'         => !empty($certURL),
                        'hasTransmissionID'  => !empty($transmissionID),
                        'hasTransmissionSig' => !empty($transmissionSig),
                        'hasTransmissionTime' => !empty($transmissionTime),
                    ]
                );

                return false;
            }

            // 🔐 Retrieve the webhook ID from database settings
            $webhookID = (string) getSetting('payment.paypal.webhook_id', '');
            if (empty($webhookID)) {
                ActivityLogger::log(
                    null,
                    'paypal_webhook_config_error',
                    'payment',
                    'error',
                    'PayPal webhook verification failed: webhook_id not configured',
                    []
                );

                return false;
            }

            // 📦 Parse the webhook event payload
            $webhookEvent = json_decode($payload, true);
            if (!is_array($webhookEvent) || !str_starts_with(ltrim($payload), '{')) {
                ActivityLogger::log(
                    null,
                    'paypal_webhook_invalid',
                    'payment',
                    'warning',
                    'PayPal webhook verification failed: invalid JSON payload',
                    []
                );

                return false;
            }

            // 📋 Build the verification request body
            // @see https://developer.paypal.com/docs/api/webhooks/v1/#verify-webhook-signature_post
            $verificationData = [
                'auth_algo'         => $authAlgo,
                'cert_url'          => $certURL,
                'transmission_id'   => $transmissionID,
                'transmission_sig'  => $transmissionSig,
                'transmission_time' => $transmissionTime,
                'webhook_id'        => $webhookID,
            ];
            // The event goes to PayPal byte for byte as it arrived: the signature
            // is over those bytes, and encoding it again can change them
            $body = substr((string) json_encode($verificationData), 0, -1) . ',"webhook_event":' . $payload . '}';

            // 🚀 Send verification request to PayPal
            $response = self::apiRequest('POST', '/v1/notifications/verify-webhook-signature', null, null, null, $body);

            // 🔍 Check the verification result
            // PayPal returns verification_status: 'SUCCESS' or 'FAILURE'
            $isValid = (
                isset($response['verification_status'])
                && $response['verification_status'] === 'SUCCESS'
            );

            // 📝 Log the verification result
            ActivityLogger::log(
                null,
                $isValid ? 'paypal_webhook_verified' : 'paypal_webhook_invalid',
                'payment',
                $isValid ? 'info' : 'warning',
                'PayPal webhook signature verification: ' . ($isValid ? 'SUCCESS' : 'FAILED'),
                [
                    'transmissionID'     => $transmissionID,
                    'verificationStatus' => $response['verification_status'] ?? 'unknown',
                    'eventType'          => $webhookEvent['event_type'] ?? 'unknown',
                ]
            );

            return $isValid;

        } catch (\Exception $e) {
            // ❌ Any exception during verification should fail safely (deny)
            ActivityLogger::log(
                null,
                'paypal_webhook_error',
                'payment',
                'error',
                'Exception during PayPal webhook verification: ' . $e->getMessage(),
                []
            );

            return false;
        }
    }

    /**
     * 📩 Handle a PayPal Webhook Event
     *
     * Processes a verified PayPal webhook event and takes appropriate action
     * in the SIGNula system (completing payments, updating subscriptions, etc.).
     *
     * IMPORTANT: Always call verifyWebhookSignature() before this method!
     *
     * Supported event types:
     * - PAYMENT.CAPTURE.COMPLETED  — Payment captured successfully
     * - PAYMENT.CAPTURE.DENIED     — Payment capture denied
     * - PAYMENT.CAPTURE.REFUNDED   — Payment was refunded
     * - PAYMENT.SALE.COMPLETED     — Recurring subscription charge succeeded (renewal — G-002 S3)
     * - BILLING.SUBSCRIPTION.ACTIVATED  — Subscription activated
     * - BILLING.SUBSCRIPTION.CANCELLED  — Subscription cancelled
     * - BILLING.SUBSCRIPTION.SUSPENDED  — Subscription suspended (-> 'grace' — G-002 S3)
     * - BILLING.SUBSCRIPTION.EXPIRED    — Subscription expired (G-002 S3)
     * - BILLING.SUBSCRIPTION.PAYMENT.FAILED — Subscription payment failed (-> 'past_due')
     *
     * G-002 Stage S3: every BILLING.SUBSCRIPTION.* case below is routed
     * through PaymentManager::applyWebhookTransition()/
     * ::recordSubscriptionRenewal(), which validate the move against
     * SubscriptionStateMachine::VALID_TRANSITIONS before persisting — an
     * illegal/stray event (e.g. for an already-'expired' subscription) is
     * logged and safely ignored rather than blindly applied.
     *
     * @param array $event Decoded webhook event payload (from json_decode)
     * @return array Processing result with 'handled' (bool), 'success' (bool) and 'message' (string).
     *               'success' is what web/public_html/webhooks/paypal.php's outer plumbing checks
     *               to mark tblInboundWebhooks 'processed' vs 'failed' — every case returns it.
     *
     * @see https://developer.paypal.com/docs/api-basics/notifications/webhooks/event-names/
     *
     * @example
     * ```php
     * $event = json_decode(file_get_contents('php://input'), true);
     * $result = PayPalProvider::handleWebhookEvent($event);
     * // Returns ['handled' => true, 'message' => '...']
     * ```
     */
    public static function handleWebhookEvent(array $event): array
    {
        // 🔍 Extract the event type and resource
        $eventType = $event['event_type'] ?? '';
        $resource = $event['resource'] ?? [];
        $eventID = $event['id'] ?? 'unknown';

        // 📝 Log the incoming webhook event
        ActivityLogger::log(
            null,
            'paypal_webhook_received',
            'payment',
            'info',
            'PayPal webhook event received: ' . $eventType . ' (Event ID: ' . $eventID . ')',
            [
                'eventID'   => $eventID,
                'eventType' => $eventType,
                'summary'   => $event['summary'] ?? '',
            ]
        );

        // 🔀 Process the event based on its type
        switch ($eventType) {

            // ═══════════════════════════════════════════════════════════
            // 💰 PAYMENT.CAPTURE.COMPLETED — Payment successfully captured
            // ═══════════════════════════════════════════════════════════
            case 'PAYMENT.CAPTURE.COMPLETED':
                $captureID = $resource['id'] ?? null;
                $amount = $resource['amount']['value'] ?? null;
                $currency = $resource['amount']['currency_code'] ?? null;
                $customID = $resource['custom_id'] ?? null;

                // 🔍 Find the pending payment in our database by custom_id or capture's
                // supplementary_data (PayPal may include the order ID)
                if ($captureID) {
                    // Until the capture is recorded the row still carries the order ID
                    $orderID = $resource['supplementary_data']['related_ids']['order_id'] ?? $captureID;
                    $payment = Database::fetchOne(
                        "SELECT paymentID, status FROM tblPayments WHERE transactionID IN (?, ?) ORDER BY (transactionID = ?) DESC, paymentID DESC LIMIT 1",
                        [$captureID, (string)$orderID, $captureID],
                        'sss'
                    );

                    $completed = $payment === null ? ['success' => false, 'retry' => true] : PaymentManager::completePurchase(
                        (int)$payment['paymentID'],
                        $captureID,
                        $amount,
                        $currency
                    );
                    if (!($completed['success'] ?? false)) {
                        return [
                            'handled' => true,
                            'success' => false,
                            'retry'   => $completed['retry'],
                            'message' => 'The captured payment could not be completed',
                        ];
                    }
                }

                ActivityLogger::log(
                    null,
                    'paypal_payment_completed',
                    'payment',
                    'info',
                    'PayPal payment captured: ' . ($currency ?? '') . ' ' . ($amount ?? '0.00') . ' | Capture ID: ' . ($captureID ?? 'unknown'),
                    [
                        'captureID' => $captureID,
                        'amount'    => $amount,
                        'currency'  => $currency,
                        'customID'  => $customID,
                    ]
                );

                return [
                    'handled' => true,
                    'success' => true,
                    'message' => 'Payment capture completed processed',
                ];

            // ═══════════════════════════════════════════════════════════
            // ❌ PAYMENT.CAPTURE.DENIED — Payment capture was denied
            // ═══════════════════════════════════════════════════════════
            case 'PAYMENT.CAPTURE.DENIED':
                $captureID = $resource['id'] ?? null;

                // 🔍 Find and mark the payment as failed
                if ($captureID) {
                    $payment = Database::fetchOne(
                        "SELECT paymentID FROM tblPayments WHERE transactionID = ? AND status IN ('pending', 'processing') ORDER BY createdAt DESC LIMIT 1",
                        [$captureID],
                        's'
                    );

                    if ($payment) {
                        // The outcome is known, so it no longer counts as open
                        Database::query(
                            "UPDATE tblPayments SET status = 'failed', metadata = JSON_REMOVE(metadata, '$.capture_asked')
                              WHERE paymentID = ?",
                            [(int)$payment['paymentID']],
                            'i'
                        );
                        PaymentManager::releasePurchaseDiscount((int)$payment['paymentID']);
                    }
                }

                ActivityLogger::log(
                    null,
                    'paypal_payment_denied',
                    'payment',
                    'warning',
                    'PayPal payment capture denied | Capture ID: ' . ($captureID ?? 'unknown'),
                    [
                        'captureID' => $captureID,
                        'resource'  => $resource,
                    ]
                );

                return [
                    'handled' => true,
                    'success' => true,
                    'message' => 'Payment capture denied processed',
                ];

            // A subscription payment given back (the older form of the message)
            case 'PAYMENT.SALE.REFUNDED':
                $sale = (string) ($resource['sale_id'] ?? '');
                $payment = $sale === '' ? null : Database::fetchOne('SELECT paymentID FROM tblPayments WHERE transactionID = ? LIMIT 1', [$sale], 's');
                $total = $resource['total_refunded_amount']['value'] ?? null;
                if ($sale !== '' && ($payment === null || !PaymentManager::recordProviderRefund(
                    (int) $payment['paymentID'],
                    $total === null ? null : (float) $total,
                    abs((float) ($resource['amount']['total'] ?? 0)),
                    (string) ($resource['id'] ?? $eventID),
                    'Refunded via PayPal'
                ))) {
                    return ['handled' => true, 'success' => false, 'retry' => true, 'message' => 'No completed payment to record this refund against yet'];
                }

                return ['handled' => true, 'success' => true, 'message' => 'Refund recorded'];

            // ═══════════════════════════════════════════════════════════
            // 💸 PAYMENT.CAPTURE.REFUNDED — Payment was refunded
            // ═══════════════════════════════════════════════════════════
            case 'PAYMENT.CAPTURE.REFUNDED':
                $refundID = $resource['id'] ?? null;
                $amount = $resource['amount']['value'] ?? null;
                $currency = $resource['amount']['currency_code'] ?? null;

                // 🔍 The refund resource links back to the original capture
                // Extract the capture ID from the links array
                $captureID = null;
                if (isset($resource['links']) && is_array($resource['links'])) {
                    foreach ($resource['links'] as $link) {
                        if (isset($link['rel']) && $link['rel'] === 'up') {
                            // The 'up' link points to the parent capture
                            // Extract the capture ID from the URL
                            $parts = explode('/', $link['href']);
                            $captureID = end($parts);
                            break;
                        }
                    }
                }

                // 🔍 Find the original payment and mark as refunded
                $total = $resource['seller_payable_breakdown']['total_refunded_amount']['value'] ?? null;
                $record = static function () use ($captureID, $amount, $total, $refundID, $eventID): bool {
                    $payment = $captureID === null ? null : Database::fetchOne(
                        'SELECT paymentID FROM tblPayments WHERE transactionID = ? LIMIT 1',
                        [$captureID],
                        's'
                    );
                    return $payment !== null && $amount !== null && PaymentManager::recordProviderRefund(
                        (int)$payment['paymentID'],
                        $total === null ? null : (float)$total,
                        (float)$amount,
                        (string)($refundID ?? $eventID),
                        'Refunded via PayPal'
                    );
                };

                $recorded = $record();
                if (!$recorded && $captureID !== null) {
                    // The capture itself may never have been recorded here
                    self::settleCapture($captureID);
                    $recorded = $record();
                }
                if (!$recorded) {
                    return [
                        'handled' => true,
                        'success' => false,
                        'retry'   => true,
                        'message' => 'No completed payment to record this refund against yet',
                    ];
                }

                ActivityLogger::log(
                    null,
                    'paypal_payment_refunded',
                    'payment',
                    'warning',
                    'PayPal payment refunded: ' . ($currency ?? '') . ' ' . ($amount ?? '0.00') . ' | Refund ID: ' . ($refundID ?? 'unknown'),
                    [
                        'refundID'  => $refundID,
                        'captureID' => $captureID,
                        'amount'    => $amount,
                        'currency'  => $currency,
                    ]
                );

                return [
                    'handled' => true,
                    'success' => true,
                    'message' => 'Payment refund processed',
                ];

            // ═══════════════════════════════════════════════════════════
            // ✅ BILLING.SUBSCRIPTION.ACTIVATED — Subscription activated
            // ═══════════════════════════════════════════════════════════
            case 'BILLING.SUBSCRIPTION.ACTIVATED':
                // One we started and have not switched on yet. The message alone
                // is not proof of money, so PayPal is asked
                $startedID = (string) ($resource['id'] ?? '');
                if (self::choiceFor($startedID) !== null && !Database::fetchOne(
                    "SELECT 1 AS x FROM tblSubscriptions WHERE paymentProviderSubscriptionID = ? AND subscriptionStatus <> 'pending'",
                    [$startedID],
                    's'
                )) {
                    $outcome = self::activateSubscription($startedID)['outcome'];
                    return [
                        'handled' => true,
                        'success' => $outcome !== 'retry',
                        'retry'   => $outcome === 'retry',
                        'message' => 'Subscription activation: ' . $outcome,
                    ];
                }
                return self::handleSubscriptionLifecycleWebhook(
                    $resource,
                    $eventID,
                    'active',
                    'webhook_activated',
                    $eventType,
                    'Subscription activation'
                );

            // ═══════════════════════════════════════════════════════════
            // ⚠️ BILLING.SUBSCRIPTION.PAYMENT.FAILED — Payment failed
            // ═══════════════════════════════════════════════════════════
            case 'BILLING.SUBSCRIPTION.PAYMENT.FAILED':
                return self::handleSubscriptionLifecycleWebhook(
                    $resource,
                    $eventID,
                    'past_due',
                    'webhook_past_due',
                    $eventType,
                    'Subscription payment failure (dunning start)'
                );

            // ═══════════════════════════════════════════════════════════
            // ⏸️ BILLING.SUBSCRIPTION.SUSPENDED — Subscription suspended
            // 🩹 G-002 S3: this previously set 'paused' (a USER-initiated
            // status) — the correct target per spec §3.1/§7 is 'grace' (the
            // dunning/pre-suspension window). Only legal from 'past_due'
            // (SubscriptionStateMachine::VALID_TRANSITIONS deliberately does
            // NOT allow 'active' -> 'grace' directly — see
            // SubscriptionStateMachineTest::testCanTransitionRejectsIllegalEdges);
            // a SUSPENDED event that skips past_due is safely logged +
            // ignored rather than forced.
            // ═══════════════════════════════════════════════════════════
            case 'BILLING.SUBSCRIPTION.SUSPENDED':
                return self::handleSubscriptionLifecycleWebhook(
                    $resource,
                    $eventID,
                    'grace',
                    'webhook_grace',
                    $eventType,
                    'Subscription suspended (entering grace window)'
                );

            // ═══════════════════════════════════════════════════════════
            // ❌ BILLING.SUBSCRIPTION.CANCELLED — Subscription cancelled
            // ═══════════════════════════════════════════════════════════
            case 'BILLING.SUBSCRIPTION.CANCELLED':
                return self::handleSubscriptionLifecycleWebhook(
                    $resource,
                    $eventID,
                    'cancelled',
                    'webhook_cancelled',
                    $eventType,
                    'Cancelled via PayPal'
                );

            // ═══════════════════════════════════════════════════════════
            // 🏁 BILLING.SUBSCRIPTION.EXPIRED — Subscription expired
            // (G-002 S3 — this case did not previously exist at all)
            // ═══════════════════════════════════════════════════════════
            case 'BILLING.SUBSCRIPTION.EXPIRED':
                return self::handleSubscriptionLifecycleWebhook(
                    $resource,
                    $eventID,
                    'expired',
                    'webhook_expired',
                    $eventType,
                    'Expired via PayPal'
                );

            // ═══════════════════════════════════════════════════════════
            // 💰 PAYMENT.SALE.COMPLETED — Recurring subscription charge
            // succeeded (the RENEWAL path — G-002 spec §3.1/§5.1/§7).
            // (G-002 S3 — this case did not previously exist at all, which
            // is WHY a successful PayPal renewal never advanced the local
            // period or issued a renewal invoice before this stage.)
            // @see https://developer.paypal.com/docs/api-basics/notifications/webhooks/event-names/
            // ═══════════════════════════════════════════════════════════
            case 'PAYMENT.SALE.COMPLETED':
                // 🔗 A recurring sale tied to a PayPal Billing Subscription
                // carries `billing_agreement_id` — a ONE-OFF order capture
                // (already handled above via PAYMENT.CAPTURE.COMPLETED) has
                // no such field, so this is the correct discriminator.
                $paypalSubID = $resource['billing_agreement_id'] ?? null;

                if ($paypalSubID === null) {
                    return [
                        'handled' => true,
                        'success' => true,
                        'message' => 'Sale not linked to a subscription — ignored',
                    ];
                }

                // 📌 The legacy Payments API v1 `sale` resource uses
                // {amount:{total,currency}} — NOT v2 Orders/Captures'
                // {amount:{value,currency_code}}. Accept either shape.
                return self::recordSale(
                    (string) $paypalSubID,
                    isset($resource['id']) ? (string) $resource['id'] : null,
                    (float) ($resource['amount']['total'] ?? $resource['amount']['value'] ?? 0),
                    strtoupper((string) ($resource['amount']['currency'] ?? $resource['amount']['currency_code'] ?? 'GBP')),
                    isset($resource['create_time']) ? (string) $resource['create_time'] : null,
                    (string) $eventID
                );

            // ═══════════════════════════════════════════════════════════
            // ❓ UNKNOWN EVENT — Log but don't process
            // ═══════════════════════════════════════════════════════════
            default:
                ActivityLogger::log(
                    null,
                    'paypal_webhook_unhandled',
                    'payment',
                    'info',
                    'Unhandled PayPal webhook event type: ' . $eventType,
                    [
                        'eventID'   => $eventID,
                        'eventType' => $eventType,
                    ]
                );

                return [
                    'handled' => false,
                    'success' => true,
                    'message' => 'Unhandled event type: ' . $eventType,
                ];
        }
    }

    /**
     * Money PayPal took on a subscription, told by its message or found by the
     * daily check: recorded once, and the plan moved on if it can be.
     *
     * @return array{handled: bool, success: bool, retry?: bool, message: string}
     */
    public static function recordSale(
        string $paypalSubID,
        ?string $saleID,
        float $amount,
        string $currency,
        ?string $time,
        string $eventID
    ): array {
        $find = static fn (): ?array => Database::fetchOne(
            "SELECT subscriptionID, userID, billingCycle, subscriptionStatus, metadata FROM tblSubscriptions
              WHERE paymentProviderSubscriptionID = ?",
            [$paypalSubID],
            's'
        );
        $localSub = $find();
        $choice = self::choiceFor((string) $paypalSubID);
        $paidAt = strtotime((string) $time) ?: null;

        // Money for one we started and have not switched on yet
        $unplaced = false;
        if ($choice !== null && (!$localSub || $localSub['subscriptionStatus'] === 'pending')) {
            $outcome = self::activateSubscription((string) $paypalSubID, [
                'amount' => $amount, 'currency' => $currency, 'time' => $time,
            ])['outcome'];
            if ($outcome === 'retry') {
                return ['handled' => true, 'success' => false, 'retry' => true, 'message' => 'Not switched on yet'];
            }
            $unplaced = !in_array($outcome, ['active', 'ended'], true);
            $localSub = $find();
        }

        if ($unplaced) {
            // No plan for this money, but it is still on record
            $recorded = PaymentManager::recordUnplacedPayment(
                (int) $choice['userID'], 'paypal', $amount, $currency, (string) $saleID
            );
            return [
                'handled' => true,
                'success' => $recorded,
                'retry'   => !$recorded,
                'message' => 'Payment taken with no plan to put it against',
            ];
        }

        if (!$localSub) {
            ActivityLogger::log(
                null,
                'paypal_webhook_subscription_not_found',
                'payment',
                'warning',
                'PayPal recurring sale for a subscription not on record | PayPal Sub ID: ' . $paypalSubID,
                ['eventID' => $eventID, 'paypalSubscriptionID' => $paypalSubID, 'saleID' => $saleID]
            );

            // Money was taken and there is nothing to put it against yet
            return [
                'handled' => true,
                'success' => false,
                'retry'   => true,
                'message' => 'No matching local subscription yet',
            ];
        }

        $there = self::readSubscription((string) $paypalSubID);
        // Whether this message is late cannot be told while PayPal cannot be read
        if ($localSub['subscriptionStatus'] === 'cancelled' && isset($there['error'])) {
            return ['handled' => true, 'success' => false, 'retry' => true, 'message' => 'PayPal could not be read'];
        }
        $period = self::salePeriod($there, $paidAt, (string) $localSub['billingCycle']);
        // Cancelled on both sides: this message is late, and must not
        // switch the plan back on
        $over = $localSub['subscriptionStatus'] === 'cancelled'
            && in_array($there['status'] ?? '', ['CANCELLED', 'EXPIRED'], true);
        if ($period === null && $choice !== null && !$over) {
            // Guessing could give a cycle twice
            return ['handled' => true, 'success' => false, 'retry' => true, 'message' => 'PayPal gave no period yet'];
        }

        $renewalResult = $over ? ['success' => false, 'message' => 'Payment recorded; the plan stays cancelled']
            : PaymentManager::recordSubscriptionRenewal(
            (int)$localSub['subscriptionID'],
            'paypal',
            $amount,
            $currency,
            $saleID,
            'paypal:sale:' . ($saleID ?? $eventID), // one key per sale, however often it is announced
            'PayPal PAYMENT.SALE.COMPLETED (recurring)',
            $period
        );

        // A plan that cannot renew (cancelled, say) still had money
        // taken: record it, and leave the plan as it is
        if (!($renewalResult['success'] ?? false) && !($renewalResult['retry'] ?? false) && $saleID !== null) {
            $extra = PaymentManager::recordSubscriptionExtra(
                (int) $localSub['subscriptionID'], 'paypal', $amount, $currency, (string) $saleID
            );
            $renewalResult['retry'] = !$extra['success'];
            $renewalResult['success'] = $extra['success'];
            ActivityLogger::log((int) $localSub['userID'], 'paypal_payment_without_renewal', 'payment', 'critical',
                'PayPal took a payment for subscription #' . $localSub['subscriptionID'] . ' which cannot renew',
                ['subscriptionID' => (int) $localSub['subscriptionID'], 'saleID' => $saleID]);
        }

        return [
            'handled' => true,
            'success' => $renewalResult['success'] ?? false,
            'retry'   => $renewalResult['retry'] ?? false,
            'message' => $renewalResult['message'] ?? 'Subscription renewal processed',
        ];
    }

    /**
     * The period a sale paid for, from PayPal's dates (see paidUntil()). With no
     * sale time, PayPal's next billing time if it has moved on, else null.
     *
     * @return array{end: string}|null UTC date
     */
    private static function salePeriod(array $details, ?int $paidAt, string $cycle): ?array
    {
        if ($paidAt !== null) {
            return ['end' => self::paidUntil($details, $paidAt, $cycle)];
        }
        $next = strtotime((string) ($details['billing_info']['next_billing_time'] ?? ''));

        return $next !== false && $next > time() + 86400 ? ['end' => gmdate('Y-m-d', $next)] : null;
    }

    /**
     * 🔀 Handle a BILLING.SUBSCRIPTION.* Lifecycle Webhook (shared, G-002 S3)
     *
     * Resolves the local subscription by `paymentProviderSubscriptionID`
     * (B-072 fix — this column, NOT the phantom `externalSubscriptionID`,
     * is the real tblSubscriptions column) and routes the requested status
     * change through PaymentManager::applyWebhookTransition(), which itself
     * validates the move against SubscriptionStateMachine before persisting.
     *
     * An event for an unknown/foreign PayPal subscription id (no local row)
     * is logged and safely ignored — `handled: true, success: true` — never
     * an error. Deliberately NOT status-filtered in the SQL lookup (the
     * pre-S3 code filtered `WHERE subscriptionStatus IN (...)` per case,
     * which just made a stale/out-of-order event silently invisible instead
     * of auditable) — legality is entirely PaymentManager::
     * applyWebhookTransition()'s job now, and it audits a 'skipped' row for
     * an illegal transition rather than a silent no-op.
     *
     * @param array  $resource   The webhook event's `resource` object
     * @param string $eventID    The PayPal event id (for the idempotency key + logging)
     * @param string $targetStatus SubscriptionStateMachine target status
     * @param string $action     tblBillingAttempts.action label
     * @param string $eventType  The raw PayPal event_type string (for logging)
     * @param string $reason     Human-readable reason (logged on the transition)
     *
     * @return array ['handled' => true, 'success' => bool, 'message' => string]
     */
    private static function handleSubscriptionLifecycleWebhook(
        array $resource,
        string $eventID,
        string $targetStatus,
        string $action,
        string $eventType,
        string $reason
    ): array {
        $paypalSubID = $resource['id'] ?? null;

        if (!$paypalSubID) {
            return [
                'handled' => true,
                'success' => true,
                'message' => $eventType . ' event missing a subscription id — ignored',
            ];
        }

        $localSub = Database::fetchOne(
            "SELECT subscriptionID, userID, subscriptionStatus FROM tblSubscriptions WHERE paymentProviderSubscriptionID = ? ORDER BY createdAt DESC LIMIT 1",
            [$paypalSubID],
            's'
        );

        if (!$localSub) {
            ActivityLogger::log(
                null,
                'paypal_webhook_subscription_not_found',
                'payment',
                'warning',
                'PayPal ' . $eventType . ' for an unknown subscription — ignored | PayPal Sub ID: ' . $paypalSubID,
                ['eventID' => $eventID, 'eventType' => $eventType, 'paypalSubscriptionID' => $paypalSubID]
            );

            // An activation may arrive before the subscription is on record
            if ($targetStatus === 'active') {
                return [
                    'handled' => true,
                    'success' => false,
                    'retry'   => true,
                    'message' => 'No matching local subscription yet',
                ];
            }

            return [
                'handled' => true,
                'success' => true,
                'message' => 'No matching local subscription — ignored',
            ];
        }

        // Cancelled or finished at PayPal: the time paid for is kept
        if (in_array($targetStatus, ['cancelled', 'expired'], true)) {
            require_once __DIR__ . DIRECTORY_SEPARATOR . 'SubscriptionBilling.php';
            if (SubscriptionBilling::providerStopped((int) $localSub['subscriptionID'])) {
                return ['handled' => true, 'success' => true, 'message' => $reason . ' processed: paid time is kept'];
            }
        }

        // PayPal never restarts a cancelled subscription, so a late or repeated
        // activation must not switch one back on.
        if ($targetStatus === 'active' && $localSub['subscriptionStatus'] === 'cancelled') {
            return ['handled' => true, 'success' => true, 'message' => 'Subscription is cancelled — activation ignored'];
        }

        // Messages can arrive out of order: a failure PayPal no longer counts
        // has been paid since
        if ($targetStatus === 'past_due'
            && (self::readSubscription((string) $paypalSubID)['billing_info']['failed_payments_count'] ?? null) === 0) {
            return ['handled' => true, 'success' => true, 'message' => 'That payment has since succeeded — ignored'];
        }

        $result = PaymentManager::applyWebhookTransition(
            (int)$localSub['subscriptionID'],
            $targetStatus,
            'paypal',
            $action,
            $reason . ' (PayPal ' . $eventType . ')',
            'paypal:' . $eventID
        );

        return [
            'handled' => true,
            'success' => true,
            'message' => $reason . ' processed' . (($result['skipped'] ?? false) ? ' (transition skipped — not a legal move from the current status)' : ''),
        ];
    }

    /**
     * Send one refund for Refunds. A capture is tried first, then a sale (a
     * subscription payment). 'unknown' means it may or may not have happened.
     * Works while PayPal is switched off for buying, with its details saved.
     *
     * @return array{status: string, id: ?string, error: ?string}
     */
    public static function sendRefund(string $reference, float $amount, string $currency, string $requestKey): array
    {
        try {
            BillingMode::assertTestMode('paypal');
        } catch (\Exception $e) {
            return ['status' => 'failed', 'id' => null, 'error' => 'Live payments are switched off'];
        }
        $value = number_format($amount, 2, '.', '');
        $money = strtoupper($currency);
        // The same request id on a repeat gets the first answer, not a second refund
        $key = 'signula-refund-' . $requestKey;
        $answer = self::apiRequest('POST', '/v2/payments/captures/' . rawurlencode($reference) . '/refund',
            ['amount' => ['value' => $value, 'currency_code' => $money], 'custom_id' => $requestKey], $key);
        if ((int) ($answer['httpCode'] ?? 0) === 404) {
            $answer = self::apiRequest('POST', '/v1/payments/sale/' . rawurlencode($reference) . '/refund',
                ['amount' => ['total' => $value, 'currency' => $money]], $key);
        }

        return self::refundResult($answer);
    }

    /**
     * What PayPal holds for a refund of ours with no final answer. Null when it
     * cannot say; one older than a day with no reference needs a person.
     *
     * @return array{status: string, id: ?string, error: ?string}|null
     */
    public static function findRefund(string $reference, array $row): ?array
    {
        if ($row['providerRefundID'] !== null) {
            $id = rawurlencode((string) $row['providerRefundID']);
            $answer = self::apiRequest('GET', '/v2/payments/refunds/' . $id);
            if ((int) ($answer['httpCode'] ?? 0) === 404) {
                $answer = self::apiRequest('GET', '/v1/payments/refund/' . $id);
            }

            return empty($answer['error']) && !empty($answer['id']) ? self::refundResult($answer) : null;
        }
        if ((int) $row['age'] > 86400) {
            return null;
        }
        $again = self::sendRefund($reference, (float) $row['amount'], (string) $row['currency'], (string) $row['requestKey']);

        // A refusal of the repeat (sign-in, permission, the live switch) says
        // nothing about the first request: only a PayPal reference settles it
        return $again['id'] === null ? null : $again;
    }

    /** @return array{status: string, id: ?string, error: ?string} */
    private static function refundResult(array $answer): array
    {
        if (!empty($answer['error']) || empty($answer['id'])) {
            $http = (int) ($answer['httpCode'] ?? 0);
            // Refused, or never sent for want of a token; anything else is unclear
            $refused = ($http >= 400 && $http < 500 && $http !== 409 && $http !== 429)
                || str_starts_with((string) ($answer['message'] ?? ''), 'Authentication failed');

            return ['status' => $refused ? 'failed' : 'unknown', 'id' => null, 'error' => (string) ($answer['message'] ?? 'No clear answer')];
        }
        $status = strtoupper((string) ($answer['status'] ?? $answer['state'] ?? ''));

        return ['status' => ['COMPLETED' => 'done', 'FAILED' => 'failed', 'CANCELLED' => 'failed'][$status] ?? 'pending',
            'id' => (string) $answer['id'], 'error' => null];
    }

    /**
     * 💸 Process a PayPal Refund
     *
     * Refunds a captured PayPal payment, either fully or partially.
     * Uses the Captures API to issue the refund.
     *
     * @param string      $captureID PayPal capture/transaction ID (from captureOrder() result)
     * @param float|null  $amount    Refund amount (null = full refund)
     * @param string      $currency  ISO 4217 currency code (default: 'GBP')
     * @param string      $reason    Reason for the refund (stored internally and sent to PayPal)
     * @return array Result array with keys:
     *               - success (bool)
     *               - refundID (string) PayPal refund ID
     *               - status (string) Refund status
     *               - amount (string) Refunded amount
     *               OR error keys on failure
     *
     * @see https://developer.paypal.com/docs/api/payments/v2/#captures_refund
     *
     * @example
     * ```php
     * // Full refund
     * $result = PayPalProvider::refund('2GG279541U471931P');
     *
     * // Partial refund of GBP 10.00
     * $result = PayPalProvider::refund('2GG279541U471931P', 10.00, 'GBP', 'Partial service credit');
     *
     * if ($result['success']) {
     *     echo "Refund ID: " . $result['refundID'];
     * }
     * ```
     */
    public static function refund(
        string $captureID,
        ?float $amount = null,
        string $currency = 'GBP',
        string $reason = ''
    ): array {
        try {
            // 🛡️ TEST-MODE GUARD (G-002 §0/§9.1) — see createSubscription() above
            // for the full rationale. Checked first, before any PayPal API call.
            BillingMode::assertTestMode('paypal');

            // 🔍 Validate the capture ID
            if (empty($captureID)) {
                return [
                    'success' => false,
                    'message' => 'Capture ID is required for refund',
                ];
            }

            // 📋 Build the refund request body
            // @see https://developer.paypal.com/docs/api/payments/v2/#captures_refund
            $refundData = [];

            // 💰 If amount is specified, it's a partial refund
            // If null, PayPal issues a full refund for the captured amount
            if ($amount !== null) {
                $refundData['amount'] = [
                    'value'         => number_format($amount, 2, '.', ''),
                    'currency_code' => strtoupper($currency),
                ];
            }

            // 📝 Add the refund reason as a note to payer (visible to buyer)
            if (!empty($reason)) {
                $refundData['note_to_payer'] = mb_substr($reason, 0, 255);  // PayPal limit: 255 chars
            }

            // 🔄 Generate an idempotency key for safe retries
            $idempotencyKey = 'refund_' . $captureID . '_' . time();

            // 🚀 Send the refund request to PayPal
            $response = self::apiRequest(
                'POST',
                '/v2/payments/captures/' . urlencode($captureID) . '/refund',
                !empty($refundData) ? $refundData : null,
                $idempotencyKey
            );

            // ❌ Handle API-level errors
            if (isset($response['error']) && $response['error'] === true) {
                ActivityLogger::log(
                    null,
                    'paypal_refund_error',
                    'payment',
                    'error',
                    'PayPal refund failed for capture: ' . $captureID . ' — ' . ($response['message'] ?? 'unknown'),
                    [
                        'captureID' => $captureID,
                        'amount'    => $amount,
                        'currency'  => $currency,
                        'response'  => $response,
                    ]
                );

                return [
                    'success' => false,
                    'message' => $response['message'] ?? 'Failed to process PayPal refund',
                ];
            }

            // 🔍 Extract refund details
            $refundID = $response['id'] ?? null;
            $refundStatus = $response['status'] ?? null;
            $refundedAmount = $response['amount']['value'] ?? ($amount !== null ? number_format($amount, 2, '.', '') : 'full');
            $refundedCurrency = $response['amount']['currency_code'] ?? $currency;

            // 📝 Log the successful refund
            ActivityLogger::log(
                null,
                'paypal_refund_completed',
                'payment',
                'warning',
                'PayPal refund processed: ' . $refundedCurrency . ' ' . $refundedAmount
                    . ' | Refund ID: ' . ($refundID ?? 'unknown')
                    . ' | Capture: ' . $captureID,
                [
                    'refundID'  => $refundID,
                    'captureID' => $captureID,
                    'amount'    => $refundedAmount,
                    'currency'  => $refundedCurrency,
                    'status'    => $refundStatus,
                    'reason'    => $reason,
                ]
            );

            // ✅ Return refund result
            return [
                'success'  => ($refundStatus === 'COMPLETED' || $refundStatus === 'PENDING'),
                'refundID' => $refundID,
                'status'   => $refundStatus,
                'amount'   => $refundedAmount,
                'currency' => $refundedCurrency,
            ];

        } catch (\Exception $e) {
            // ❌ Catch-all error handling
            ActivityLogger::log(
                null,
                'paypal_refund_error',
                'payment',
                'error',
                'Exception processing PayPal refund: ' . $e->getMessage(),
                ['captureID' => $captureID, 'amount' => $amount]
            );

            return [
                'success' => false,
                'message' => 'An error occurred while processing the PayPal refund',
            ];
        }
    }

    /**
     * 🧪 Test PayPal API Connection
     *
     * Verifies that PayPal API credentials are valid and the API is reachable
     * by attempting to obtain an access token. Useful for the admin settings
     * page to validate configuration.
     *
     * @return array Result array:
     *               - success (bool)
     *               - message (string) Human-readable status
     *               - mode (string) Current mode ('sandbox' or 'live')
     *               OR error details on failure
     *
     * @example
     * ```php
     * $result = PayPalProvider::testConnection();
     * if ($result['success']) {
     *     echo "Connected to PayPal (" . $result['mode'] . " mode)";
     * } else {
     *     echo "Connection failed: " . $result['message'];
     * }
     * ```
     */
    public static function testConnection(): array
    {
        try {
            // 🔍 Check if PayPal is enabled
            if (!self::isEnabled()) {
                return [
                    'success' => false,
                    'message' => 'PayPal is not enabled. Enable it in Settings > Payment > PayPal.',
                ];
            }

            // 🔑 Attempt to obtain an access token
            // This validates both the credentials and network connectivity
            $token = self::getAccessToken();

            // 🔍 Determine the current mode
            $mode = getSetting('payment.paypal.mode', 'sandbox');

            // 📝 Log the successful connection test
            ActivityLogger::log(
                null,
                'paypal_connection_test',
                'payment',
                'info',
                'PayPal API connection test successful (' . $mode . ' mode)',
                ['mode' => $mode]
            );

            // ✅ Connection successful
            return [
                'success' => true,
                'message' => 'PayPal API connection successful (' . $mode . ' mode)',
                'mode'    => $mode,
            ];

        } catch (RuntimeException $e) {
            // ❌ Authentication or connection failure
            $mode = getSetting('payment.paypal.mode', 'sandbox');

            ActivityLogger::log(
                null,
                'paypal_connection_test_failed',
                'payment',
                'error',
                'PayPal API connection test failed: ' . $e->getMessage(),
                ['mode' => $mode]
            );

            return [
                'success' => false,
                'message' => 'PayPal API connection failed: ' . $e->getMessage(),
                'mode'    => $mode,
            ];
        } catch (\Exception $e) {
            // ❌ Unexpected error
            return [
                'success' => false,
                'message' => 'Unexpected error during PayPal connection test',
            ];
        }
    }
}
