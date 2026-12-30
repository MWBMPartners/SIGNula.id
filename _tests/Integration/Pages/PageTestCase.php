<?php
/**
 * ============================================================================
 * 🧪 Base class: drive the real pages over HTTP
 * ============================================================================
 *
 * Copies web/ to a temporary folder, serves the copy with `php -S` against the
 * test database and lets a test act as one or more browsers. The copy means a
 * test may add a stand-in file (a fake sign-in provider) without touching the
 * source tree, and nothing the pages write lands in the repository.
 *
 * Needs ENCRYPTION_KEY to be set in the environment, like the other tests that
 * store secrets.
 *
 * @package SIGNula\Tests\Integration\Pages
 */

namespace SIGNula\Tests\Integration\Pages;

use SIGNula\Tests\DatabaseTestCase;

requireSource('_config/database.php');
requireSource('private_html/security/SecurityUtils.php');
requireSource('private_html/security/TOTP.php');

abstract class PageTestCase extends DatabaseTestCase
{
    // The server is another process, so the rows must really be committed
    protected bool $useTransactions = false;

    protected array $truncateTables = [
        'tblUsers', 'tblUserMFA', 'tblUserSessions', 'tblVerificationTokens', 'tblRateLimits',
        'tblMFAAttempts', 'tblOAuthAccounts', 'tblWebAuthnCredentials', 'tblWebAuthnChallenges',
        'tblPasswordlessTokens', 'tblPasswordHistory', 'tblActivityLog', 'tblRefreshTokens',
    ];

    protected const PASSWORD = 'Right-Passphrase-41!';

    protected static string $web = '';
    /** Extra `php -d` options for the test web server */
    protected const PHP_OPTIONS = [];
    protected static string $base = '';
    private static $server = null;

    /** @var array<string, array<string,string>> cookies per browser */
    protected array $cookies = [];

    /** @var array<string, array{0: ?string}> settings to put back */
    private array $settingsBefore = [];

