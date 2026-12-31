# 🤝 SIGNula.id — Session Handoff (live status)

> **For every AI tool.** Read `.claude/STANDING_RULES.md`, then this file.
> Older history: `.claude/archive/`.

_Last updated: 2026-12-30 · working branch `claude/alpha-wip` (from `alpha`)_

## Where we are
- `alpha` has the first batch of roll-out fixes (PR #169) on top of the old-branch work (#160).
  `beta`, `release-candidate` and `main` do **not** have these fixes yet.
- Tested on PHP 8.3 with MySQL 8 and MariaDB. **Not** tested on PHP 8.4, DreamHost/Apache, or real
  email, payment or sign-in providers. Deploying needs migrations 051 onwards (up to 079).
- App password sign-in and API registration are off by default.
- Standing test failures: #173.

## Decisions (#162)
Domain signula.id · social linking: admin setting, default sign in first · first-party **websites** skip
consent; phone/desktop apps ask one tap (rule 14) · services keep their own local accounts (rule 15) · first integration: iHymns · lock-out 15 minutes, growing · apps never collect
passwords · minimum age 13 · different user ID per app.

## ⏱️ Jobs in flight
None.

## Just landed on `claude/alpha-wip`: the billing page (#220, step 6)

`/settings/billing`: renewal off and on, cancel. `payments/SubscriptionBilling.php` is the one place that stops
payments; deletion, admin cancel, ended plans and provider messages go through it, and `cron/billing.php` retries
what a provider has not confirmed. Asking for account deletion now stops renewal at once; overdue and paused
plans and lost replies were fixed after an independent check, and a second check's findings have been fixed too
(nothing is bought or turned on while a deletion is pending). **Migrations 079 and 080; the billing job must run**
(`_docs/setup/BILLING_SETUP.md`). A third check found two untrue sentences; they are fixed, and that last small change has not been
checked.
Tests: `Integration/Pages/BillingPagesTest.php`. Stand-in providers only, never PayPal or Stripe; PHP 8.3 and
MariaDB only; no second review yet. What is left is in the plan under "Step 6". PayPal stays off.
**Next: step 5** (renewals and the daily check).

## Before that: the checkout choice (#220, step 4)

"Renew automatically" box on checkout (works without JavaScript); price and words come from
`payments/CheckoutTerms.php` and are recorded. PayPal: ticked is a subscription, unticked one payment. Cards
always renew (step 7). Unfinished PayPal subscriptions are cleared before another payment. Four #225 items done.
PayPal stays off. Not tried against PayPal or Stripe; no
second review yet. MariaDB and PHP 8.3 only.

## Before that: database and PayPal subscriptions (#220, steps 2 and 3)

Migration 078 must be run. PayPal is still switched off.
What is left for later steps, and what only a PayPal sandbox can confirm, is at the end of
`_docs/AUTOMATIC_RENEWAL_PLAN.md`. Tests: `Integration/Pages/PayPalSubscriptionPagesTest.php` and
`Integration/Config/AutomaticRenewalMigrationTest.php`. Tested on PHP 8.3 and MariaDB on a test machine only,
not MySQL 8. No second review yet.

## Just landed on `claude/alpha-wip`: paid plans end (#220, step 1 of automatic renewal)

The plan and what is left: **`_docs/AUTOMATIC_RENEWAL_PLAN.md`** (read it before touching billing).
The rule is `private_html/payments/SubscriptionRenewals.php`; ask it, do not copy it. Tests:
`_tests/Integration/Payments/SubscriptionRenewalsTest.php`, `_tests/Integration/Pages/PlanExpiryPagesTest.php`.
Deploying needs migration 077; read the CHANGELOG notes (old subscriptions, activity history) first.
Provider date handling is untried against Stripe or PayPal. Tested on PHP and
MariaDB on a test machine only. No second review yet. PayPal stays off.

## Just landed on `claude/alpha-wip`: account API permissions and sign-out (#213)

`BaseController::requireAuth()` checks a token's permissions. Sign-out ends the token (`TokenService::signOut()`). Not done: the API-key branch of `BaseController` asks for a `tblAPIKeys.userID` column that does not exist, so a key never signs in as a person there (it fails closed).

## Just landed on `claude/alpha-wip`: outgoing webhooks (#212)

Partner webhooks can be delivered, off by default (migration 074, `webhook.enabled`). Addresses are checked by `LogoutService::send()`, the one place to send to a typed-in address. Retries run from `cron/logout-delivery.php`. Not done: nothing sends `user.*` events; `WebhookService::dispatch()` and `::processRetries()` (administrator webhooks) have no caller; partner custom headers can be saved by no page.

## Just landed on `claude/alpha-wip`: partner API type faults (#211)

- `ActivityLogger::logActivity()` now exists (this also covers #145). Test:
  `_tests/Integration/Pages/PartnerApiActionsTest.php`.
- Still failing on column names: discount code actions (`codeID`, `validTo` and others; the table has
  `discountID`, `validUntil`), payout preferences (`minimumPayoutThreshold`), team invite, role change and
  removal. Not tried: the payment "test connection" call to a real provider.
- No second review yet.

## Just landed on `claude/alpha-wip`: payment provider webhooks (#210)

- A handler answers success only when everything it must do is done; otherwise `retry` (500), and running it
  again must not count anything twice. A provider stops retrying after a few days: then only the failed row is left.
  An invoice arriving before its checkout leaves failed rows that a later delivery clears; that is expected.
  Still marked done: a subscription cancellation or status change for a subscription not on record.
- All five receivers go through `private_html/payments/InboundWebhook.php` (verify first, then one claim per
  event). Test: `_tests/Integration/Pages/PaymentWebhookPagesTest.php`.
- Not tried with real provider accounts (PayPal is a stand-in in the test) or on DreamHost. No second review yet.
- Look for `status = 'failed'` rows in `tblInboundWebhooks`: nothing alerts an administrator. A Ko-fi or
  Patreon payment from an unknown e-mail ends up there, not in `tblPayments`.
- Part refunds add up (#214); a renewal is one all-or-nothing step. Open follow-ups: #215 (currencies without
  pence), #216 (partner revenue figure), #217 (endpoint delete message), #218 (the rest).
- PayPal checkout (#219): `PayPalProvider::finishCheckout` is the return page's one path (safe to reload);
  `PaymentManager::completePurchase` records a purchase, `purchaseBlocker` is asked before the order and before
  the capture. A capture is marked on the payment (`capture_asked`) before PayPal is asked; while its outcome is
  unknown no other order is made or captured (`settleOpenOrders` asks PayPal; an order with no capture 15 minutes
  on is given up). **PayPal is off (migration 075) and must stay off until automatic renewal is built** (#220: the
  owner has decided to build it; steps 1 to 3 done). Not tried with a real PayPal account: the test stand-in captures
  an order once, as PayPal's documentation describes. Not enforced: a code's per-person limit (`maxUsesPerUser`).
- Older payment faults still open: #221 (Coinbase makes no subscription), #222 (Stripe trial recorded as paid),
  #223 (Stripe not sent tax or discount), #224 (Stripe API version not pinned).
- Not changed: refunds and disputes are handled only as far as each provider class already did; 3 tests in
  `_tests/Integration/Payments` (credit deposit) fail here with and without this change.

## Just landed on `claude/alpha-wip`: passkeys, connecting providers, small faults (#203, #204, #205)

- **Upgrade check:** a sign-in provider now needs `oauth.{provider}.enabled = 1` as well as its keys; one
  that was set up but never switched on stops working until it is.
- `Auth::signedInRecently()` (10 minutes) guards adding a passkey and connecting a provider; the sign-in page's
  "sign in again" mode (`Auth::isReauthReturn()`) takes people there and back.
- Browser test: `_tests/e2e/passkey_e2e.py` (Chromium, virtual authenticator; `localhost`).
- Not tried on DreamHost, PHP 8.4, a real device or a real provider. An independent check asked for four
  fixes (event values, API page, account page, tests); done, not yet re-checked.
- Not changed: signing in again without "remember me" shortens a remembered session from 30 days to 1; removing
  the last passkey only warns (the e-mailed link is still a way in, unless turned off).
- `auth.webauthn.enabled` = 0 turns passkeys off (`Auth::passkeysEnabled()`); seeded on by the installer and
  migration 005.
- Open: Google cannot
  be made to ask for its password again. Accounts that only use e-mailed links must sign out and back in first.

## Just landed on `claude/alpha-wip`: cookies, consent and public pages
- See CHANGELOG. Test: `_tests/Integration/Pages/CookiesAndScriptsTest.php`; it fails if a new `setcookie()`
  is not added to the list in `SIGNula.com/legal/cookies.php`.
- A page with a CAPTCHA-protected form on the website layout must set `$needsCaptcha = true`.
- Checked on PHP 8.3, MariaDB and Apache 2.4 on a test machine; not on DreamHost. No second review yet.

## Just landed on `claude/alpha-wip`: fixes from the check of the API documentation
- Sign-out and retry wording corrected; bot filter lets HTTP libraries reach the sign-in endpoints
  (`SecurityMiddleware::isMachineEndpoint()`, test `MachineClientsTest.php`). Not tried on DreamHost.

## Just landed on `claude/alpha-wip`: every page is requested by a test
- Website pages load to the end again (they never loaded `web/_config/config.php`). This switches on the
  blog, support page and cookie banner for visitors. `/docs/api-reference` needs a sign-in now.
- Test: `_tests/Integration/Pages/EveryPageLoadsTest.php`. Still-broken pages and missing website assets: #206.
- Not tried on DreamHost or PHP 8.4; no second review yet.

## Just landed on `claude/alpha-wip`: developer guides need a sign-in (#162)
- Text in `web/private_html/api/docs/guides/`, shown by `public_html/api/docs/guides/?page=…`; the old
  website addresses redirect there. Test: `_tests/Integration/Pages/DocsSignInTest.php`
  (run with `php -d mysqli.default_port=…` when the database is not on 3306). Not tried on Apache.
- Public on purpose: website `/docs` (home), `/docs/faq`, `/docs/security`. The repository is public.
- No `robots.txt` or sitemap exists.

## Just landed on `claude/alpha-wip`: API documentation (Stage B, B1 to B7)
- Guide, Swagger page and both OpenAPI files are signed-in only; files live in
  `web/private_html/api/docs/`. Owner decisions: signed-in readers only; `/api/v1` not offered outside.
- Change an endpoint, then change its description: `_tests/Unit/API/OpenApiSpecTest.php` (in CI) and
  `_tests/e2e/spec_vs_http.py` (run by hand, throwaway database).
- Checked on PHP 8.3, MariaDB and Apache 2.4 on a test machine. Not on DreamHost. No second review.
- Open: the admin webhook screen still offers events nothing raises (`WebhookService::EVENTS`);
  account-deleted notices are not built.

## Just landed on `claude/alpha-wip`: sign-in API hardening (Stage A, A1 to A8)
- One commit each; see CHANGELOG. **Deploying needs migration 073**, `security.trusted_proxies`
  if behind a proxy, and webhook keys before e-mail events are accepted again.
- Not done: e-mailed-link sign-in cannot serve `prompt=login` / `max_age`; the PHP client
  library does not send either; Amazon SES events are refused until signature checking is written;
  `/cron/billing` still gives 500 on a wrongly shaped token. No second review yet.

## Just landed on `claude/alpha-wip`: confirm e-mail first, everywhere (#181)
- One rule, `auth/SignInGate.php` (age question + e-mail confirmation), asked by pages, API, token
  issue and refresh, code exchange, userinfo and SAML. New signed-in pages call
  `Auth::requireAuth()` or `Auth::stopIfSignInHeld()`; new token issuers call `SignInGate`.
- The rule is off by default. Left open on purpose: consent and export addresses and
  `/legal/data-request` (not `/settings/privacy`), checkout success/cancel, partner
  API keys (not a person signing in), and access tokens apps check offline (until expiry).
- `tblAPIKeyAudit` is now deleted after 7 years with the other security records (#186).
- Test: `_tests/Integration/Pages/EmailConfirmFirstTest.php` (19 tests; 13 fail on the old code).
  Fixed after review: `/recover` also confirms the administrator's e-mail; links to the missing
  `/auth/login(.php)` now point at `/login` (#188). That follow-up has not had a second review.

## Just landed on `claude/alpha-wip`: less personal data in the logs (#186)
**Deploying needs migrations 071 and 072** and `cron/maintenance.php` run at least daily.
- One cleaner, `utils/LogScrubber.php`. New logging: `app_log()` not `error_log()`, user numbers not
  names. Error log and files shorten IP addresses; activity/security logs keep them.
- **Owner decided (2026-12-28):** data already stored is **kept**: do not delete or rewrite old rows
  or files for privacy. Activity and security logs are to be deleted when the privacy page says.
- A second check found faults; fixed (dated log files with one-year deletion, privacy wording,
  readable payment references, security alerts cleaned, supporters' names, installer). The fixes are
  not re-checked.
- **Activity and security logs are now deleted** (`utils/LogRetention.php`, migration 072, run by
  `cron/maintenance.php`). **The first run deletes old rows for good**, including those written
  before this work: ordinary activity after 30 days / 90 days / 1 year / 2 years (Pro, Business) by
  plan, everything else after 7 years. Evidence and administrators' rows, `tblAdminAuditLog`,
  DSAR/consent/breach tables and all Platinum/Enterprise activity are kept: see
  `_docs/setup/SECURITY_SETUP.md`. Back up before migrating if the old rows matter.
- A second check of the deletion found it too short for Pro/Business/Platinum and deleting some
  security records after 30 days. Fixed; **that fix is not re-checked.** Anything not named as
  ordinary activity now gets 7 years; `LogTypesAreClassifiedTest` fails on an unclassified type.
- **For the owner:** Platinum and Enterprise "unlimited" keeps their rows, sign-ins included, until a
  period is set. The `addon.log_retention_2y` add-on in `Pricing_Strategy.md` is not in the database,
  so it is not handled. Account Information "30 days after deletion" and contact form "3 years" on
  the privacy page were not checked here.
- **Found, not fixed:** `partners/api/*` call `ActivityLogger::logActivity()`, which does not exist,
  and `auth/OAuthTokenManager.php` passes `ActivityLogger::log()` its arguments in the wrong order.
  `partners/api/credit-actions.php` uses a category (`finance`) the column does not allow.
- **Found, not fixed:** `EmailProvider::logEmailActivity` writes columns that do not exist. The web
  server's own access logs (full addresses, set by the host) are outside the application.
- Test: `_tests/e2e/log_privacy_e2e.py` (on the old code 14 of its 20 checks fail).

## Just landed on `claude/alpha-wip`: form token checks and the one-owner rule (#188)
Not checked by a second reviewer.

- The form token is now needed for ownership transfer, approve / suspend / change tier on
  `/admin/partners/list`, and every non-GET request to the feature and settings APIs; a GET may only read.
- A list in the address (`?partner[]=`) on partner admin pages and those two APIs now gives 400, not 500.
- Ownership transfer keeps one active owner without the triggers (team rows are locked and re-checked).
- **Found, not fixed:** removing a team member (`removedAt` column) and changing a member's role
  (`p.tier` column) always fail; other `admin/api` and `partners/api` files check the token on POST
  only; a transfer refused by the triggers shows the raw database message.

## Just landed on `claude/alpha-wip`: block 9 of 9, turning the age rule on by hand (#170)
**Not checked by a second reviewer.** The switch `compliance.age_gate.enabled` is **off**.
**Next:** that check, then the owner follows `_docs/setup/AGE_RULE_GO_LIVE.md`.

- **Owner decided:** a global admin turns it on by hand at `/admin/age-rule`; deploying never does.
  No migration sets it to 1, and a missing setting now means off.
- The page refuses while database updates are waiting, no mail provider is filled in, or the queue
  sender, maintenance or compliance job has not run recently (`cron.last_run.*`, `auth/AgeRuleSwitch.php`,
  `utils/CronRuns.php`). It only shows, and cannot check: mail arriving, first-party marks, SAML
  attributes, `url.base`, legal points.
- The general settings editor refuses the switch. Turning off keeps deletion dates already set.
- Also fixed: the `tblPartners.companyName` fault (users "View details", which also asked for two
  activity columns that do not exist; feature override lists; custom tiers; admin Partners list).
- **Found, not fixed:** webhook delivery and `/partners/register` have the same fault (fixing them
  would switch on something that has never worked); partner ownership transfer **now works where the
  database has no root-admin triggers** (common on shared hosting; with the triggers it is refused,
  "Cannot remove last root admin"); setting a partner feature override fails (`modifiedAt` column); admin Partners
  "change tier" on admin Partners writes a missing column; the audit log viewer
  asks for `activityResult`/`activityDetails`, which do not exist.
- Tests (PHP 8.3 + MySQL 8.0): unit 928 with the 12 older errors; integration and security file by
  file 840 with 15 errors (older) and 2 failures, both passing alone (leftover rows between files; my
  test was then made to allow for it). `age_rule_e2e.py` 44 of 44, `age_check_e2e.py` 196 of 196,
  `app_logout_e2e.py` 174 of 174, `client_library_e2e.py` 79 of 79. **Not** tried: MariaDB, PHP 8.4,
  DreamHost, a real browser, a real mail provider, the web installer.

## Just landed on `claude/alpha-wip`: SAML fix, before-switch fixes and block 8 of 9 (#170)
Checked once by a second reviewer; its five findings are fixed (not re-checked). The switch `compliance.age_gate.enabled` stays **off**.

- **SAML attributes now arrive** (136ee31). Before going live, check what each SAML service is
  set to receive (no admin page: SQL in `CHANGELOG.md`).
- **Before-switch fixes** (eb0ea92): under-18 partner invoices show the first name; Ko-fi and
  Patreon partner webhooks carry no name, e-mail or user number (still not delivered); no
  last-name box on the account page.
- **Block 8** (27f7481): Admin → Users → "Close: under age"; Terms, Privacy, support FAQ, client
  guide, API description; `_docs/DPIA_AGE_RULE_DRAFT.md` (not legally checked, controller not
  named). No button undoes a closure: SQL in `_docs/setup/SECURITY_SETUP.md`.
- Tests (PHP 8.3 + MySQL 8.0): unit 928 with the 12 older errors; integration and security file
  by file 835 with 15 errors and 2 failures (older kinds); `age_check_e2e.py` 187 of 187,
  `app_logout_e2e.py` 174 of 174, `client_library_e2e.py` 79 of 79. **Not** tried: MariaDB,
  PHP 8.4, the web installer, DreamHost, a real browser (the new menu item was not clicked),
  real e-mail or providers.

## Just landed on `claude/alpha-wip`: queued e-mail is sent (#192)
Not checked by a second reviewer yet. **Deploying needs migration 069** (notes:
`_docs/setup/SECURITY_SETUP.md`), a mail provider, and cron running
`web/_scripts/process_email_queue.php` (exit 2 = queue unusable).
- **Owner decided:** drop all waiting mail. 069 marks every waiting or half-sent row cancelled
  (also mail set for later), only on the run that repairs the table.
- Very old queue layouts (no `replyToEmail`, `scheduledAt`, …) are refused, not repaired.
- Not tried: the live database, PHP 8.4, DreamHost, a real mail provider.

## Just landed on `claude/alpha-wip`: block 7 of 9, under-18 defaults and other companies' apps (#170)
Not checked by a second reviewer. The switch `compliance.age_gate.enabled` stays **off**.
**Deploying needs migration 070.**
With the switch off, one change: analytics is off until somebody turns it on (everyone).

- `auth/ChildDefaults.php`: no surname or photo to apps (ID token, userinfo, SAML, partner usage),
  no outside picture services, no last-name box, no organisation auto-join, analytics and marketing
  stay off. `AgeRule::mayUseApp()`: other companies' apps only if the parent allowed them
  (`ParentApproval::setOtherApps`, `tblParentApprovals.otherApps`); stopping signs those apps out.
- Limits: the e-mail claim (and SAML e-mail NameID) may hold a surname; an access token an app checks
  by itself lasts until it expires; SAML sessions already open at a service are not ended when the
  parent stops; organisation admin pages still show members' names and photos; what PayPal is sent
  was not checked; an age that was never asked is filtered as a child, but `mayUseApp()` leaves
  refusing it to the age check.
- The SAML fault found here (services got no attributes) is fixed above.
- Tests (PHP 8.3 + MySQL 8.0): unit 927 with the 12 older errors (one wrong-key decryption test
  failed once by chance, then passed 3 times); integration and security file by file 835 with 15
  errors and 5 failures: the older ones, plus `JwtAuthEndpointsTest` failing on and off, which the
  code before this block does too (random ports, #173); `app_logout_e2e.py` 174 of 174,
  `client_library_e2e.py` 79 of 79, `age_check_e2e.py` 161 of 161. **Not** tried: MariaDB, PHP 8.4, the web installer, DreamHost, a real
  browser or provider.

## Just landed: fixes from the block 5 check, then block 6 of 9 (#170)
Not checked by a second reviewer yet. Needs migrations 066, 067 and 068.

- **Check 20 fixes:** the approval row carries the account's dates (the parent can always withdraw);
  delete-and-cancel cannot push a waiting account's date back (`tblUsers.ageDeadline`).
- **Deletion job (was a live fault):** each account is read again under a row lock before deletion.
- **Block 6:** `auth/AgeCleanup.php`, run by `cron/maintenance.php` and `cron/compliance.php`;
  account deletion clears approvals and age columns; the export shows the approval date.
  What must be scheduled: `_docs/setup/SECURITY_SETUP.md`.
- **Choices for the owner:** "never e-mail me again" now lasts 5 years (it was for ever); a
  never-used approval is kept 7 days after its code lapses, so a new code can be asked for; an
  account withdrawn just before the child comes of age is still closed.
- **Still open:** who the data controller is; `/legal/privacy` and `/legal/terms` do not exist on
  the main site; if the switch is turned off again, waiting accounts keep their deletion date; the
  web server's access log records the parent's link; a child can give a second address of their
  own as the parent's.
- A new sign-up with a code is made as `waiting_parent`; `AgeGate::accountCreated()` ties the
  approval to it. A new place that creates accounts calls it after `forNewAccount()` and the insert.

Also still true:
- A new page that asks who is signed in another way than `requireLogin()`, `Auth::requireAuth()` or
  `SessionManager::isLoggedIn()` must call `Auth::stopIfAgeCheckDue()` (`AgeAccessGateTest` fails
  otherwise). A new place that creates accounts asks `AgeGate::forNewAccount()`.
- While due, these still work: sign-out, legal pages, export, deletion, data requests, and recording a
  payment already taken (`checkout/success.php`).
- Gaps: app access tokens already issued work until they expire (`userinfo`); there is no admin screen
  to undo a closure (support clears `ageStatus` and the deletion fields in the database); the SAML
  passive-request refusal has no test.
- The country ages have **not** been confirmed by a lawyer (Canada: Quebec's rule applied to all;
  India and Sri Lanka applied before they start in 2027).
- Found, not fixed (older faults): 45 pages redirect to `/auth/login.php`, which does not exist (partner
  and admin pages; also what somebody due for the age check gets there);
  `EmailQueueProcessor` calls `Database::affectedRows()`, which does not exist; `SIGNula.id/support/*`
  and `admin/blog-editor.php` load files that do not exist.
- Tests, PHP 8.3 + MySQL 8.0 (25 December 2026): unit 927 with the 12 older errors; integration and
  security, run one file at a time, 818 with 15 errors and 2 failures (older kinds, classes not loaded
  when a file runs alone, #173; plus one JWT test that failed once beside leftover test servers and
  passed alone twice); `app_logout_e2e.py` 174 of 174, `client_library_e2e.py` 79 of 79,
  `age_check_e2e.py` 105 of 105. **Not** tried: MariaDB, PHP 8.4, the web installer, DreamHost, a real
  browser, real e-mail.
- Unit and page tests leave `php -S` servers running, so send their output to a file, not a pipe.

## Earlier: client library and guide (checked, in `alpha` via PR #184)
- `clients/php/` (library, copy of the JWT files, example app, README), `_docs/IHYMNS_INTEGRATION.md`;
  the old public iHymns example is removed; `docs/oidc-native.php` samples check `state`.
- An independent check found faults in the example app, one small one in the library and four in the
  older public guides; all are fixed in the next commit (see `CHANGELOG.md`). That fix was re-checked and
  passed; small follow-ups were #183 (below).
- Checked on PHP 8.3 + MariaDB: 86 client unit tests; `_tests/e2e/client_library_e2e.py` 63 of 63
  against a real local SIGNula over TLS, including one Chromium run (needs Node + Playwright). The
  new tests were seen to fail with each fix removed. **Not** tried: PHP 8.1, Apache/DreamHost,
  Firefox, Safari, a phone (the Swift and Kotlin are not compiled). The changed public guide samples
  were not run.
- Still open: CI does not run PHPUnit.

## Follow-ups #183: done on `claude/alpha-wip`, not yet checked by a second reviewer
All five items (see `CHANGELOG.md`). PHP 8.3 + MySQL 8: 87 client unit tests;
`client_library_e2e.py` 79 of 79, which now also runs the quickstart and server guides' examples.

## Earlier: ready for the first app (PR #182, in `alpha`, checked by a separate agent)
- "Same app as..." on Admin → Our own apps gives a web and a phone client one user ID. Set it when
  registering the second one; it cannot be changed later.
- Partner admins cannot choose a sector or the "public" ID type; new apps no longer share IDs by host.
- Phone/desktop apps show "Continue to <app> as <name>?"; https websites still skip consent.
- Social sign-in, sign-up + e-mail confirmation and MFA now return to the app. (Then; passkeys since can.) Passkey and e-mailed
  sign-in links still go to the dashboard.
- Where a confirmed e-mail is required, `/oauth/authorize-idp` sends an unconfirmed account to
  `/verify-required` first (and since #181 so does everything else).
- Return addresses with an IP-style or single-word host are treated as phone apps (Continue page);
  registration is unchanged, so no registered app stops working.
- `Authorization` header passed to PHP (checked with local Apache 2.4 + FastCGI, not DreamHost).
  `jwks.json` answers 503 on a fault. No new migration.
- **Owner check at deployment:** apps registered earlier keep their user IDs. This read-only query
  lists any that already share them across owners, counting an app with no stored sector by its own
  `client:<id>` (expected: no rows):
  `SELECT sector, COUNT(DISTINCT owner) owners FROM (SELECT CAST(COALESCE(NULLIF(sectorIdentifier,''),
  CONCAT('client:', clientIdentifier)) AS BINARY) sector, COALESCE(partnerID,0) owner FROM
  tblOAuthClients WHERE subjectType = 'pairwise') c GROUP BY sector HAVING owners > 1;`
  Apps with `subjectType <> 'pairwise'` all receive the plain user number; list them separately.
- Tests on PHP 8.3 + MySQL 8: integration 727, 1 error and 6 failures, all in three older suites
  (#173): `DsarAdminActionsCallSiteTest` has a broken test method; the JWT endpoint and OIDC gate
  suites pick random ports 9000-9999 and fail on and off here, with and without these changes.
  Unit: the same 12 errors as before. Security suite 12 pass. Logout end-to-end: 174 of 174.

## Earlier: app logout (#165, PR #180)
Checked by a separate agent in four rounds; the last found no real problem. Tested over real HTTP on
PHP 8.3 + MySQL 8 (`_tests/e2e/app_logout_e2e.py`, 174 checks; needs a certificate naming both
`rp.test.example` and `internal.test.example`). Guide: `_docs/APP_LOGOUT.md`. **At deployment:** run
migration 063 and add a 5-minute cron job for `cron/logout-delivery.php`. Not tried: Apache/DreamHost,
PHP 8.4, a real app, a real SAML app. SAML applies the e-mail confirmation rule since #181.

"Remember me" (owner's choice): a change of network, browser language, accepted encodings or User-Agent
ends a sign-in and tells the apps, unless a valid "remember me" cookie for that session is present.

For the owner: by default a single sign-out revokes no `offline_access` refresh token (the standard);
`oidc.logout.revoke_offline_access` changes that. Without PHP `fastcgi_finish_request`, a dead app can hold
the sign-out page for some seconds: check DreamHost has it.

Emergency recovery (#175, PR #177) is in `alpha` and checked; run migration 062. Not yet tried on DreamHost.

## Next steps (tracked in #162)
| # | Task |
|---|---|
| 1 | Put the client library into iHymns (`_docs/IHYMNS_INTEGRATION.md`); nothing in iHymns is changed yet |
| 2 | Age rule, 13 and over (#170): all 9 blocks built, off; second check, then the owner turns it on; needed before new sign-ups go through SIGNula |
| 3 | Partner invitations (#179); Apple sign-in (#178); privacy work (#81, #101); secrets cleanup (#171) |
| 4 | Admin page faults (#172), tests (#173), MariaDB decision (#174) |
| 5 | #136 instruction-file audit, #137 polish audit |

Done and in `alpha`: installer (#94), first-party consent skip (#166), API description (#167),
database updates page (PR #176), emergency recovery (#175, PR #177; run migration 062).

## Owner actions
- Close the three secret-scanning alerts as "used in tests".
- #70 billing, #71 staging, #73 pen-test, #76 accessibility, #81 legal, #83–85 live credentials.

## Open questions
- Apple sign-in posts back from Apple's site, without our session cookie, so its state check cannot pass
  (read from the code, not tried against Apple): #178, needed before Apple sign-in is enabled.
- The 5 October request ended "Also find …" (#136): what should it have said?
- Data controller (with a lawyer). Support MariaDB (#174)?
- #170: a lawyer to confirm the country ages.
