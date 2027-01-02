# SIGNula client for PHP apps

Adds "Sign in with SIGNula.id" to a PHP app. Built for our own apps (first one:
iHymns), usable by any app. No Composer and no command line; needs `curl`,
`openssl` and PHP **8.1.28, 8.2.18, 8.3.6 or newer** (any 8.4). Older releases
let another subdomain forge the `__Host-` cookie that this relies on
(CVE-2024-2756). Some Linux distributions fix this without changing the version
number; check with yours. The full guide, including phone apps, is in
[`_docs/IHYMNS_INTEGRATION.md`](../../_docs/IHYMNS_INTEGRATION.md).

## What to copy

`SignulaClient.php` and the `jwt/` folder, together, to a folder **outside** your
web root. `jwt/` is a copy of `firebase/php-jwt` as SIGNula itself uses it (see
`jwt/VERSION`); a unit test fails if the two copies differ (it is not run
automatically, so run it). When SIGNula updates it, copy the folder again. If your app already loads that library, yours is used.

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

`cacheDir` must be on a disk that supports file locks. It holds SIGNula's public keys. Anybody who can write there can forge a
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

`$who` has `provider`, `client_id`, `sub`, `sid`, `email`, `email_verified`, `name`,
`id_token`, `access_token`, `refresh_token`, and (website only) `returnTo` and
`context`. `email` is null until the person has confirmed their address.

## Rules

1. **Find your user by `provider` + `sub` only, never by e-mail address.** An
   address can change hands, and an app may have accounts whose address was never
   proved. Matching on it lets one person into another's account.
2. Keep your own accounts. SIGNula is an extra way in.
3. Connect an existing account only when somebody signed in to it asks, and
   proves it is them again (their password, or however they normally sign in).
   Put their user id in `startSignIn()`'s second argument and check it on return.
   Then **show which SIGNula.id came back (name, e-mail) and connect only when
   they press a button**: a website of ours gets no SIGNula screen, so it may be
   whoever was still signed in on that browser.
4. Keep `sub`, `sid` and `client_id` with each session you start. A logout token
   with a `sid` ends that session; without one, end that `sub`'s sessions of the
   token's `clientId` only. If it also says `accountDeleted`, their SIGNula
   account is gone: remove your link to that `sub`, and nothing else. **Deleting
   a SIGNula account only unlinks it; your own account stays usable.** Make sure
   somebody who only ever signed in with SIGNula can still get in (for example
   by your "forgotten password" e-mail).
5. SIGNula does not prove anybody's age. Keep your own age checks.
6. Do not require a surname or picture: with SIGNula's age rule on, under-18s
   have neither, and an app that is not SIGNula's own is refused for a child
   approved by a parent until the parent allows it.
7. An account can be closed at any time, including because of its owner's age.
   Handle the sign-out notice and a refused refresh as signed out.
8. If you ask for `offline_access` and keep the refresh token, POST it to
   `/oauth/revoke` whenever the person signs out. Signing out of SIGNula does
   not cancel it. The library does not revoke for you.

The "remembered attempt" is a short-lived `__Host-` cookie (HttpOnly, Secure,
SameSite=Lax), so the site must be https. Two sign-ins started in two tabs: only
the last one finishes. Use `'storage' => 'session'` to keep it in `$_SESSION`
instead; the session cookie must then be Lax, not Strict, or the browser leaves
it behind on the way back from SIGNula.

Pages with forms must not be sent with `Referrer-Policy: no-referrer` if your
check of where a form came from reads the `Origin` header: browsers then send
`Origin: null`. Use `same-origin` there, and `no-referrer` only on the callback.

## Example app

`example/` is a very small app with local accounts, both kinds of sign-in,
connecting and disconnecting an account, sign-out and back-channel logout. Point a web server at
`example/public/`, copy `config.sample.php` to `config.php` and fill it in. It is
for reading and trying: it keeps everything in one JSON file and does not limit
password guesses.

## Tests

```
phpunit --bootstrap _tests/bootstrap.php --no-configuration _tests/Unit/Client
python3 _tests/e2e/client_library_e2e.py      # against a real SIGNula; see the file's header
```
