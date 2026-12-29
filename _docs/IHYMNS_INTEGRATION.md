# Adding "Sign in with SIGNula.id" to our own apps (iHymns first)

The first app is iHymns; the same steps fit any app with a server of its own.
The server needs PHP 8.1.28, 8.2.18, 8.3.6 or newer (see the library's README).
The PHP code is in [`clients/php/`](../clients/php/README.md). Do the website
first, then Apple, then Android: the phone apps use the website's server.

## Rules that do not bend

1. **Apps never collect SIGNula passwords.** No SIGNula sign-in form, no web view.
   The person signs in on signula.id in the system browser.
2. **The app keeps its own accounts.** SIGNula.id is an extra way in; everybody
   who signs in today carries on as before.
3. **Never connect accounts by e-mail address.** An account is connected only by
   somebody already signed in to it, confirming with what they normally use to
   sign in. A matching address proves nothing: it may have been typed and never
   proved, or have changed hands.
4. **A SIGNula person is (provider, sub).** `provider` is the SIGNula address,
   `sub` the ID in the token. Never anything else.
5. **The website and the phone app must share one user ID**, set when the second
   one is registered ("Same app as..."). It cannot be changed afterwards.
6. **SIGNula does not yet prove anybody's age.** Keep your own age checks.

## Under-18 accounts

When SIGNula's age rule is on, plan for these (nothing changes while it is off):

- For an under-18 there is **no `family_name` and no `picture`**, and `name` is the
  first name or the username. Do not require either claim.
- An app that is **not** marked as your own is refused for a child approved by a
  parent until the parent allows it: `access_denied` from a silent
  (`prompt=none`) request, `invalid_grant` at code exchange or refresh (treat it
  as signed out), 401 from userinfo, and an explanation page otherwise.

An account can also be closed because of its owner's age (by the age check, a
parent, or a SIGNula administrator, with the rule on or off). It ends like any
closed account: a sign-out notice to apps that registered for one, and refresh
and userinfo stop working.

## Silent sign-in and signing in again

`/oauth/authorize-idp` honours two optional parameters:

- `prompt=none` never shows a page. The answer is a code, or one of
  `login_required`, `consent_required` or `interaction_required` on your return
  address. Send it as an ordinary page visit, not in a hidden frame.
- `prompt=login`, or `max_age=N` (seconds), makes the person sign in to SIGNula
  again. If you rely on it, check `auth_time` in the ID token. Passkey and
  e-mailed-link sign-in cannot yet be used for this second sign-in.

The PHP client library does not send either of them.

## Refresh tokens

Every refresh gives a new refresh token; keep the newest and refresh from one
place at a time. If an answer never arrives, send the same request again within
30 seconds. Later than that, or once the newer token has been used, an old token
signs that sign-in out.

## 1. Register the apps (a SIGNula administrator, on Admin → Our own apps)

| | Website | Phone apps |
|---|---|---|
| Type | confidential (has a secret) | public (no secret) |
| Return address | `https://ihymns.app/auth/signula/callback` | `app.ihymns.signin:/callback` |
| First-party | yes | yes |
| Same app as... | (leave empty) | **the website one** |
| Scopes | `openid profile email` | the same |
| Back-channel logout | `https://ihymns.app/auth/signula/logout` | the same address |
| After sign-out | `https://ihymns.app/` | `app.ihymns.signin:/signed-out` |

- Register the website **first**. The paths are examples; return addresses must
  match exactly, so add one for each host you really use (live, beta, alpha).
- There is only **one** back-channel address per app registration. If live, beta
  and alpha use the same client, that one server must be able to end sign-ins
  made on all of them (a shared database), or register a client for each.
- One public client covers Apple and Android. A reverse-domain scheme (with a
  dot) is required.
- The website sees no consent screen. A phone app always shows one tap,
  "Continue to iHymns as <name>?", because another app on the phone could claim
  the same scheme.
- Keep the secret out of the repository (iHymns is public).

## 2. Website

### Store (iHymns)

