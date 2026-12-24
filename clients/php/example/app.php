<?php
/**
 * A very small app with its OWN accounts, plus "Sign in with SIGNula.id".
 *
 * The rules it shows:
 *  - local accounts stay; SIGNula is an extra way in;
 *  - a SIGNula sign-in is matched to a local account by (provider, sub) ONLY,
 *    never by e-mail address;
 *  - the two are connected only by somebody already signed in to the local
 *    account who types its password again;
 *  - the app keeps its own list of sessions, so SIGNula can end one.
 *
 * Its "database" is one JSON file, to keep it short. It has no limit on
 * password guesses: keep your app's own limit on every password check.
 */

declare(strict_types=1);

$config = require (getenv('SIGNULA_EXAMPLE_CONFIG') ?: __DIR__ . '/config.php');
require_once $config['library'];
$signula = new SignulaClient($config['signula']);

const SESSION_COOKIE = '__Host-example_session';
const SESSION_SECONDS = 86400;

/** Read, change and write the store while holding a lock */
function store(callable $change): mixed
{
    global $config;
    if (!is_dir($config['dataDir'])) {
        mkdir($config['dataDir'], 0700, true);
    }
    $handle = fopen($config['dataDir'] . '/store.json', 'c+');
    flock($handle, LOCK_EX);
    $data = json_decode((string) stream_get_contents($handle), true) ?: [];
    $data += ['links' => [], 'sessions' => [], 'seen' => []];
    $result = $change($data);
    ftruncate($handle, 0);
    rewind($handle);
    fwrite($handle, (string) json_encode($data));
    fclose($handle);

    return $result;
}

/** A local session. $signin is the SIGNula result, when that is how they came. */
function newSession(string $user, ?array $signin = null): string
{
    $token = bin2hex(random_bytes(32));
    store(static function (array &$data) use ($token, $user, $signin): void {
        $data['sessions'] = array_filter($data['sessions'], static fn ($s) => $s['expires'] > time());
        // Only a hash of the token is stored.
        $data['sessions'][hash('sha256', $token)] = [
            'user'     => $user,
            'expires'  => time() + SESSION_SECONDS,
            'provider' => $signin['provider'] ?? null,
            'sub'      => $signin['sub'] ?? null,
            'sid'      => $signin['sid'] ?? null,
            'idToken'  => $signin['id_token'] ?? null, // for signing out of SIGNula
        ];
    });

    return $token;
}

function findSession(string $token): ?array
{
    return store(static function (array &$data) use ($token): ?array {
        $session = $data['sessions'][hash('sha256', $token)] ?? null;

        return $session !== null && $session['expires'] > time() ? $session : null;
    });
}

function endSession(string $token): void
{
    store(static function (array &$data) use ($token): void {
        unset($data['sessions'][hash('sha256', $token)]);
    });
}

/** The browser's session */
function currentSession(): ?array
{
    return isset($_COOKIE[SESSION_COOKIE]) ? findSession((string) $_COOKIE[SESSION_COOKIE]) : null;
}

function signInBrowser(string $user, ?array $signin = null): void
{
    if (isset($_COOKIE[SESSION_COOKIE])) {
        endSession((string) $_COOKIE[SESSION_COOKIE]); // never reuse the old one
    }
    setcookie(SESSION_COOKIE, newSession($user, $signin), [
        'path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax',
    ]);
}

function passwordIsRight(string $user, string $password): bool
{
    global $config;

    // Always do the work, so timing does not show which names exist.
    static $dummy = '$2y$10$usesomesillystringforsalteeeeeeeeeeeeeeeeeeeeeeeeeeeeu';
    $ok = password_verify($password, $config['users'][$user] ?? $dummy);

    return $ok && isset($config['users'][$user]);
}

/** Which local account is this SIGNula person? (provider, sub) - nothing else. */
function localUserFor(string $provider, string $sub): ?string
{
    return store(static fn (array &$data) => $data['links'][$provider . '|' . $sub] ?? null);
}

/** False when that SIGNula person already belongs to another local account */
function connectAccount(string $provider, string $sub, string $user): bool
{
    return store(static function (array &$data) use ($provider, $sub, $user): bool {
        $current = $data['links'][$provider . '|' . $sub] ?? null;
        if ($current !== null && $current !== $user) {
            return false;
        }
        $data['links'][$provider . '|' . $sub] = $user;

        return true;
    });
}

/** A form post must come from this site */
function requireSameSitePost(): void
{
    global $config;
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || ($_SERVER['HTTP_ORIGIN'] ?? '') !== $config['baseUrl']) {
        http_response_code(403);
        exit('Not allowed');
    }
}

function e(mixed $text): string
{
    return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
}

function page(string $body, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    header('Referrer-Policy: no-referrer');
    header('X-Frame-Options: DENY');
    echo "<!doctype html>\n<html lang=\"en\"><head><meta charset=\"utf-8\"><meta name=\"robots\" content=\"noindex\">"
        . "<meta name=\"viewport\" content=\"width=device-width, initial-scale=1\"><title>Example app</title></head><body>"
        . $body . '</body></html>';
    exit;
}

function sendTo(string $address): never
{
    header('Cache-Control: no-store');
    header('Location: ' . $address, true, 303);
    exit;
}

/** For the phone app's endpoints: JSON in, JSON out, no cookies */
function jsonBody(): array
{
    // A web form on another site cannot send this content type, and no cookie
    // is read, so a browser cannot be tricked into using these endpoints.
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST'
        || !str_starts_with(strtolower($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json')) {
        json(['error' => 'bad_request'], 400);
    }
    $body = json_decode((string) file_get_contents('php://input', false, null, 0, 16384), true);

    return array_map(static fn ($v) => is_string($v) ? $v : '', is_array($body) ? $body : []);
}

function json(array $body, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode($body);
    exit;
}

/** The phone app's own session token, from "Authorization: Bearer ..." */
function bearerSession(): ?array
{
    $header = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';

    return preg_match('/^Bearer ([a-f0-9]{64})$/D', $header, $m) === 1 ? findSession($m[1]) : null;
}
