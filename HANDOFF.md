# 🤝 SIGNula.id — Session Handoff (live status)

> **For every AI tool.** Read `.claude/STANDING_RULES.md`, then this file.
> Older history: `.claude/archive/`.

_Last updated: 2026-12-25 · working branch `claude/alpha-wip` (from `alpha`)_

## Where we are
- `alpha` has the first batch of roll-out fixes (PR #169) on top of the old-branch work (#160).
  `beta`, `release-candidate` and `main` do **not** have these fixes yet.
- Tested on PHP 8.3 with MySQL 8 and MariaDB. **Not** tested on PHP 8.4, DreamHost/Apache, or real
  email, payment or sign-in providers. Deploying needs migrations 051 onwards.
- App password sign-in and API registration are off by default.
- Standing test failures: #173.

## Decisions (#162)
Domain signula.id · social linking: admin setting, default sign in first · first-party **websites** skip
consent; phone/desktop apps ask one tap (rule 14) · services keep their own local accounts (rule 15) · first integration: iHymns · lock-out 15 minutes, growing · apps never collect
passwords · minimum age 13 · different user ID per app.

## ⏱️ Jobs in flight
None.

## Just landed on `claude/alpha-wip`: age rule, gap fixes for block 4, then block 5 of 9 (#170)
Neither is checked by a second reviewer yet. The switch `compliance.age_gate.enabled` stays **off**.
**Next: block 6** (clean-up jobs). Plan and the owner's answers: comments on #170. Needs migrations
066 and 067.

**Block 5:** `/parent-approval` (all the parent's buttons, including withdraw, undo and lost link),
the ask and code steps on `/age-check`, deletion date for waiting accounts, second e-mail to the parent.
- A new sign-up with a code is made as `waiting_parent`; `AgeGate::accountCreated()` ties the approval
  to it. A new place that creates accounts calls it after `forNewAccount()` and the insert.
- **Open:** who the data controller is (the page names the company from
  `payment.invoice.company_name` and the contact from `support.email_address`; a lawyer should read
  the page wording). `/legal/privacy` and `/legal/terms` still do not exist on the main site.

**Block 6 must:** clear out lapsed, declined, cancelled and withdrawn rows (the parent page says this
is not automatic yet); close accounts withdrawn more than `compliance.age_gate.close_days` ago; check
the deletion job handles waiting accounts (they carry `deletionReason = 'age_rule'`).
- Also block 6: approvals whose code was never used; rows of deleted accounts (they keep the parent's
  encrypted address and still count towards the six).
- The e-mail queue holds the parent's address and a working link until it is cleared (30 days, or for
  ever if the queue clean-up is not run).
- If the switch is turned off again, accounts already waiting keep their deletion date.
- The web server's access log records the parent's link.
- A parent can only be matched by address: the child can still give a second address of their own.

Also still true:
- A new page that asks who is signed in another way than `requireLogin()`, `Auth::requireAuth()` or
  `SessionManager::isLoggedIn()` must call `Auth::stopIfAgeCheckDue()` (`AgeAccessGateTest` fails
  otherwise). A new place that creates accounts asks `AgeGate::forNewAccount()`.
- While due, these still work: sign-out, legal pages, export, deletion, data requests, and recording a
  payment already taken (`checkout/success.php`).
- Gaps: app access tokens already issued work until they expire (`userinfo`); there is no admin screen
  to undo a closure (support clears `ageStatus` and the deletion fields in the database); the SAML
  passive-request refusal has no test. Account anonymisation does not clear the three age columns.
- The country ages have **not** been confirmed by a lawyer (Canada: Quebec's rule applied to all;
  India and Sri Lanka applied before they start in 2027).
- Found, not fixed (older faults): 45 pages redirect to `/auth/login.php`, which does not exist (partner
  and admin pages; also what somebody due for the age check gets there);
  `EmailQueueProcessor` calls `Database::affectedRows()`, which does not exist; `SIGNula.id/support/*`
  and `admin/blog-editor.php` load files that do not exist.
- Tests, PHP 8.3 + MySQL 8.0: unit 927 with the 12 older errors; integration and security, run one file
  at a time, 780 with 15 errors and 1 failure, the same kinds as before this work (classes not loaded
  when a file runs alone, #173); `app_logout_e2e.py` 174 of 174, `client_library_e2e.py` 79 of 79,
  `age_check_e2e.py` 70 of 70. **Not** tried: MariaDB, PHP 8.4, the web installer, DreamHost, a real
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
- Social sign-in, sign-up + e-mail confirmation and MFA now return to the app. Passkey and e-mailed
  sign-in links still go to the dashboard.
- Where a confirmed e-mail is required, `/oauth/authorize-idp` sends an unconfirmed account to
  `/verify-required` first. Passkey, e-mailed-link and social sign-in still do not apply that rule
  themselves (only password sign-in and `Auth::requireAuth()` pages do).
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
PHP 8.4, a real app, a real SAML app. SAML sign-in does not apply the e-mail confirmation rule yet (#181).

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
| 2 | Age rule, 13 and over (#170): blocks 1 to 5 of 9 built; next block 6; needed before new sign-ups go through SIGNula |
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
