# 🤝 SIGNula.id — Session Handoff (live status)

> **For every AI tool.** Read `.claude/STANDING_RULES.md`, then this file.
> Older history: `.claude/archive/`.

_Last updated: 2026-12-23 · working branch `claude/alpha-wip` (from `alpha`)_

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
None. The second batch (#94 installer, #166 our own apps, #167 API description; migration 061) is
committed on `claude/alpha-wip` and **awaits its review**. It was checked on PHP 8.3, MySQL 8 and a
local Apache, not on DreamHost.

Since then: fixes for installing on hosts that refuse database events, upgrading from the web
(`/admin/database-updates`), the install guide and two admin page faults. **Also awaiting review.**
Names of apps saved before this change may still show `&amp;`; saving the corrected name fixes it.
Also tightened permission checks on admin pages (`AdminPageAccessTest`). **Also awaiting review.**

## Before the first app connects
Turn on `oidc.enabled` (no working admin page for it, #172) and create the signing key on
`/admin/oauth-clients`. App redirect schemes must be reverse-domain (e.g. `app.ihymns.signin:/callback`).

## Next steps (tracked in #162)
| # | Task |
|---|---|
| 1 | Review the second batch, then try the installer on a real hosting account (#94) |
| 2 | Integration for iHymns: app logout (#165), client library and guide |
| 3 | Age rule (#170), privacy work (#81, #101), secrets cleanup (#171) |
| 4 | Admin page faults (#172), tests (#173), MariaDB decision (#174) |
| 5 | #136 instruction-file audit, #137 polish audit |

## Owner actions
- Close the three secret-scanning alerts as "used in tests".
- #70 billing, #71 staging, #73 pen-test, #76 accessibility, #81 legal, #83–85 live credentials.

## Open questions
- The 5 October request ended "Also find …" (#136): what should it have said?
- Data controller (with a lawyer). Support MariaDB (#174)?
