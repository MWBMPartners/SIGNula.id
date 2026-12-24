# 🤝 SIGNula.id — Session Handoff (live status)

> **For every AI tool.** Read `.claude/STANDING_RULES.md`, then this file.
> Older history: `.claude/archive/`.

_Last updated: 2026-12-24 · working branch `claude/alpha-wip` (from `alpha`)_

## Where we are
- `alpha` has the first batch of roll-out fixes (PR #169) on top of the old-branch work (#160).
  `beta`, `release-candidate` and `main` do **not** have these fixes yet.
- Tested on PHP 8.3 with MySQL 8 and MariaDB. **Not** tested on PHP 8.4, DreamHost/Apache, or real
  email, payment or sign-in providers. Deploying needs migrations 051 onwards.
- App password sign-in and API registration are off by default.
- Standing test failures: #173.

## Decisions (#162)
Domain signula.id · social linking: admin setting, default sign in first · first-party apps skip
consent (rule 14) · first integration: iHymns · lock-out 15 minutes, growing · apps never collect
passwords · minimum age 13 · different user ID per app.

## ⏱️ Jobs in flight
None.

## Just landed: app logout (#165, PR #180)
Checked by a separate agent in four rounds; the last found no real problem. Tested over real HTTP on
PHP 8.3 + MySQL 8 (`_tests/e2e/app_logout_e2e.py`, 174 passed; needs a certificate naming both
`rp.test.example` and `internal.test.example`). Guide: `_docs/APP_LOGOUT.md`. **At deployment:** run
migration 063 and add a 5-minute cron job for `cron/logout-delivery.php`. Not tried: Apache/DreamHost,
PHP 8.4, a real app, a real SAML app.

"Remember me" (owner's choice): a change of network, browser language, accepted encodings or User-Agent
ends a sign-in and tells the apps, unless a valid "remember me" cookie for that session is present.

For the owner: by default a single sign-out revokes no `offline_access` refresh token (the standard);
`oidc.logout.revoke_offline_access` changes that. Without PHP `fastcgi_finish_request`, a dead app can hold
the sign-out page for some seconds: check DreamHost has it.

Emergency recovery (#175, PR #177) is in `alpha` and checked; run migration 062. Not yet tried on DreamHost.

## Next steps (tracked in #162)
| # | Task |
|---|---|
| 1 | iHymns client library and setup guide |
| 2 | Partner invitations: send, withdraw, remove, dashboard (#179); Apple sign-in (#178) |
| 3 | Age rule (#170), privacy work (#81, #101), secrets cleanup (#171) |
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
