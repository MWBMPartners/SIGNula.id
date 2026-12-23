# 🤝 SIGNula.id — Session Handoff (live status)

> **For every AI tool.** Read `.claude/STANDING_RULES.md`, then this file.
> Older history: `.claude/archive/HANDOFF_2026-11-02.md`.

_Last updated: 2026-12-23 · working branch `claude/alpha-wip`_

## Where we are
- CodeQL fixes merged into all four tiers (#132, #153–#159); CI passed on each.
- The work from the four old branches is on `claude/alpha-wip`, waiting for its PR into `alpha`.
  `autopilot/2026-06-30` and `claude/universal-login-system-…` had nothing extra.
- Three secret-scanning alerts were placeholder values, now replaced. The owner still has to
  close the alerts on GitHub ("used in tests"); they stay in git history.

- API fix batch on `claude/alpha-wip` (commits `6a044a3` to `c86d68a`): the REST API loads,
  its account, MFA and preference routes work, and account linking through the API refuses.
  Not yet reviewed by Codex.
- Fixes for the independent check of this branch (all High and Medium findings, plus social
  secrets, `/mfa/setup`, code replay and unlinking), one commit per fault from `9843913`.
  New page tests in `_tests/Integration/Pages/` drive the real pages. Migration 060 added.
- Still to fix: the organisation dashboard always redirects; the admin settings page appears to
  save secret values unencrypted (they are then read as empty); email and payment code decrypts
  some settings a second time.

## Goal now
Make SIGNula.id ready to integrate with our own apps first (WebMS-Intra, Go2My.Link, CueRCode,
iHymns, NetPLAYERapp), with a working, documented API, to current security and privacy standards.

## ⏱️ Jobs in flight (rule 11)
| Started | Job | Where to check | Status |
|---|---|---|---|
| 2026-12-23 | Opus review of codebase, API, security, privacy and issues → roll-out plan | the Claude session | running |

## Next steps
| # | Task | Status |
|---|---|---|
| 1 | PR `claude/alpha-wip` → `alpha`, green checks, merge | in progress |
| 2 | Roll-out plan: review, raise/update issues, ask the owner's decisions | in progress |
| 3 | Build the plan's work packages | queued |
| 4 | Carried over: #136 instruction-file audit (report first), #137 polish audit, #151 30-day sign-in, self-hosted Swagger UI backup files, #94, #101 | queued |
| 5 | Owner-only: #70 billing, #71 staging, #73 pen-test, #76 accessibility, #81 legal, #83–85 live credentials/cron, #102 Dependency graph, #135 hosting patch check | owner |

## Open questions
- Which domain spelling is right, **SIGNula** or **SIGNulo** (#137)?
- The 5 October request ended "Also find …" (#136): what should it have said?
