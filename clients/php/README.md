# SIGNula client for PHP apps

Adds "Sign in with SIGNula.id" to a PHP app. Built for our own apps (first one:
iHymns), usable by any app. No Composer and no command line; needs PHP 8.1 or
newer with `curl` and `openssl`. The full guide, including phone apps, is in
[`_docs/IHYMNS_INTEGRATION.md`](../../_docs/IHYMNS_INTEGRATION.md).

## What to copy

`SignulaClient.php` and the `jwt/` folder, together, to a folder **outside** your
web root. `jwt/` is a copy of `firebase/php-jwt` as SIGNula itself uses it (see
`jwt/VERSION`); a test fails if the two copies differ. When SIGNula updates it,
copy the folder again. If your app already loads that library, yours is used.

## Set up

```php
require __DIR__ . '/../lib/signula/SignulaClient.php';

$signula = new SignulaClient([
    'issuer'        => 'https://signula.id',
    'clientId'      => '...',
    'clientSecret'  => '...',                    // from your private settings
    'redirectUri'   => 'https://app.example.com/signula-callback.php',
    'cookieSecret'  => '...',                    // 32+ random characters
    'cacheDir'      => '/home/you/private/signula', // private and writable
    'postLogoutRedirectUri' => 'https://app.example.com/',
    // Only if there is a phone app:
    'appClientId'     => '...',
    'appRedirectUris' => ['app.example.signin:/callback'],
    'appPostLogoutRedirectUri' => 'app.example.signin:/signed-out',
]);
```

`cacheDir` holds SIGNula's public keys. Anybody who can write there can forge a
sign-in, so it must not be shared with other users of the server.

## Use

| Job | Call |
|---|---|
| Start sign-in | `header('Location: ' . $signula->startSignIn('/songs'), true, 303);` |
| Handle the return | `$who = $signula->handleReturn($_GET);` |
| Finish a phone sign-in (on your server) | `$who = $signula->exchangeAppCode($code, $codeVerifier, $nonce);` |
| Sign out of SIGNula | `$url = $signula->signOutUrl($who['id_token']);` (`forApp: true` for the phone) |
| Back-channel logout | `$notice = $signula->validateLogoutToken($_POST['logout_token']);` |

Everything throws `SignulaException`; its `errorCode` and message are safe to log.
Never log `$_GET` on your callback, or any token.

`$who` has `provider`, `sub`, `sid`, `email`, `email_verified`, `name`,
`id_token`, `access_token`, `refresh_token`, and (website only) `returnTo` and
`context`.

## Rules

1. **Find your user by `provider` + `sub` only, never by e-mail address.** An
   address can change hands, and an app may have accounts whose address was never
   proved. Matching on it lets one person into another's account.
2. Keep your own accounts. SIGNula is an extra way in.
3. Connect an existing account only when somebody signed in to it asks, and
   proves it is them again (their password, or however they normally sign in).
   Put their user id in `startSignIn()`'s second argument and check it on return.
4. Keep `sub` and `sid` with each session you start, so a logout token can end it.
5. SIGNula does not prove anybody's age. Keep your own age checks.

The "remembered attempt" is a short-lived `__Host-` cookie (HttpOnly, Secure,
SameSite=Lax), so the site must be https. Two sign-ins started in two tabs: only
the last one finishes. Use `'storage' => 'session'` to keep it in `$_SESSION`
instead; the session cookie must then be Lax, not Strict, or the browser leaves
it behind on the way back from SIGNula.

## Example app

`example/` is a very small app with local accounts, both kinds of sign-in,
connecting an account, sign-out and back-channel logout. Point a web server at
`example/public/`, copy `config.sample.php` to `config.php` and fill it in. It is
for reading and trying: it keeps everything in one JSON file and does not limit
password guesses.

## Tests

```
phpunit --bootstrap _tests/bootstrap.php --no-configuration _tests/Unit/Client
python3 _tests/e2e/client_library_e2e.py      # against a real SIGNula; see the file's header
```
