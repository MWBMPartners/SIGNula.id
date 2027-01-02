<?php
/**
 * ============================================================================
 * SignulaClient - "Sign in with SIGNula.id" for PHP apps
 * ============================================================================
 *
 * One file, plus the JWT files in ./jwt. No Composer, no command line. Needs
 * PHP 8.1+ with curl and openssl. Keep this folder OUTSIDE your web root.
 *
 * What it does: starts a sign-in (authorization code + PKCE S256, state,
 * nonce), handles the return, exchanges a code a phone app obtained, builds
 * the sign-out address and checks back-channel logout tokens.
 *
 * What it does NOT do: it has no idea who your users are. It tells you a
 * (provider, sub) pair. Look your user up by that pair ONLY. Never match by
 * e-mail address: an address can change hands, and matching on it lets one
 * person into another's account.
 *
 * Nothing here writes a token, code or secret to a log. Do not add that.
 *
 * Guide: _docs/IHYMNS_INTEGRATION.md in the SIGNula repository.
 *
 * Copyright (c) 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
 * ============================================================================
 */

declare(strict_types=1);

/** Anything that goes wrong. The message and code are safe to log. */
final class SignulaException extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }
}

final class SignulaClient
{
    /** __Host- means the browser only accepts it from this exact host over https,
     *  so another subdomain cannot plant its own sign-in attempt. */
    public const COOKIE = '__Host-signula_tx';

    private const TX_LIFETIME = 600;    // seconds to finish signing in
    private const LEEWAY = 60;          // clock difference allowed
    private const KEYS_FRESH = 3600;    // use fetched keys this long
    private const KEYS_STALE = 86400;   // if SIGNula cannot be reached, this long
    private const REFETCH_WAIT = 60;    // between fetches for an unknown key id
    private const REFETCH_WAIT_EMPTY = 5; // ...while we have no keys at all
    private const MAX_REPLY = 1048576;  // bytes

    private array $config;