    public static function setUpBeforeClass(): void
    {
        self::$web = sys_get_temp_dir() . '/signula_pages_' . bin2hex(random_bytes(6));
        self::copyTree(PROJECT_ROOT . '/web', self::$web);

        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr(stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);
        self::$base = "http://127.0.0.1:{$port}";

        $env = getenv();
        $env['SIGNULA_TEST_WEB'] = self::$web;
        $env['ENVIRONMENT'] = 'development';
        $env['DB_PORT'] = getenv('DB_PORT') ?: (ini_get('mysqli.default_port') ?: '3306');
        $env['ENCRYPTION_KEY'] = ENCRYPTION_KEY;

        self::$server = proc_open(
            array_merge(
                [PHP_BINARY, '-d', 'sendmail_path=/bin/true'],
                array_merge([], ...array_map(static fn (string $o): array => ['-d', $o], static::PHP_OPTIONS)),
                ['-S', "127.0.0.1:{$port}", PROJECT_ROOT . '/_tests/Fixtures/page_router.php']
            ),
            [1 => ['file', self::$web . '/server.log', 'a'], 2 => ['file', self::$web . '/server.log', 'a']],
            $pipes,
            self::$web . '/public_html',
            $env
        );

        for ($i = 0; $i < 100; $i++) {
            if ($socket = @fsockopen('127.0.0.1', $port)) {
                fclose($socket);
                return;
            }
            usleep(50000);
        }
        self::fail('The test web server did not start');
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$server) {
            proc_terminate(self::$server);
            proc_close(self::$server);
            self::$server = null;
        }
        if (self::$web !== '') {
            exec('rm -rf ' . escapeshellarg(self::$web));
        }
    }

    private static function copyTree(string $from, string $to): void
    {
        mkdir($to, 0700, true);
        foreach (scandir($from) as $name) {
            // _private holds keys and logs; the copy starts without any
            if ($name === '.' || $name === '..' || $name === '_private') {
                continue;
            }
            is_dir("{$from}/{$name}")
                ? self::copyTree("{$from}/{$name}", "{$to}/{$name}")
                : copy("{$from}/{$name}", "{$to}/{$name}");
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->cookies = [];
    }

    protected function tearDown(): void
    {
        foreach ($this->settingsBefore as $key => [$value]) {
            if ($value === null) {
                $this->sql("DELETE FROM tblSettings WHERE settingKey = ?", [$key]);
            } else {
                $this->sql("UPDATE tblSettings SET settingValue = ? WHERE settingKey = ?", [$value, $key]);
            }
        }
        $this->settingsBefore = [];
        parent::tearDown();
    }

    // ------------------------------------------------------------------ data

    protected function sql(string $query, array $params = []): ?array
    {
        $statement = $this->db->prepare($query);
        $statement->execute($params);
        $result = $statement->get_result();
        return $result ? $result->fetch_all(MYSQLI_ASSOC) : null;
    }

    protected function value(string $query, array $params = []): mixed
    {
        $rows = $this->sql($query, $params);
        return $rows ? array_values($rows[0])[0] : null;
    }

    /** Add the stand-in provider 'fakeidp' to the allowed list, in the served copy only */
    protected static function allowFakeProvider(): void
    {
        $file = self::$web . '/private_html/auth/Auth.php';
        $source = (string) file_get_contents($file);
        $changed = str_replace("SIGN_IN_PROVIDERS = ['google',", "SIGN_IN_PROVIDERS = ['fakeidp', 'google',", $source);
        self::assertNotSame($source, $changed, 'the provider list was not found');
        file_put_contents($file, $changed);
    }

    /** Set a sign-in provider up and switch it on, for this test only */
    protected function switchOnProvider(string $provider): void
    {
        $this->setting("oauth.{$provider}.client_id", 'id');
        $this->setting("oauth.{$provider}.client_secret", 'secret');
        $this->setting("oauth.{$provider}.enabled", '1');
    }

    /** Change a setting for this test only (stored as written) */
    protected function setting(string $key, string $value): void
    {
        if (!array_key_exists($key, $this->settingsBefore)) {
            $this->settingsBefore[$key] = [$this->value(
                "SELECT settingValue FROM tblSettings WHERE settingKey = ?", [$key])];
        }
        $this->sql(
            "INSERT INTO tblSettings (settingKey, settingValue, settingType, settingCategory, isSensitive)
             VALUES (?, ?, 'string', 'test', 0) ON DUPLICATE KEY UPDATE settingValue = VALUES(settingValue)",
            [$key, $value]
        );
    }

    protected function user(array $extra = [], string $password = self::PASSWORD): array
    {
        return $this->createTestUser(array_merge(
            ['passwordHash' => $password === '' ? null : \SecurityUtils::hashPassword($password)],
            $extra
        ));
    }

    /** Give the account a working authenticator; returns its secret */
    protected function enrolTotp(int $userID): string
    {
        $secret = \TOTP::generateSecret();
        $this->insertRecord('tblUserMFA', [
            'userID' => $userID, 'mfaType' => 'totp', 'mfaEnabled' => 1,
            'mfaSecret' => \SecurityUtils::encrypt($secret), 'isVerified' => 1,
        ]);
        return $secret;
    }

    protected function activeTotpSecret(int $userID): ?string
    {
        $stored = $this->value("SELECT mfaSecret FROM tblUserMFA WHERE userID = ? AND mfaType = 'totp'
            AND mfaEnabled = 1 AND isVerified = 1", [$userID]);
        return $stored === null ? null : \SecurityUtils::decrypt($stored);
    }

    // --------------------------------------------------------------- browser

    /** @return array{status:int, body:string, location:string} */
    protected function http(
        string $method,
        string $path,
        array|string|null $body = null,
        array $headers = [],
        string $browser = 'one'
    ): array {
        $location = '';
        $curl = curl_init(self::$base . $path);
        curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_USERAGENT => 'page-test',
            CURLOPT_HEADERFUNCTION => function ($handle, string $line) use (&$location, $browser): int {
                if (preg_match('/^Set-Cookie:\s*([^=]+)=([^;]*)/i', $line, $m)) {
                    $this->cookies[$browser][$m[1]] = $m[2];
                }
                if (preg_match('/^Location:\s*(\S+)/i', $line, $m)) {
                    $location = $m[1];
                }
                return strlen($line);
            },
        ]);
        if (!empty($this->cookies[$browser])) {
            curl_setopt($curl, CURLOPT_COOKIE, implode('; ', array_map(
                static fn ($k, $v) => "{$k}={$v}",
                array_keys($this->cookies[$browser]),
                $this->cookies[$browser]
            )));
        }
        if ($body !== null) {
            curl_setopt($curl, CURLOPT_POSTFIELDS, is_array($body) ? http_build_query($body) : $body);
        }
        $response = curl_exec($curl);
        $this->assertNotFalse($response, "{$method} {$path}: " . curl_error($curl));

        return ['status' => curl_getinfo($curl, CURLINFO_RESPONSE_CODE), 'body' => $response, 'location' => $location];
    }

    protected function login(int $userID, string $browser = 'one'): void
    {
        $this->assertSame('ok', $this->http('GET', "/__login?uid={$userID}", browser: $browser)['body']);
    }

    protected function session(string $browser = 'one'): array
    {
        return json_decode($this->http('GET', '/__session', browser: $browser)['body'], true) ?? [];
    }

    /** Is this browser still signed in, as the site sees it? */
    protected function signedIn(string $browser = 'one'): bool
    {
        return $this->http('GET', '/dashboard', browser: $browser)['status'] === 200;
    }

    /** Submit a form of a page, with the session's form token */
    protected function post(string $path, array $fields, string $browser = 'one'): array
    {
        $token = $this->http('GET', '/__csrf', browser: $browser)['body'];
        return $this->http('POST', $path, $fields + ['csrf_token' => $token], browser: $browser);
    }

    /**
     * The value the pay button carries: how to pay, and the fingerprint of the
     * words beside it. Worked out by the served copy itself
     */
    protected function payValue(string $slug, string $provider, bool $renews, string $code = '', string $cycle = 'monthly'): string
    {
        $file = self::$web . '/public_html/terms_driver.php';
        if (!is_file($file)) {
            file_put_contents($file, <<<'PHP'
<?php
require_once dirname(__DIR__) . '/_config/config.php';
require_once SIGNULA_ROOT . '/private_html/payments/CheckoutTerms.php';
$terms = CheckoutTerms::build(PaymentManager::getTier($_GET['tier']), $_GET['cycle'], $_GET['renew'] === '1',
    $_GET['provider'], $_GET['code']);
echo $_GET['provider'] . ':' . $terms['token'];
PHP);
        }
        return $this->http('GET', '/terms_driver?' . http_build_query(['tier' => $slug, 'cycle' => $cycle,
            'renew' => $renews ? '1' : '0', 'provider' => $provider, 'code' => $code]), browser: 'terms')['body'];
    }

    /** Call the REST API with this browser's session */
    protected function api(string $method, string $path, array $data = [], string $browser = 'one'): array
    {
        $token = $this->http('GET', '/__csrf', browser: $browser)['body'];
        $response = $this->http($method, "/api/v1{$path}", $data === [] ? null : json_encode($data),
            ['Content-Type: application/json', "X-CSRF-Token: {$token}"], $browser);
        $response['json'] = json_decode($response['body'], true);
        return $response;
    }
}
