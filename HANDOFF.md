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

## Just landed on `claude/alpha-wip`: age rule, block 2 of 9 (#170), not yet checked by a second reviewer
New sign-ups: `web/public_html/age-check.php`, `web/private_html/auth/AgeGate.php`; the sign-up page,
social sign-up, `Auth::register()` and API registration obey it. The old parental-consent code is deleted.
The switch `compliance.age_gate.enabled` stays **off** (with it off, sign-up is as before). Plan and the
owner's answers: comments on #170. **Next: block 3.** Block 1 (in `alpha`): migration 064, `AgeRule.php`.

- **Waiting on the owner:** the country ages. Only UK, EU and EEA countries have their own; every other
  country currently gets 13, and the owner is being asked. The EU/EEA ages are from the plan and were not
  checked against each country's law.
- A new place that creates accounts must ask `AgeGate::forNewAccount()` (`AccountCreationGateTest` fails
  otherwise). The web installer's first administrator is the one exception.
- Choices made while building: a date that is not real or is in the future is asked again; a refused
  browser still signs in to existing accounts; a pass is kept after a failed sign-up and used up by a
  successful one; `tblParentalConsents`, `tblUsers.dateOfBirth` and the token setting are left unused.
- Account anonymisation does not clear `ageStatus`, `childUntil`, `parentUntil` yet.
- Tests, PHP 8.3 + MySQL 8.0: unit 904 with the 12 older errors; integration 722 with 1 older error
  (`DsarAdminActionsCallSiteTest`); security 12; `app_logout_e2e.py` 174 of 174; `client_library_e2e.py`
  79 of 79; new `age_check_e2e.py` 70 of 70 (stand-in for Google; needs port 443 and two hosts entries).
  One unit and two JWT tests failed once on a random-port clash and passed alone (#173). **Not** tried:
  MariaDB, PHP 8.4, the web installer, DreamHost, a real browser, a real provider.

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
| 2 | Age rule, 13 and over (#170): blocks 1 and 2 of 9 built; next block 3; needed before new sign-ups go through SIGNula |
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
- #170: what age should apply outside the UK, EU and EEA (13 at present)?