    /**
     * @param array $config
     *   issuer          https address of SIGNula, e.g. https://signula.id   (required)
     *   clientId        your website's client ID                            (required)
     *   clientSecret    its secret; omit only for a public client
     *   redirectUri     your callback address, exactly as registered        (required)
     *   cookieSecret    32+ random characters, kept private                 (required)
     *   cacheDir        private, writable folder for SIGNula's public keys  (required)
     *   storage         'cookie' (default) or 'session'
     *   scope           default 'openid email profile'
     *   postLogoutRedirectUri      where the browser lands after signing out
     *   appClientId                your phone app's (public) client ID
     *   appRedirectUris            its return addresses, e.g. ['app.example.signin:/callback']
     *   appPostLogoutRedirectUri   where the phone browser returns after signing out
     */
    public function __construct(#[\SensitiveParameter] array $config)
    {
        foreach (['issuer', 'clientId', 'redirectUri', 'cookieSecret', 'cacheDir'] as $name) {
            if (!is_string($config[$name] ?? null) || $config[$name] === '') {
                throw new SignulaException('config', "Missing setting: {$name}");
            }
        }
        $config['issuer'] = rtrim($config['issuer'], '/');
        $parts = parse_url($config['issuer']);
        if ($parts === false || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new SignulaException('config', 'issuer must be a plain https address');
        }
        if (strlen($config['cookieSecret']) < 32) {
            throw new SignulaException('config', 'cookieSecret must be at least 32 characters');
        }
        $this->config = $config + [
            'clientSecret' => '', 'storage' => 'cookie', 'scope' => 'openid email profile',
            'postLogoutRedirectUri' => '', 'appClientId' => '', 'appRedirectUris' => [],
            'appPostLogoutRedirectUri' => '',
        ];
        $this->requireJwt();
    }

    // ------------------------------------------------------------------------
    // Website sign-in
    // ------------------------------------------------------------------------

    /**
     * Remember a new sign-in attempt and give back the address to send the
     * browser to. Call before any output (it sets a cookie).
     *
     * @param string $returnTo a path on YOUR site; anything else becomes "/"
     * @param string $context  your own note, handed back by handleReturn().
     *                         For linking accounts put the signed-in user's id
     *                         here and compare it on return.
     */
    public function startSignIn(string $returnTo = '/', string $context = ''): string
    {
        $tx = [
            's' => self::random(),
            'n' => self::random(),
            'v' => self::random(),
            'r' => self::safeReturnPath($returnTo),
            'c' => substr($context, 0, 200),
            'e' => time() + self::TX_LIFETIME,
        ];
        $this->store($tx);

        return $this->config['issuer'] . '/oauth/authorize-idp?' . http_build_query([
            'response_type'         => 'code',
            'client_id'             => $this->config['clientId'],
            'redirect_uri'          => $this->config['redirectUri'],
            'scope'                 => $this->config['scope'],
            'state'                 => $tx['s'],
            'nonce'                 => $tx['n'],
            'code_challenge'        => self::b64(hash('sha256', $tx['v'], true)),
            'code_challenge_method' => 'S256',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Handle the browser coming back. Call before any output.
     * The remembered attempt is used once, whatever happens.
     *
     * @param array $query $_GET
     * @return array see result(), plus 'returnTo' and 'context'
     */
    public function handleReturn(array $query): array
    {
        $tx = $this->take();
        if ($tx === null) {
            throw new SignulaException('no_attempt', 'No sign-in attempt is in progress; start again');
        }
        // State first: nothing else in the address is believed until it matches.
        $state = $query['state'] ?? null;
        if (!is_string($state) || $state === '' || !hash_equals($tx['s'], $state)) {
            throw new SignulaException('state', 'The reply does not belong to this sign-in attempt');
        }
        if (isset($query['error'])) {
            throw new SignulaException(self::errorName($query['error']), 'SIGNula did not sign you in');
        }
        $code = $query['code'] ?? null;
        if (!is_string($code) || $code === '' || strlen($code) > 512) {
            throw new SignulaException('no_code', 'The reply has no code');
        }
        $result = $this->exchange(
            $this->config['clientId'],
            $this->config['clientSecret'],
            $this->config['redirectUri'],
            $code,
            $tx['v'],
            $tx['n']
        );

        return $result + ['returnTo' => self::safeReturnPath($tx['r']), 'context' => $tx['c']];
    }

    // ------------------------------------------------------------------------
    // Phone app sign-in
    // ------------------------------------------------------------------------

    /**
     * Your app's SERVER calls this with what the phone app sent it. The phone
     * app must already have checked "state" itself.
     *
     * Give the phone your own session token in the reply body. Never set a
     * cookie from this endpoint, or another website could sign somebody in.
     */
    public function exchangeAppCode(
        #[\SensitiveParameter] string $code,
        #[\SensitiveParameter] string $codeVerifier,
        string $nonce,
        ?string $redirectUri = null
    ): array {
        if ($this->config['appClientId'] === '' || $this->config['appRedirectUris'] === []) {
            throw new SignulaException('config', 'No phone app is configured');
        }
        $redirectUri ??= $this->config['appRedirectUris'][0];
        if (!in_array($redirectUri, $this->config['appRedirectUris'], true)) {
            throw new SignulaException('bad_request', 'Unknown app return address');
        }
        // RFC 7636 section 4.1 for the verifier. A short or missing nonce would
        // switch the replay check off, so it is refused.
        if ($code === '' || strlen($code) > 512
            || preg_match('/^[A-Za-z0-9._~-]{43,128}$/D', $codeVerifier) !== 1
            || strlen($nonce) < 16 || strlen($nonce) > 255) {
            throw new SignulaException('bad_request', 'The app sent an incomplete sign-in');
        }

        return $this->exchange($this->config['appClientId'], '', $redirectUri, $code, $codeVerifier, $nonce);
    }

    // ------------------------------------------------------------------------
    // Signing out
    // ------------------------------------------------------------------------

    /**
     * The address that signs the person out of SIGNula (and so of every app).
     * End your own session first. With their ID token, and in the same browser
     * sign-in, SIGNula does not ask "are you sure" - unless that token expired
     * more than 30 days ago (SIGNula's default).
     */
    public function signOutUrl(
        #[\SensitiveParameter] ?string $idToken = null,
        ?string $state = null,
        bool $forApp = false
    ): string {
        $query = array_filter([
            'client_id'                => $this->config[$forApp ? 'appClientId' : 'clientId'],
            'id_token_hint'            => $idToken,
            'post_logout_redirect_uri' => $this->config[$forApp ? 'appPostLogoutRedirectUri' : 'postLogoutRedirectUri'],
            'state'                    => $state,
        ], static fn ($value): bool => $value !== null && $value !== '');

        return $this->config['issuer'] . '/oauth/logout?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Check a logout token SIGNula POSTed to your back-channel address.
     *
     * Then: if 'sid' is set, end that one session. If not, end every session
     * that SIGNula started for that 'sub' THROUGH THE CLIENT IN 'clientId', and
     * no other: your website and phone app share a 'sub', and SIGNula sends one
     * notice to each. Ending both on the phone's notice would also end a web
     * sign-in the person chose to keep. Ignore a 'jti' you have already handled.
     * Answer 200, or 400 if this throws.
     *
     * 'accountDeleted' true: their SIGNula account is gone. Also remove your
     * link between that 'sub' and your own account. Do NOT delete or lock your
     * own account: deleting a SIGNula account only unlinks it.
     *
     * @return array{provider:string,sub:?string,sid:?string,jti:string,expires:int,clientId:string,accountDeleted:bool}
     */
    public function validateLogoutToken(#[\SensitiveParameter] string $token): array
    {
        $claims = $this->verify($token, 'logout+jwt', array_filter(
            [$this->config['clientId'], $this->config['appClientId']],
            'strlen'
        ));
        $events = $claims['events'] ?? null;
        if (!is_object($events) || !isset($events->{'http://schemas.openid.net/event/backchannel-logout'})) {
            throw new SignulaException('token', 'Not a logout event');
        }
        // A nonce would mean this is really an ID token.
        if (array_key_exists('nonce', $claims)) {
            throw new SignulaException('token', 'A logout token never has a nonce');
        }
        $sub = self::text($claims['sub'] ?? null);
        $sid = self::text($claims['sid'] ?? null);
        $jti = self::text($claims['jti'] ?? null);
        // A "sid" or "sub" of the wrong type must not read as "absent": that
        // would turn "end one session" into "end them all".
        if ($jti === null || ($sub === null && $sid === null)
            || (isset($claims['sid']) && $sid === null) || (isset($claims['sub']) && $sub === null)) {
            throw new SignulaException('token', 'Claims missing');
        }

        return [
            'provider' => $this->config['issuer'], 'sub' => $sub, 'sid' => $sid, 'jti' => $jti,
            'expires' => $claims['exp'] + self::LEEWAY, 'clientId' => $claims['aud'],
            // The OpenID RISC "account purged" event, sent beside the logout event
            'accountDeleted' => isset($events->{'https://schemas.openid.net/secevent/risc/event-type/account-purged'}),
        ];
    }

    /** A path on your own site, or the fallback. Never another site. */
    public static function safeReturnPath(mixed $path, string $fallback = '/'): string
    {
        // Browsers read "\" as "/" and drop tabs and new lines, so "/\evil" and
        // "/<tab>/evil" would both leave the site.
        if (!is_string($path) || strlen($path) > 1000 || preg_match('/^\/(?!\/)[^\x00-\x20\x7F\\\\]*$/Du', $path) !== 1) { // u: valid UTF-8 only
            return $fallback;
        }

        return $path;
    }

    // ------------------------------------------------------------------------
    // Internals
    // ------------------------------------------------------------------------

    private function exchange(
        string $clientId,
        #[\SensitiveParameter] string $secret,
        string $redirectUri,
        #[\SensitiveParameter] string $code,
        #[\SensitiveParameter] string $verifier,
        string $nonce
    ): array {
        $fields = [
            'grant_type'    => 'authorization_code',
            'code'          => $code,
            'redirect_uri'  => $redirectUri,
            'code_verifier' => $verifier,
            'client_id'     => $clientId,
        ];
        if ($secret !== '') {
            $fields['client_secret'] = $secret;
        }
        [$status, $body] = $this->request($this->config['issuer'] . '/oauth/token', $fields);
        $reply = json_decode($body, true);
        if ($status !== 200 || !is_array($reply) || !is_string($reply['id_token'] ?? null)) {
            throw new SignulaException(self::errorName($reply['error'] ?? null), "SIGNula refused the sign-in (HTTP {$status})");
        }

        $claims = $this->verify($reply['id_token'], 'JWT', [$clientId]);
        if (!is_string($claims['nonce'] ?? null) || !hash_equals($nonce, $claims['nonce'])) {
            throw new SignulaException('nonce', 'The ID token belongs to a different sign-in');
        }
        $sub = self::text($claims['sub'] ?? null);
        if ($sub === null) {
            throw new SignulaException('token', 'The ID token names nobody');
        }

        return [
            'provider'       => $this->config['issuer'],
            'client_id'      => $clientId, // keep it with the session: see validateLogoutToken()
            'sub'            => $sub,
            'sid'            => self::text($claims['sid'] ?? null),
            // For showing on screen and pre-filling forms. Never for finding an account.
            'email'          => self::text($claims['email'] ?? null),
            'email_verified' => ($claims['email_verified'] ?? null) === true,
            'name'           => self::text($claims['name'] ?? null),
            'id_token'       => $reply['id_token'],
            'access_token'   => (string) ($reply['access_token'] ?? ''),
            'refresh_token'  => self::text($reply['refresh_token'] ?? null),
        ];
    }

    /**
     * Signature (RS256 only), type, issuer, audience and expiry of a token.
     *
     * @param string[] $audiences client IDs this token may be for
     */
    private function verify(#[\SensitiveParameter] string $token, string $type, array $audiences): array
    {
        $parts = explode('.', $token);
        $header = count($parts) === 3 ? json_decode((string) base64_decode(strtr($parts[0], '-_', '+/')), true) : null;
        if (!is_array($header) || ($header['alg'] ?? null) !== 'RS256') {
            throw new SignulaException('token', 'Not an RS256 token');
        }
        if (($header['typ'] ?? null) !== $type) {
            throw new SignulaException('token', 'Wrong kind of token');
        }
        $kid = self::text($header['kid'] ?? null);
        if ($kid === null || strlen($kid) > 200) {
            throw new SignulaException('token', 'The token names no key');
        }
        // An ID token only reaches us from SIGNula's own token address, so its
        // key id can be believed. A logout token can come from anybody.
        $key = $this->key($kid, $type === 'JWT');

        $previous = \Firebase\JWT\JWT::$leeway;
        \Firebase\JWT\JWT::$leeway = self::LEEWAY;
        try {
            $claims = (array) \Firebase\JWT\JWT::decode($token, $key); // signature, exp, nbf, iat
        } catch (\Throwable $e) {
            // The library's message can quote the token's contents, so it is dropped.
            throw new SignulaException('token', 'The token failed its signature or time check');
        } finally {
            \Firebase\JWT\JWT::$leeway = $previous;
        }

        if (!is_string($claims['iss'] ?? null) || $claims['iss'] !== $this->config['issuer']) {
            throw new SignulaException('token', 'Wrong issuer');
        }
        if (!is_string($claims['aud'] ?? null) || !in_array($claims['aud'], $audiences, true)) {
            throw new SignulaException('token', 'Meant for a different app');
        }
        // The library only checks "exp" when there is one.
        if (!is_int($claims['exp'] ?? null) || !is_int($claims['iat'] ?? null)) {
            throw new SignulaException('token', 'The token has no expiry or issue time');
        }

        return $claims;
    }

    /**
     * SIGNula's public key with this id. An id we have not seen means SIGNula
     * may have changed keys, so they are fetched again.
     *
     * For an id named by a logout token, not more than once a minute, or anybody
     * could make us fetch on every request by sending made-up ids. For an ID
     * token ($fromSignula) there is no such wait: nobody else can make those
     * up, and refusing one would waste the person's one-use code.
     *
     * One request fetches at a time, under a file lock. The others wait for it
     * and then read what it saved. A failed or empty answer never replaces the
     * keys we hold.
     */
    private function key(string $kid, bool $fromSignula): \Firebase\JWT\Key
    {
        $file = rtrim($this->config['cacheDir'], '/\\') . DIRECTORY_SEPARATOR
            . 'signula-keys-' . hash('sha256', $this->config['issuer']) . '.json';
        $started = microtime(true);
        $cache = self::load($file);

        if (!isset($cache['keys'][$kid]) || time() - $cache['fetched'] >= self::KEYS_FRESH) {
            $lock = $this->openLock($file . '.lock');
            // With a key that is still usable there is no need to wait.
            $usable = isset($cache['keys'][$kid]) && time() - $cache['fetched'] < self::KEYS_STALE;
            if (flock($lock, $usable ? LOCK_EX | LOCK_NB : LOCK_EX)) {
                $cache = $this->refresh($file, $kid, $fromSignula, $started);
            } elseif (!$usable) {
                // A waiting lock only fails when the disk cannot lock at all. Say
                // so: otherwise every sign-in reads as "no key matches".
                fclose($lock);
                throw new SignulaException('config', 'Cannot lock a file in cacheDir: use a folder on a disk that supports file locks');
            }
            fclose($lock); // also releases the lock
        }

        if (!isset($cache['keys'][$kid]) || time() - $cache['fetched'] >= self::KEYS_STALE) {
            throw new SignulaException('key', 'No current SIGNula key matches this token');
        }
        try {
            return \Firebase\JWT\JWK::parseKey($cache['keys'][$kid], 'RS256');
        } catch (\Throwable $e) {
            throw new SignulaException('key', 'SIGNula\'s key could not be read');
        }
    }

    /** Fetch the keys if that is due. Only call while holding the lock. */
    private function refresh(string $file, string $kid, bool $fromSignula, float $started): array
    {
        $cache = self::load($file); // somebody may have fetched while we waited
        $known = isset($cache['keys'][$kid]);
        $now = time();
        if (($known && $now - $cache['fetched'] < self::KEYS_FRESH) || $cache['tried'] >= $started) {
            return $cache; // nothing to do, or a fetch was made after we began
        }
        $wait = $cache['keys'] === [] ? self::REFETCH_WAIT_EMPTY : self::REFETCH_WAIT;
        if (!($fromSignula && !$known) && $now - $cache['tried'] < $wait) {
            return $cache;
        }

        $cache['tried'] = microtime(true);
        $this->save($file, $cache);
        try {
            [$status, $body] = $this->request($this->config['issuer'] . '/.well-known/jwks.json', null);
            $keys = $status === 200 ? self::usableKeys(json_decode($body, true)) : [];
        } catch (SignulaException $e) {
            $keys = [];
        }
        if ($keys !== []) {
            $cache['keys'] = $keys;
            $cache['fetched'] = $now;
            $this->save($file, $cache);
        }

        return $cache;
    }

    /** The saved keys. A missing or damaged file reads as "none". */
    private static function load(string $file): array
    {
        $data = json_decode((string) @file_get_contents($file), true);
        $data = is_array($data) ? $data : [];
        $keys = is_array($data['keys'] ?? null) ? array_values($data['keys']) : [];

        return [
            'keys'    => self::usableKeys(['keys' => $keys]),
            'fetched' => is_int($data['fetched'] ?? null) ? $data['fetched'] : 0,
            'tried'   => is_int($data['tried'] ?? null) || is_float($data['tried'] ?? null) ? $data['tried'] : 0,
        ];
    }

    /** @return resource */
    private function openLock(string $file)
    {
        $directory = dirname($file);
        if (!is_dir($directory)) {
            @mkdir($directory, 0700, true);
        }
        $handle = @fopen($file, 'c');
        if ($handle === false) {
            throw new SignulaException('config', 'cacheDir is not writable');
        }
        @chmod($file, 0600);

        return $handle;
    }

    /** Public RSA signing keys only, by key id */
    private static function usableKeys(mixed $set): array
    {
        $keys = [];
        foreach (is_array($set) && is_array($set['keys'] ?? null) ? $set['keys'] : [] as $key) {
            if (is_array($key) && ($key['kty'] ?? null) === 'RSA' && ($key['alg'] ?? 'RS256') === 'RS256'
                && ($key['use'] ?? 'sig') === 'sig' && !isset($key['d'])
                && is_string($key['kid'] ?? null) && is_string($key['n'] ?? null) && is_string($key['e'] ?? null)) {
                $keys[$key['kid']] = $key;
            }
        }

        return $keys;
    }

    private function save(string $file, array $cache): void
    {
        // Written aside and renamed, so a reader never sees half a file.
        // The folder is made by openLock(), which always runs first.
        $temporary = $file . '.' . bin2hex(random_bytes(6));
        if (@file_put_contents($temporary, json_encode($cache)) === false
            || !@chmod($temporary, 0600) || !@rename($temporary, $file)) {
            @unlink($temporary);
            throw new SignulaException('config', 'cacheDir is not writable');
        }
    }

    /**
     * GET ($fields null) or POST over https, certificate checked, no redirects.
     *
     * @return array{0:int,1:string}
     */
    private function request(string $url, #[\SensitiveParameter] ?array $fields): array
    {
        if (isset($this->config['transport'])) { // for tests only: it replaces the checks below
            return ($this->config['transport'])($url, $fields);
        }
        $body = '';
        $curl = curl_init($url);
        $options = [
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => 10,
            CURLOPT_HTTPHEADER     => ['Accept: application/json'],
            CURLOPT_WRITEFUNCTION  => static function ($handle, string $chunk) use (&$body): int {
                $body .= $chunk;
                return strlen($body) > self::MAX_REPLY ? 0 : strlen($chunk);
            },
        ];
        if ($fields !== null) {
            $options[CURLOPT_POSTFIELDS] = http_build_query($fields, '', '&');
        }
        curl_setopt_array($curl, $options);
        $ok = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if ($ok === false) {
            throw new SignulaException('network', 'Could not reach SIGNula');
        }

        return [$status, $body];
    }

    // -------------------------------------------- the remembered sign-in attempt

    private function store(array $tx): void
    {
        if ($this->config['storage'] === 'session') {
            $this->requireSession();
            $_SESSION['signula_tx'] = $tx;
            return;
        }
        $json = json_encode($tx);
        if ($json === false) { // e.g. a context cut in the middle of a character
            throw new SignulaException('bad_request', 'The context must be valid UTF-8 text');
        }
        $payload = self::b64($json);
        $this->cookie($payload . '.' . $this->mac($payload), $tx['e']);
    }

    /** Read the attempt and forget it */
    private function take(): ?array
    {
        if ($this->config['storage'] === 'session') {
            $this->requireSession();
            $tx = $_SESSION['signula_tx'] ?? null;
            unset($_SESSION['signula_tx']);
        } else {
            $value = $_COOKIE[self::COOKIE] ?? null;
            $this->cookie('', 1);
            unset($_COOKIE[self::COOKIE]);
            if (!is_string($value) || substr_count($value, '.') !== 1) {
                return null;
            }
            [$payload, $mac] = explode('.', $value);
            if (!hash_equals($this->mac($payload), $mac)) {
                return null;
            }
            $tx = json_decode((string) base64_decode(strtr($payload, '-_', '+/')), true);
        }
        if (!is_array($tx) || !is_int($tx['e'] ?? null) || $tx['e'] < time()) {
            return null;
        }
        foreach (['s', 'n', 'v', 'r', 'c'] as $name) {
            if (!is_string($tx[$name] ?? null)) {
                return null;
            }
        }

        return $tx;
    }

    private function mac(string $payload): string
    {
        // Bound to this app, so a cookie signed for another setup is refused.
        return self::b64(hash_hmac(
            'sha256',
            $this->config['issuer'] . "\n" . $this->config['clientId'] . "\n" . $payload,
            $this->config['cookieSecret'],
            true
        ));
    }

    private function cookie(string $value, int $expires): void
    {
        // Lax, not Strict: the browser must send it when it arrives back from SIGNula.
        $options = ['expires' => $expires, 'path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax'];
        if (isset($this->config['setCookie'])) { // for tests
            ($this->config['setCookie'])(self::COOKIE, $value, $options);
            return;
        }
        if (!setcookie(self::COOKIE, $value, $options)) {
            throw new SignulaException('config', 'Could not set a cookie: something was printed first');
        }
    }

    private function requireSession(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            throw new SignulaException('config', 'storage=session needs session_start() first');
        }
    }

    private function requireJwt(): void
    {
        $files = [
            'JWTExceptionWithPayloadInterface', 'BeforeValidException', 'ExpiredException',
            'SignatureInvalidException', 'Key', 'JWT', 'JWK',
        ];
        foreach ($files as $name) {
            // Your app may already load firebase/php-jwt; then use yours.
            $class = 'Firebase\\JWT\\' . $name;
            if (!class_exists($class) && !interface_exists($class)) {
                require_once __DIR__ . DIRECTORY_SEPARATOR . 'jwt' . DIRECTORY_SEPARATOR . $name . '.php';
            }
        }
    }

    private static function random(): string
    {
        return self::b64(random_bytes(32));
    }

    private static function b64(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    /** An OAuth error name, safe to show or log */
    private static function errorName(mixed $value): string
    {
        return is_string($value) && preg_match('/^[a-z_]{1,40}$/D', $value) === 1 ? $value : 'failed';
    }
}
