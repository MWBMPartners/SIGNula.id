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
App logout (#165) built on `claude/alpha-wip`, tested over real HTTP on PHP 8.3 + MySQL 8
(`_tests/e2e/app_logout_e2e.py`, `_docs/APP_LOGOUT.md`, migration 063). An independent review found five
problems; they were fixed. A second check then found two real and three minor problems, also fixed
A third check then found two real problems (an expired partner invitation could still be accepted; a
repeated parameter in a SAML redirect request got round the signature check) and minor ones; those are
fixed (e2e 174 passed). Waiting for: a check of this round; Apache/DreamHost; a real relying party and SAML
app. Still open from that check: sending and withdrawing partner invitations fail (missing columns),
`/partners/dashboard` answers 500, and accepting does not require a verified e-mail address. #165 not yet updated. Needs cron `logout-delivery.php` every 5 minutes.
The e2e now needs a certificate naming both `rp.test.example` and `internal.test.example`.

Confirmed by the owner ("remember me"): the fingerprint check counts a change of network, browser
language, accepted encodings or User-Agent. With "remember me" the person stays signed in (session left
open, apps not told); without it the session is closed and apps are told.

For the owner: one sign-out keeps `offline_access` refresh tokens (the standard), and apps only get refresh
tokens with that scope, so by default a single sign-out revokes none
(`oidc.logout.revoke_offline_access` changes it). Without PHP `fastcgi_finish_request`, a dead app can hold
a sign-out page for some seconds: check DreamHost has it.

Emergency recovery (#175) built and tested on PHP 8.3 + MySQL 8 (`/recover`, `_docs/BREAK_GLASS_RECOVERY.md`,
migration 062). Waiting for: an independent review; a try on Apache/DreamHost. #175 not yet updated.

## Next steps (tracked in #162)
| # | Task |
|---|---|
| 1 | Review the emergency recovery, global admins only (#175) |
| 2 | Review app logout (#165), then the iHymns client library and guide |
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
  (read from the code, not tried; older than app logout). Needs its own fix before Apple sign-in is enabled.
- The 5 October request ended "Also find …" (#136): what should it have said?
- Data controller (with a lawyer). Support MariaDB (#174)?
