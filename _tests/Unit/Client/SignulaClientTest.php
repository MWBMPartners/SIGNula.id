<?php
/**
 * The client library for our own apps (clients/php/SignulaClient.php).
 *
 * SIGNula is faked here; _tests/e2e/client_library_e2e.py runs the same library
 * against a real one.
 *
 * @package SIGNula\Tests
 */

declare(strict_types=1);

use Firebase\JWT\JWT;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SignulaClientTest extends TestCase
{
    private const ISSUER = 'https://id.example';
    private static array $keys = [];

    private string $cache;
    private array $calls = [];
    private array $cookies = [];
    private array $jwks = [];
    private ?array $jwksReply = null;
    private array $tokenReply = [200, '{}'];

    public static function setUpBeforeClass(): void
    {
        // The server's copy of the JWT files first, as other tests load it and a
        // class cannot be declared twice. The test below keeps the copies equal.
        foreach (['JWTExceptionWithPayloadInterface', 'BeforeValidException', 'ExpiredException',
            'SignatureInvalidException', 'Key', 'JWT', 'JWK'] as $name) {
            require_once PROJECT_ROOT . "/web/_lib/jwt/src/{$name}.php";
        }
        require_once PROJECT_ROOT . '/clients/php/SignulaClient.php';
        foreach (['one', 'two'] as $kid) {
            $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
            openssl_pkey_export($key, $pem);
            $rsa = openssl_pkey_get_details($key)['rsa'];
            self::$keys[$kid] = [$pem, ['kty' => 'RSA', 'use' => 'sig', 'alg' => 'RS256', 'kid' => $kid,
                'n' => self::b64($rsa['n']), 'e' => self::b64($rsa['e'])]];
        }
    }

    protected function setUp(): void
    {
        $this->cache = sys_get_temp_dir() . '/signula_client_' . bin2hex(random_bytes(6));
        $this->calls = $this->cookies = [];
        $this->jwks = [self::$keys['one'][1]];
        $this->jwksReply = null;
        $this->tokenReply = [200, '{}'];
        $_COOKIE = [];
    }

    protected function tearDown(): void
    {
        foreach (glob($this->cache . '/*') ?: [] as $file) {
            unlink($file);
        }
        @rmdir($this->cache);
    }

    private function client(array $config = []): SignulaClient
    {
        return new SignulaClient($config + [
            'issuer' => self::ISSUER, 'clientId' => 'web-app', 'clientSecret' => 's3cret',
            'redirectUri' => 'https://app.example/cb', 'cookieSecret' => str_repeat('k', 32),
            'cacheDir' => $this->cache, 'postLogoutRedirectUri' => 'https://app.example/bye',
            'appClientId' => 'phone-app', 'appRedirectUris' => ['app.example.signin:/callback'],
            'appPostLogoutRedirectUri' => 'app.example.signin:/out',
            'transport' => function (string $url, ?array $fields): array {
                $this->calls[] = [$url, $fields];
                if (str_ends_with($url, '/jwks.json')) {
                    return $this->jwksReply ?? [200, json_encode(['keys' => $this->jwks])];
                }
                return $this->tokenReply;
            },
            'setCookie' => function (string $name, string $value, array $options): void {
                $this->cookies[] = [$name, $value, $options];
            },
        ]);
    }

    private static function b64(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /** Claims signed by SIGNula; a null value leaves that claim out */
    private function token(array $claims, string $type = 'JWT', string $kid = 'one', ?string $signer = null): string
    {
        $claims += ['iss' => self::ISSUER, 'aud' => 'web-app', 'sub' => 'person-1', 'iat' => time(), 'exp' => time() + 300];

        return JWT::encode(
            array_filter($claims, static fn ($v) => $v !== null),
            self::$keys[$signer ?? $kid][0],
            'RS256',
            $kid,
            ['typ' => $type]
        );
    }

    /** Start a sign-in and "be redirected": gives the query SIGNula was sent */
    private function start(SignulaClient $client, string $returnTo = '/', string $context = ''): array
    {
        parse_str(parse_url($client->startSignIn($returnTo, $context), PHP_URL_QUERY), $query);
        if ($this->cookies !== []) {
            $_COOKIE[SignulaClient::COOKIE] = end($this->cookies)[1];
        }

        return $query;
    }

    private function answer(array $claims, ?string $token = null): void
    {
        $this->tokenReply = [200, json_encode(['id_token' => $token ?? $this->token($claims), 'access_token' => 'a'])];
    }

    private function assertRefused(string $code, callable $action): void
    {
        try {
            $action();
        } catch (SignulaException $error) {
            $this->assertSame($code, $error->errorCode, $error->getMessage());
            return;
        }
        $this->fail("Accepted; expected refusal '{$code}'");
    }

    private function tokenCalls(): int
    {
        return count(array_filter($this->calls, static fn ($c) => str_ends_with($c[0], '/oauth/token')));
    }

    private function keyCalls(): int
    {
        return count(array_filter($this->calls, static fn ($c) => str_ends_with($c[0], '/jwks.json')));
    }

    // ------------------------------------------------------------------ copy

    public function testTheCopiedJwtFilesMatchTheServersCopy(): void
    {
        $names = static fn (string $dir) => array_map('basename', glob($dir . '/*'));
        $server = PROJECT_ROOT . '/web/_lib/jwt';
        $copy = PROJECT_ROOT . '/clients/php/jwt';
        $expected = array_merge($names($server . '/src'), ['LICENSE', 'VERSION']);
        sort($expected);
        $this->assertSame($expected, $names($copy));
        foreach ($expected as $name) {
            $original = is_file("{$server}/{$name}") ? "{$server}/{$name}" : "{$server}/src/{$name}";
            $this->assertFileEquals($original, "{$copy}/{$name}", "Copy {$name} into clients/php/jwt again");
        }
    }

    // --------------------------------------------------------------- sign-in

    public function testStartSendsPkceStateAndNonceAndSetsAProtectedCookie(): void
    {
        $query = $this->start($this->client(), '/songs?id=2');
        $this->assertSame('code', $query['response_type']);
        $this->assertSame('S256', $query['code_challenge_method']);
        $this->assertSame('https://app.example/cb', $query['redirect_uri']);
        $this->assertGreaterThanOrEqual(43, strlen($query['state']));
        $this->assertGreaterThanOrEqual(43, strlen($query['nonce']));
        $this->assertNotSame($query['state'], $query['nonce']);
        [$name, $value, $options] = $this->cookies[0];
        $this->assertSame('__Host-signula_tx', $name);
        $this->assertTrue($options['secure'] && $options['httponly']);
        $this->assertSame(['Lax', '/'], [$options['samesite'], $options['path']]);
        $this->assertLessThanOrEqual(time() + 600, $options['expires']);
        $tx = json_decode(base64_decode(strtr(explode('.', $value)[0], '-_', '+/')), true);
        $this->assertSame(self::b64(hash('sha256', $tx['v'], true)), $query['code_challenge']);
    }

    public function testEveryAttemptHasItsOwnStateNonceAndVerifier(): void
    {
        $client = $this->client();
        $first = $this->start($client);
        $second = $this->start($client);
        foreach (['state', 'nonce', 'code_challenge'] as $name) {
            $this->assertNotSame($first[$name], $second[$name], $name);
        }
    }

    public function testReturnExchangesTheCodeAndNamesThePerson(): void
    {
        $client = $this->client();
        $query = $this->start($client, '/songs', 'note');
        $this->answer(['nonce' => $query['nonce'], 'sid' => 'sid-1', 'email' => 'a@b.example', 'email_verified' => true]);
        $result = $client->handleReturn(['code' => 'abc', 'state' => $query['state']]);
        $this->assertSame(
            [self::ISSUER, 'person-1', 'sid-1', '/songs', 'note', true],
            [$result['provider'], $result['sub'], $result['sid'], $result['returnTo'], $result['context'], $result['email_verified']]
        );
        $this->assertSame('web-app', $result['client_id']);
        [$url, $fields] = $this->calls[0];
        $this->assertSame(self::ISSUER . '/oauth/token', $url);
        $this->assertSame('s3cret', $fields['client_secret']);
        $this->assertSame(self::b64(hash('sha256', $fields['code_verifier'], true)), $query['code_challenge']);
    }

    public function testAnAttemptWorksOnce(): void
    {
        $client = $this->client();
        $query = $this->start($client);
        $this->answer(['nonce' => $query['nonce']]);
        $client->handleReturn(['code' => 'abc', 'state' => $query['state']]);
        $this->assertSame('', end($this->cookies)[1], 'the cookie is cleared');
        $this->assertRefused('no_attempt', fn () => $client->handleReturn(['code' => 'abc', 'state' => $query['state']]));
    }

    public static function badStates(): array
    {
        return ['wrong' => ['nope'], 'empty' => [''], 'array' => [['x']], 'missing' => [null]];
    }

    #[DataProvider('badStates')]
    public function testAWrongStateStopsBeforeAnythingIsSent(mixed $state): void
    {
        $client = $this->client();
        $this->start($client);
        $this->assertRefused('state', fn () => $client->handleReturn(['code' => 'abc', 'state' => $state]));
        $this->assertSame([], $this->calls);
    }

    public function testAForgedExpiredOrForeignCookieIsRefused(): void
    {
        $client = $this->client();
        $query = $this->start($client);
        $good = $_COOKIE[SignulaClient::COOKIE];
        $back = fn () => $client->handleReturn(['code' => 'abc', 'state' => $query['state']]);
        [$payload, $mac] = explode('.', $good);
        $data = json_decode(base64_decode(strtr($payload, '-_', '+/')), true);

        $_COOKIE[SignulaClient::COOKIE] = self::b64(json_encode(['r' => '/evil'] + $data)) . '.' . $mac;
        $this->assertRefused('no_attempt', $back);

        // Correctly signed, but out of date
        $old = self::b64(json_encode(['e' => time() - 1] + $data));
        $key = self::ISSUER . "\nweb-app\n" . $old;
        $_COOKIE[SignulaClient::COOKIE] = $old . '.' . self::b64(hash_hmac('sha256', $key, str_repeat('k', 32), true));
        $this->assertRefused('no_attempt', $back);

        // Signed for another app sharing the same secret
        $_COOKIE[SignulaClient::COOKIE] = $good;
        $other = $this->client(['clientId' => 'other-app']);
        $this->assertRefused('no_attempt', fn () => $other->handleReturn(['code' => 'abc', 'state' => $query['state']]));
        $this->assertSame([], $this->calls);
    }

    public function testSignulasRefusalIsReportedOnlyWithTheRightState(): void
    {
        $client = $this->client();
        $query = $this->start($client);
        $this->assertRefused('access_denied', fn () => $client->handleReturn(['error' => 'access_denied', 'state' => $query['state']]));
        $query = $this->start($client);
        $this->assertRefused('state', fn () => $client->handleReturn(['error' => 'access_denied', 'state' => 'x']));
    }

    public static function badIdTokens(): array
    {
        return [
            'another nonce' => [['nonce' => 'other'], 'nonce'],
            'no nonce' => [['nonce' => null], 'nonce'],
            'another issuer' => [['iss' => 'https://evil.example'], 'token'],
            'another app' => [['aud' => 'someone-else'], 'token'],
            'the phone app' => [['aud' => 'phone-app'], 'token'],
            'a list of apps' => [['aud' => ['web-app', 'x']], 'token'],
            'expired' => [['exp' => -90], 'token'],
            'not yet valid' => [['nbf' => +90], 'token'],
            'no expiry' => [['exp' => null], 'token'],
            'no issue time' => [['iat' => null], 'token'],
            'nobody' => [['sub' => null], 'token'],
        ];
    }

    #[DataProvider('badIdTokens')]
    public function testABadIdTokenIsRefused(array $claims, string $code): void
    {
        foreach (['exp', 'nbf'] as $time) {
            if (isset($claims[$time])) {
                $claims[$time] += time();
            }
        }
        $client = $this->client();
        $query = $this->start($client);
        $this->answer($claims + ['nonce' => $query['nonce']]);
        $this->assertRefused($code, fn () => $client->handleReturn(['code' => 'abc', 'state' => $query['state']]));
    }

    public function testClocksMayDifferByAMinute(): void
    {
        $client = $this->client();
        $query = $this->start($client);
        $this->answer(['nonce' => $query['nonce'], 'exp' => time() - 30, 'iat' => time() + 30]);
        $this->assertSame('person-1', $client->handleReturn(['code' => 'abc', 'state' => $query['state']])['sub']);
    }

    public static function forgeries(): array
    {
        return [['unsigned'], ['shared-secret'], ['wrong key'], ['wrong type'], ['no key id'], ['changed']];
    }

    #[DataProvider('forgeries')]
    public function testOnlyAProperlySignedRs256IdTokenIsAccepted(string $kind): void
    {
        $client = $this->client();
        $query = $this->start($client);
        $claims = ['nonce' => $query['nonce'], 'iss' => self::ISSUER, 'aud' => 'web-app', 'sub' => 'victim',
            'iat' => time(), 'exp' => time() + 60];
        $head = static fn (array $h) => self::b64(json_encode($h)) . '.' . self::b64(json_encode($claims)) . '.';
        $token = match ($kind) {
            'unsigned' => $head(['alg' => 'none', 'typ' => 'JWT', 'kid' => 'one']),
            'shared-secret' => JWT::encode($claims, self::$keys['one'][1]['n'], 'HS256', 'one'),
            'wrong key' => $this->token($claims, 'JWT', 'one', 'two'),
            'wrong type' => $this->token($claims, 'at+jwt'),
            'no key id' => JWT::encode($claims, self::$keys['one'][0], 'RS256'),
            'changed' => preg_replace('/\.[^.]+\./', '.' . self::b64(json_encode(['sub' => 'x'] + $claims)) . '.', $this->token($claims)),
        };
        $this->answer([], $token);
        $this->assertRefused('token', fn () => $client->handleReturn(['code' => 'abc', 'state' => $query['state']]));
    }

    public function testATokenEndpointRefusalIsReported(): void
    {
        $client = $this->client();
        $query = $this->start($client);
        $this->tokenReply = [400, '{"error":"invalid_grant"}'];
        $this->assertRefused('invalid_grant', fn () => $client->handleReturn(['code' => 'abc', 'state' => $query['state']]));
        $query = $this->start($client);
        $this->tokenReply = [302, '{"id_token":"' . $this->token(['nonce' => $query['nonce']]) . '"}'];
        $this->assertRefused('failed', fn () => $client->handleReturn(['code' => 'abc', 'state' => $query['state']]));
    }

    public function testSessionStorageWorksWithoutOurCookie(): void
    {
        $this->assertSame(PHP_SESSION_ACTIVE, session_status(), 'the bootstrap starts one');
        $client = $this->client(['storage' => 'session']);
        $query = $this->start($client);
        $this->assertSame([], $this->cookies);
        $this->answer(['nonce' => $query['nonce']]);
        $this->assertSame('person-1', $client->handleReturn(['code' => 'abc', 'state' => $query['state']])['sub']);
        $this->assertRefused('no_attempt', fn () => $client->handleReturn(['code' => 'abc', 'state' => $query['state']]));
    }

    // ------------------------------------------------------------ return path

    public static function paths(): array
    {
        return [
            ['/', '/'], ['/a?b=1#c', '/a?b=1#c'], ["/\xff", '/'], ["/caf\u{e9}", "/caf\u{e9}"], ['//evil.example', '/'], ['https://evil.example', '/'],
            ['/\\evil.example', '/'], ["/\t/evil.example", '/'], ["/a\r\nX: y", '/'], ['evil', '/'], ['', '/'],
            [null, '/'], [['/a'], '/'], ["/a\n", '/'],
        ];
    }

    #[DataProvider('paths')]
    public function testOnlyAPathOnThisSiteIsKept(mixed $given, string $expected): void
    {
        $this->assertSame($expected, SignulaClient::safeReturnPath($given));
    }

    public function testStartNeverStoresAnotherSiteToReturnTo(): void
    {
        $this->start($this->client(), '//evil.example');
        $tx = json_decode(base64_decode(strtr(explode('.', $_COOKIE[SignulaClient::COOKIE])[0], '-_', '+/')), true);
        $this->assertSame('/', $tx['r']);
    }

    public function testReturnCleansThePathAgain(): void
    {
        $client = $this->client(['storage' => 'session']);
        $query = $this->start($client);
        $_SESSION['signula_tx']['r'] = '//evil.example';
        $this->answer(['nonce' => $query['nonce']]);
        $this->assertSame('/', $client->handleReturn(['code' => 'abc', 'state' => $query['state']])['returnTo']);
    }

    // ------------------------------------------------------------------- keys

    private function signIn(SignulaClient $client, string $kid = 'one'): string
    {
        $query = $this->start($client);
        $this->answer([], $this->token(['nonce' => $query['nonce']], 'JWT', $kid));

        return $client->handleReturn(['code' => 'abc', 'state' => $query['state']])['sub'];
    }

    private function cacheFile(): string
    {
        return glob($this->cache . '/*.json')[0];
    }

    private function ageCache(int $tried, int $fetched): void
    {
        $data = json_decode(file_get_contents($this->cacheFile()), true);
        $data['tried'] = time() - $tried;
        $data['fetched'] = time() - $fetched;
        file_put_contents($this->cacheFile(), json_encode($data));
    }

    public function testKeysAreFetchedOnceThenReused(): void
    {
        $this->signIn($this->client());
        $this->signIn($this->client());
        $this->assertSame(1, $this->keyCalls());
    }

    /** A logout token, which anybody could send us, naming key $kid */
    private function notice(string $kid = 'one'): array
    {
        return $this->client()->validateLogoutToken($this->token($this->logoutClaims(), 'logout+jwt', $kid));
    }

    public function testAnUnknownKeyIdInALogoutTokenRefetchesButNotAgainStraightAway(): void
    {
        $this->notice();
        $this->jwks = [self::$keys['two'][1]];
        $this->ageCache(61, 100);
        $this->assertSame('person-1', $this->notice('two')['sub']);
        $this->assertSame(2, $this->keyCalls());
        // Made-up ids must not make us fetch again within a minute
        for ($i = 0; $i < 3; $i++) {
            $this->assertRefused('key', fn () => $this->notice('one'));
        }
        $this->assertSame(2, $this->keyCalls());
    }

    public function testASignInRightAfterAKeyChangeIsNotRefused(): void
    {
        $this->notice(); // fetched just now
        $this->jwks = [self::$keys['two'][1]];
        $this->assertSame('person-1', $this->signIn($this->client(), 'two'));
        $this->assertSame(2, $this->keyCalls());
    }

    public static function parallelRequests(): array
    {
        return ['sign-ins' => ['signin'], 'logout tokens' => ['logout']];
    }

    /** Two processes, no keys saved yet, and SIGNula slow to give them */
    #[DataProvider('parallelRequests')]
    public function testARequestArrivingDuringAKeyFetchWaitsForIt(string $mode): void
    {
        mkdir($this->cache, 0700);
        $claims = $mode === 'logout' ? $this->logoutClaims() : ['aud' => 'phone-app', 'nonce' => str_repeat('n', 22)];
        file_put_contents($this->cache . '/input', json_encode([
            'jwks'  => ['keys' => $this->jwks],
            'token' => $this->token($claims, $mode === 'logout' ? 'logout+jwt' : 'JWT'),
        ]));
        file_put_contents($this->cache . '/child.php', <<<'PHP'
            <?php
            [, $library, $folder, $mode] = $argv;
            require $library;
            $input = json_decode(file_get_contents($folder . '/input'), true);
            $client = new SignulaClient([
                'issuer' => 'https://id.example', 'clientId' => 'web-app', 'redirectUri' => 'https://app.example/cb',
                'cookieSecret' => str_repeat('k', 32), 'cacheDir' => $folder, 'appClientId' => 'phone-app',
                'appRedirectUris' => ['a.b:/c'],
                'transport' => static function (string $url) use ($input, $folder): array {
                    if (!str_ends_with($url, '/jwks.json')) {
                        return [200, json_encode(['id_token' => $input['token']])];
                    }
                    file_put_contents($folder . '/fetches', "x", FILE_APPEND);
                    usleep(1500000);
                    return [200, json_encode($input['jwks'])];
                },
            ]);
            try {
                $mode === 'logout' ? $client->validateLogoutToken($input['token'])
                    : $client->exchangeAppCode('c', str_repeat('v', 43), str_repeat('n', 22));
                echo 'ok';
            } catch (SignulaException $e) {
                echo $e->errorCode;
            }
            PHP);
        $run = function () use ($mode) {
            $process = proc_open([PHP_BINARY, $this->cache . '/child.php',
                PROJECT_ROOT . '/clients/php/SignulaClient.php', $this->cache, $mode], [1 => ['pipe', 'w']], $pipes);
            return [$process, $pipes[1]];
        };
        $first = $run();
        for ($i = 0; $i < 500 && !is_file($this->cache . '/fetches'); $i++) {
            usleep(10000); // until the first is inside its fetch
        }
        $second = $run();
        foreach ([$first, $second] as [$process, $pipe]) {
            $this->assertSame('ok', stream_get_contents($pipe));
            proc_close($process);
        }
        $this->assertSame('x', file_get_contents($this->cache . '/fetches'), 'fetched once');
    }

    public function testADamagedKeyFileIsFetchedAgain(): void
    {
        $this->signIn($this->client());
        foreach (['{"keys":"x","fetched":"y","tried":[]}', '{"keys":{"one":5},"fetched":9999999999}', 'rubbish'] as $damage) {
            file_put_contents($this->cacheFile(), $damage);
            $this->assertSame('person-1', $this->signIn($this->client()), $damage);
        }
    }

    public function testKeyFilesAreReadableOnlyByTheirOwner(): void
    {
        $previous = umask(0002);
        try {
            $this->signIn($this->client());
        } finally {
            umask($previous);
        }
        clearstatcache();
        foreach (glob($this->cache . '/*') as $file) {
            $this->assertSame(0600, fileperms($file) & 0777, basename($file));
        }
    }

    public function testAnEmptyOrFailedKeyListIsNeverKept(): void
    {
        $this->signIn($this->client());
        foreach ([[200, '{"keys":[]}'], [503, '{"keys":[]}'], [200, 'rubbish']] as $reply) {
            $this->ageCache(61, 4000); // due for a refresh
            $this->jwksReply = $reply;
            $this->assertSame('person-1', $this->signIn($this->client()), 'the keys held are still used');
            $this->assertArrayHasKey('one', json_decode(file_get_contents($this->cacheFile()), true)['keys']);
        }
    }

    public function testNoKeysAtAllIsRetriedAfterAShortWait(): void
    {
        $this->jwksReply = [200, '{"keys":[]}'];
        $this->assertRefused('key', fn () => $this->notice());
        $this->assertRefused('key', fn () => $this->notice());
        $this->assertSame(1, $this->keyCalls());
        $this->jwksReply = null;
        $this->ageCache(6, 100);
        $this->assertSame('person-1', $this->notice()['sub']);
    }

    public function testKeysADayOldAreNotUsed(): void
    {
        $this->signIn($this->client());
        $this->jwksReply = [500, ''];
        $this->ageCache(61, 90000);
        $this->assertRefused('key', fn () => $this->signIn($this->client()));
    }

    public function testOnlyPublicRsaSigningKeysAreTaken(): void
    {
        $this->jwks = [['d' => 'x'] + self::$keys['one'][1]];
        $this->assertRefused('key', fn () => $this->signIn($this->client()));
    }

    public function testAnUnusableCacheFolderIsAnError(): void
    {
        touch($blocker = $this->cache . '_file');
        try {
            $this->assertRefused('config', fn () => $this->signIn($this->client(['cacheDir' => $blocker . '/x'])));
        } finally {
            unlink($blocker);
        }
    }

    public function testADiskThatCannotLockFilesSaysSo(): void
    {
        stream_wrapper_register('nolock', NoLockDisk::class);
        try {
            $this->assertRefused('config', fn () => $this->signIn($this->client(['cacheDir' => 'nolock://cache'])));
            $this->assertSame(0, $this->keyCalls());
        } finally {
            stream_wrapper_unregister('nolock');
        }
    }

    // ------------------------------------------------------------- phone app

    public function testAPhoneCodeIsExchangedForThePhoneClientWithoutASecret(): void
    {
        $nonce = str_repeat('n', 22);
        $this->answer(['aud' => 'phone-app', 'nonce' => $nonce]);
        $result = $this->client()->exchangeAppCode('abc', str_repeat('v', 43), $nonce);
        $this->assertSame('person-1', $result['sub']);
        $fields = $this->calls[0][1];
        $this->assertSame(['phone-app', 'app.example.signin:/callback'], [$fields['client_id'], $fields['redirect_uri']]);
        $this->assertArrayNotHasKey('client_secret', $fields);
    }

    public function testAPhoneExchangeChecksTheNonceAndAudience(): void
    {
        $nonce = str_repeat('n', 22);
        $this->answer(['aud' => 'phone-app', 'nonce' => str_repeat('o', 22)]);
        $this->assertRefused('nonce', fn () => $this->client()->exchangeAppCode('abc', str_repeat('v', 43), $nonce));
        $this->answer(['aud' => 'web-app', 'nonce' => $nonce]);
        $this->assertRefused('token', fn () => $this->client()->exchangeAppCode('abc', str_repeat('v', 43), $nonce));
    }

    public static function badAppRequests(): array
    {
        $v = str_repeat('v', 43);
        $n = str_repeat('n', 22);

        return [
            'no code' => ['', $v, $n, null],
            'short verifier' => ['c', str_repeat('v', 42), $n, null],
            'odd verifier' => ['c', str_repeat('v', 42) . ' ', $n, null],
            'no nonce' => ['c', $v, '', null],
            'short nonce' => ['c', $v, 'abc', null],
            'unknown return address' => ['c', $v, $n, 'evil.app:/callback'],
        ];
    }

    #[DataProvider('badAppRequests')]
    public function testAnIncompletePhoneSignInIsRefusedBeforeSending(string $code, string $verifier, string $nonce, ?string $uri): void
    {
        $this->assertRefused('bad_request', fn () => $this->client()->exchangeAppCode($code, $verifier, $nonce, $uri));
        $this->assertSame([], $this->calls);
    }

    // ---------------------------------------------------------------- logout

    private function logoutClaims(array $claims = []): array
    {
        return $claims + [
            'events' => ['http://schemas.openid.net/event/backchannel-logout' => new stdClass()],
            'sid' => 'sid-1', 'jti' => 'j1',
        ];
    }

    public function testALogoutTokenForEitherClientIsRead(): void
    {
        $notice = $this->client()->validateLogoutToken($this->token($this->logoutClaims(), 'logout+jwt'));
        $this->assertSame(
            [self::ISSUER, 'person-1', 'sid-1', 'j1', 'web-app'],
            [$notice['provider'], $notice['sub'], $notice['sid'], $notice['jti'], $notice['clientId']]
        );
        $phone = $this->token($this->logoutClaims(['aud' => 'phone-app', 'sid' => null]), 'logout+jwt');
        $this->assertNull($this->client()->validateLogoutToken($phone)['sid']);
    }

    public function testADeletedAccountIsReported(): void
    {
        $this->assertFalse($this->client()->validateLogoutToken($this->token($this->logoutClaims(), 'logout+jwt'))['accountDeleted']);
        $events = $this->logoutClaims()['events']
            + ['https://schemas.openid.net/secevent/risc/event-type/account-purged' => new stdClass()];
        $notice = $this->client()->validateLogoutToken($this->token($this->logoutClaims(['events' => $events, 'sid' => null]), 'logout+jwt'));
        $this->assertTrue($notice['accountDeleted']);
        $this->assertSame('person-1', $notice['sub']);
    }

    public static function badLogoutTokens(): array
    {
        return [
            'an ID token type' => [[], 'JWT'],
            'no events' => [['events' => null], 'logout+jwt'],
            'another event' => [['events' => ['x' => new stdClass()]], 'logout+jwt'],
            'has a nonce' => [['nonce' => 'n'], 'logout+jwt'],
            'another app' => [['aud' => 'someone-else'], 'logout+jwt'],
            'another issuer' => [['iss' => 'https://evil.example'], 'logout+jwt'],
            'expired' => [['exp' => 1], 'logout+jwt'],
            'no expiry' => [['exp' => null], 'logout+jwt'],
            'no jti' => [['jti' => null], 'logout+jwt'],
            'nobody' => [['sub' => null, 'sid' => null], 'logout+jwt'],
            'sid not text' => [['sid' => 5], 'logout+jwt'],
            'sub not text' => [['sub' => ['x']], 'logout+jwt'],
        ];
    }

    #[DataProvider('badLogoutTokens')]
    public function testABadLogoutTokenIsRefused(array $claims, string $type): void
    {
        $token = $this->token($this->logoutClaims($claims), $type);
        $this->assertRefused('token', fn () => $this->client()->validateLogoutToken($token));
    }

    // -------------------------------------------------------- sign-out, config

    public function testSignOutAddresses(): void
    {
        parse_str(parse_url($this->client()->signOutUrl('the.id.token', 's'), PHP_URL_QUERY), $web);
        $this->assertSame(['client_id' => 'web-app', 'id_token_hint' => 'the.id.token',
            'post_logout_redirect_uri' => 'https://app.example/bye', 'state' => 's'], $web);
        $phone = $this->client()->signOutUrl(null, null, true);
        $this->assertStringStartsWith(self::ISSUER . '/oauth/logout?', $phone);
        parse_str(parse_url($phone, PHP_URL_QUERY), $query);
        $this->assertSame(['client_id' => 'phone-app', 'post_logout_redirect_uri' => 'app.example.signin:/out'], $query);
    }

    public static function badConfig(): array
    {
        return [
            'http' => [['issuer' => 'http://id.example']],
            'with a user' => [['issuer' => 'https://a@id.example']],
            'with a query' => [['issuer' => 'https://id.example?x=1']],
            'short secret' => [['cookieSecret' => 'short']],
            'no cache' => [['cacheDir' => '']],
        ];
    }

    #[DataProvider('badConfig')]
    public function testAnUnsafeSetupIsRefused(array $config): void
    {
        $this->assertRefused('config', fn () => $this->client($config));
    }
}

/** A disk on which files can be opened but never locked */
final class NoLockDisk
{
    public $context;

    public function url_stat(): array
    {
        return ['mode' => 0040700]; // any path is a folder
    }

    public function stream_open(): bool
    {
        return true;
    }

    public function stream_lock(): bool
    {
        return false;
    }

    public function stream_metadata(): bool
    {
        return true;
    }

    public function stream_read(): string
    {
        return '';
    }

    public function stream_eof(): bool
    {
        return true;
    }

    public function stream_close(): void
    {
    }
}
