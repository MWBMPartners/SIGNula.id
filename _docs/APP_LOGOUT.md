# Signing out of apps (for app developers)

SIGNula offers two parts of the OpenID Connect standards. Both addresses are in
`/.well-known/openid-configuration`.

## 1. Sending somebody to sign out of SIGNula

Send the browser to `end_session_endpoint` (`/oauth/logout`), after ending your
own session:

```
GET /oauth/logout?id_token_hint=<the ID token you were given>
    &post_logout_redirect_uri=https://your.app/signed-out&state=<random>
```

- The address to return to must be registered for your app and must match exactly.
- With a valid `id_token_hint` for this person and this session, they are signed
  out at once. Otherwise SIGNula asks them first.
- Check that `state` comes back as you sent it.

## 2. Being told when somebody signs out (back-channel logout)

Register an `https` back-channel logout address for your app (global
administrators do this for our own apps; partners do it for theirs). SIGNula
sends it a `POST` with one form field, `logout_token`.

- The ID token now has a `sid` claim. Store it with your session, together with `sub`.
- A token with `sid` means: end that one session.
- A token without `sid` means: end every session you have for that `sub`
  (password reset or change, account closed, "sign out everywhere"). If it
  could not be delivered at once and the person has signed in to your app again
  since, you get one token for each older `sid` instead, so the new session is
  left alone. If SIGNula has no older `sid` on record (a sign-in from before
  update 063), you still get the token without `sid`, which ends the new session
  too. The same can happen after an ordinary sign-out followed by a password
  reset: if the late token arrives after the person has signed in to your app
  again, it can end that newer session.
- **Account deleted.** When somebody's SIGNula account is deleted, the token
  (without `sid`) carries a second event beside the logout one:
  `https://schemas.openid.net/secevent/risc/event-type/account-purged` (OpenID
  RISC). End their sessions and **remove your link** between that `sub` and your
  own account. **Deleting a SIGNula account only unlinks it: do not delete, lock
  or empty your own account, which stays usable.** An app that does not look for
  the event still signs them out. This notice is retried for about four and a
  half days (the times below, then once a day four more times). The `sub` is
  never used again.
- Answer `200` or `204`. Anything else, or no answer within 5 seconds, is tried
  again (after 1 minute, 5 minutes, 30 minutes, 2 hours and 12 hours). While
  your address gives no answer at all, other messages for you wait too. A
  delivery is given up after the sixth failed try (about 15 hours; a deletion
  notice after the tenth). A message
  never tried (the scheduled job not running) is dropped after 30 days.
- Redirects are not followed, and the address must be on the public internet.

Also stop using that person's access token. A SIGNula refresh token you hold may
stop working: a password reset or change and account closure or suspension revoke
all of them, and "sign out everywhere" revokes all except those of the session
the person kept. Signing out of one session does not revoke refresh tokens
granted `offline_access`.

One sign-in can also end without the person asking. SIGNula takes a fingerprint
of each session, and by default ends the session and tells you if it changes (it
may have been stolen). All of these count: the network address (by default its
subnet, so moving from Wi-Fi to mobile data counts), the browser's language or
accepted encodings, and its User-Agent (so a browser update counts). If the
person ticked "remember me" for that sign-in they are signed straight back in,
the session stays open and you are not told. No notice is sent when a SIGNula session simply expires.

### PHP example

Uses [firebase/php-jwt](https://github.com/firebase/php-jwt) (copy its `src`
folder in if you have no Composer). `$seenJti` and `$endSessions` are yours.

```php
<?php
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;

/**
 * @return array{sub:?string,sid:?string,deleted:bool} what to end
 * @throws Exception when the token must be refused
 */
function readLogoutToken(string $token, array $jwks, string $issuer, string $clientId): array
{
    $header = json_decode(JWT::urlsafeB64Decode(explode('.', $token)[0]), true);
    if (($header['alg'] ?? '') !== 'RS256' || ($header['typ'] ?? '') !== 'logout+jwt') {
        throw new Exception('Not a logout token');
    }
    // Checks the signature and expiry
    $claims = (array) JWT::decode($token, JWK::parseKeySet($jwks, 'RS256'));

    if (($claims['iss'] ?? '') !== $issuer || ($claims['aud'] ?? '') !== $clientId) {
        throw new Exception('Wrong issuer or audience');
    }
    $events = (array) ($claims['events'] ?? []);
    if (!isset($events['http://schemas.openid.net/event/backchannel-logout'])) {
        throw new Exception('Not a logout event');
    }
    // Beside it for a deleted account: unlink, but keep your own account
    $deleted = isset($events['https://schemas.openid.net/secevent/risc/event-type/account-purged']);
    if (isset($claims['nonce'])) {
        throw new Exception('A logout token never has a nonce');
    }
    if (empty($claims['exp']) || empty($claims['iat']) || empty($claims['jti'])
        || (empty($claims['sub']) && empty($claims['sid']))) {
        throw new Exception('Claims missing');
    }

    return ['sub' => $claims['sub'] ?? null, 'sid' => $claims['sid'] ?? null, 'jti' => $claims['jti'],
        'deleted' => $deleted];
}

// The endpoint:
// header('Cache-Control: no-store');
// try {
//     $jwks = json_decode(file_get_contents('https://signula.id/.well-known/jwks.json'), true); // cache this
//     $logout = readLogoutToken($_POST['logout_token'] ?? '', $jwks, 'https://signula.id', 'YOUR-CLIENT-ID');
//     if (!$seenJti($logout['jti'])) {
//         $endSessions($logout['sub'], $logout['sid']);
//         if ($logout['deleted']) { $unlink($logout['sub']); } // your account stays
//     }
//     http_response_code(200);
// } catch (Exception $e) {
//     http_response_code(400);
// }
```

## For whoever runs SIGNula

- Run database update `063_app_logout.sql`.
- Add a cron job every 5 minutes: `php .../web/public_html/cron/logout-delivery.php`
  (retries what an app did not accept).
- Setting `oidc.logout.revoke_offline_access` (off): signing out of one session
  also revokes `offline_access` refresh tokens. The standard says it should not.
- Setting `oidc.logout.hint_max_age` (30 days): how old an expired ID token may
  be and still count as a sign-out hint.

Front-channel logout is not offered: it depends on the browser loading every app
in hidden frames, which third-party cookie blocking makes unreliable.
