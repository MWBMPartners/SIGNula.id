# 🤝 SIGNula.id — Session Handoff (live status)

> **For every AI tool.** Read `.claude/STANDING_RULES.md`, then this file.
> Older history: `.claude/archive/` (latest: `HANDOFF_2026-12-31.md`).

_Last updated: 2026-12-31 · working branch `claude/alpha-wip` (from `alpha`)_

## Where we are
- `alpha` has the first roll-out fixes (PR #169) on the old-branch work (#160), and the automatic renewal work
  up to 63ccfd2. `beta`, `release-candidate` and `main` do not.
- Tested on PHP 8.3 with MariaDB (older work also MySQL 8). **Not** tested on PHP 8.4, DreamHost/Apache, or real
  email, payment or sign-in providers. Deploying needs migrations 051 to 081.
- PayPal, crypto, app password sign-in and API registration are off.
- Standing test failures: #173. Also seen on unchanged code: `testNothingMoreIsSoldWhileAPaidPlanRuns`
  (`PaymentWebhookPagesTest`, a missing tier in a database loaded this way) and the CORS tests in
  `Unit/API/ResponseTest` fail now and then. Some unit tests leave `php -S` servers running.

## Decisions (#162)
Domain signula.id · social linking: admin setting, default sign in first · first-party **websites** skip
consent; phone/desktop apps ask one tap (rule 14) · services keep their own local accounts (rule 15) · first integration: iHymns · lock-out 15 minutes, growing · apps never collect
passwords · minimum age 13 · different user ID per app.

## ⏱️ Jobs in flight
None.

## Automatic renewal (#220): where it stands
Plan: **`_docs/AUTOMATIC_RENEWAL_PLAN.md`** (read it before touching billing). Setup:
`_docs/setup/BILLING_SETUP.md`. Steps 1 to 6 are built. Step 5 (the daily check, unfinished sign-ups, cancelled
plans staying cancelled) is on `claude/alpha-wip` and **has had no independent check or second review**.
Stand-in providers only. **Next: step 7** (the card choice at checkout; #222, #223, #224 first).
Follow-ups: #225, #230.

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