```sql
CREATE TABLE IF NOT EXISTS tblUserSignula (
    Provider  VARCHAR(100) NOT NULL,
    Subject   VARCHAR(64)  NOT NULL,
    UserId    INT UNSIGNED NOT NULL,
    LinkedAt  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (Provider, Subject),
    KEY idx_user (UserId),
    FOREIGN KEY (UserId) REFERENCES tblUsers(Id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

On `tblApiTokens` add `SignulaSubject VARCHAR(64) NULL`, `SignulaSid VARCHAR(64)
NULL`, `SignulaClientId VARCHAR(100) NULL` and `SignulaIdToken TEXT NULL`, so a sign-in that SIGNula started can be
ended by SIGNula. Keep used logout token ids (`jti`) until they expire.

An account that is anonymised rather than deleted must have its rows in
`tblUserSignula` deleted too.

### Sign in

1. A "Sign in with SIGNula.id" link goes to your start page, which calls
   `startSignIn($returnTo)` and redirects.
2. Your callback calls `handleReturn($_GET)`. It checks state, PKCE, the
   signature (RS256), issuer, audience, nonce and expiry.
3. Look up `(provider, sub)`. Found, and the account is active: sign them in
   exactly as `auth_login` does (a row in `tblApiTokens`, the `ihymns_auth`
   cookie), storing `sub`, `sid`, `client_id` and the ID token with the row.
4. Not found: say so. Offer "sign in to your iHymns account, then connect it",
   or create a **new** account. Never attach the sign-in to an existing account,
   even one with the same e-mail address.

The start page and callback must be on the same host (the attempt is kept in a
cookie for that host only). On the **callback**, send
`Referrer-Policy: no-referrer`, and do not log its query string. Do not put that
header on pages with forms if your CSRF check reads `Origin`: browsers then send
`Origin: null` and every post is refused. Use `same-origin` there. Try your forms
in a real browser.

Think about staff accounts: SIGNula does not say how the person signed in there,
so anything extra you ask of an administrator you must still ask.

### Connect an existing account

From account settings, signed in:

1. Ask them to prove it is them again: their password, or for an account without
   one, a fresh e-mailed code or Sign in with Apple. Check your CSRF protection.
2. `startSignIn('/settings', 'link:' . $userId)`.
3. In the callback, when `context` starts with `link:`, require that the same
   user is **still** signed in. **Do not connect yet.** Keep the result on your
   server for a few minutes and redirect to a page of yours.
4. That page shows "Connect SIGNula.id *name, e-mail* to this account?" and
   connects only on a press (a CSRF-checked post). This step is required: our own
   websites get no SIGNula screen, so on a shared computer the answer can be
   somebody else who is still signed in to SIGNula, and they could then open
   this account. Offer "that is not me", which sends them to
   `signOutUrl($idToken)`.
5. Refuse if `(provider, sub)` belongs to another account.

Offer "disconnect" too, but never leave an account with no way to sign in.
(`example/public/signula-link.php`, `signula-callback.php` and
`signula-confirm.php` show all of this.)

### Signing out

- **Sign out of iHymns:** delete your token and cookie. SIGNula stays signed in.
  iHymns asks for no `offline_access`, so it holds no SIGNula refresh token. If
  that ever changes, POST the refresh token to `/oauth/revoke` on every sign-out:
  signing out of SIGNula does not cancel it.
- **Also sign out of SIGNula** (their choice; it signs them out of every
  connected app): after that, redirect to `signOutUrl($idToken)`. SIGNula asks
  "are you sure?" only in a few cases, for example when the ID token expired more
  than 30 days ago.
- **Back-channel:** SIGNula POSTs `logout_token` to your address. Call
  `validateLogoutToken()`; with a `sid`, end that sign-in; without, end every
  sign-in SIGNula started for that `sub` **through the client named in the
  token's `clientId`**, and no other. The website and phone apps share a `sub`
  and each gets its own notice; ending everything on the phone's notice would
  also end the web sign-in a person kept with "sign out everywhere else" or a
  password change. Ignore a repeated `jti`. Answer `200`,
  or `400` if it throws. This request has no cookie and no
  `X-Requested-With` header, so it must not go through a check that needs them.
  Password sign-ins are yours and stay.

SIGNula can end a sign-in by itself when the person's network or browser changes
and they did not tick "remember me" there (see
[APP_LOGOUT.md](APP_LOGOUT.md)). On a phone that can happen when they move from
Wi-Fi to mobile data. So treat `401` as normal: go to the sign-in screen.

## 3. How a phone sign-in works (both platforms)

The phone app does the browser part; **your server** does the rest.

1. Make three random values, each 32 bytes as base64url: `codeVerifier`,
   `state`, `nonce`. `code_challenge` = base64url(SHA-256(codeVerifier)).
2. Open in the system browser:

   ```
   https://signula.id/oauth/authorize-idp?response_type=code
     &client_id=<phone client id>&redirect_uri=app.ihymns.signin:/callback
     &scope=openid%20profile%20email&state=<state>&nonce=<nonce>
     &code_challenge=<challenge>&code_challenge_method=S256
   ```
3. When the app is called back, **first** check `state` is the one you sent, and
   stop if it is not (or if there is an `error`).
4. POST `{"code": "...", "codeVerifier": "...", "nonce": "..."}` over https to
   your server. The code works once and expires in about a minute.
5. The server calls `exchangeAppCode()`, looks up `(provider, sub)` and answers
   with **your own** app token, the same kind `auth_login` gives.

The server endpoint must: accept JSON only; set and read **no cookies** (else
another website could sign somebody in as itself); and be rate limited like any
sign-in. To connect an account, the app sends its iHymns token **and** the
password (or other fresh proof) with the same three values, and the server
checks them **before** using the code.

The phone keeps only your app token, in the Keychain or Keystore. It never needs
SIGNula's tokens. If the person cancels or SIGNula is down, local sign-in must
still be there.

## 4. Apple (iOS, iPadOS, macOS, visionOS)

```swift
import AuthenticationServices

// verifier, state, nonce: from SecRandomCopyBytes; challenge: CryptoKit SHA256
let session = ASWebAuthenticationSession(url: authorizeURL,
                                         callbackURLScheme: "app.ihymns.signin") { url, error in
    guard let url,
          let items = URLComponents(url: url, resolvingAgainstBaseURL: false)?.queryItems,
          items.first(where: { $0.name == "state" })?.value == state,   // before anything else
          let code = items.first(where: { $0.name == "code" })?.value
    else { return }   // cancelled, refused, or not ours
    signInToServer(code: code, codeVerifier: verifier, nonce: nonce)
}
session.presentationContextProvider = self
session.prefersEphemeralWebBrowserSession = false   // reuse their SIGNula sign-in
session.start()
```

- No `Info.plist` URL type is needed for `ASWebAuthenticationSession`.
- TV and watch have no browser: keep using iHymns' device-code pairing.
- App Review has rules about offering other sign-in services (guideline 4.8).
  iHymns already offers Sign in with Apple; check before submitting.

## 5. Android

```kotlin
// Before opening the browser, keep verifier, state and nonce somewhere private:
// Android may close your app while the browser is in front.
CustomTabsIntent.Builder().build().launchUrl(context, authorizeUri)
```

```xml
<activity android:name=".SignulaCallbackActivity" android:exported="true"
          android:launchMode="singleTask">
    <intent-filter>
        <action android:name="android.intent.action.VIEW" />
        <category android:name="android.intent.category.DEFAULT" />
        <category android:name="android.intent.category.BROWSABLE" />
        <data android:scheme="app.ihymns.signin" />
    </intent-filter>
</activity>
```

```kotlin
val data = intent.data ?: return finish()
val saved = pendingSignIn.take() ?: return finish()     // one use
if (data.getQueryParameter("state") != saved.state) return finish()
val code = data.getQueryParameter("code") ?: return finish()
signInToServer(code, saved.verifier, saved.nonce)
```

Any app can send your activity an intent, or claim the same scheme. The `state`
check deals with the first; PKCE means a stolen code is useless without the
verifier. A debug build installed beside the release one claims the same scheme.

## Signing out on a phone

Call your own `auth_logout`. Only if the person also wants to sign out of
SIGNula, have your server give the app `signOutUrl($idToken, $state, forApp: true)`,
open it the same way as sign-in, and expect `app.ihymns.signin:/signed-out`.
When SIGNula ends a sign-in, the server deletes the app token (back-channel) and
the app's next call gets `401`.

## Before going live

- Try each platform with: a connected account, an unconnected one, cancel, a
  disabled iHymns account, and sign-out from SIGNula's side.
- The back-channel address must be public https. SIGNula's administrator must be
  running the retry job (`cron/logout-delivery.php`).
- Tested so far: the PHP library and example app against a real SIGNula on a
  test machine. **Not** tested: DreamHost, any phone, or the iHymns code itself.
  The Swift and Kotlin above have not been compiled.
