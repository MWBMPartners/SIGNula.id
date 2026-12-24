# 🧠 Codex / OpenAI memory — SIGNula.id

This mirrors `.claude/MEMORY.md` (kept in sync; if they differ, the more recent one wins
and the other should be updated).

- Last synced: 2026-09-24 — added standing rule 11 "Watchdog" (issue #129); handoff kept at `HANDOFF.md` (top of the project) so any AI tool can use it.
- Working branch: `claude/review-merge-branches-main-ckh2sr`, built on `alpha` (cloud sessions can only push to their own branch; owner question Q1 still open).
- **Watchdog (rule 11):** at the start of every session run `bash .claude/hooks/session-watchdog.sh`
  and confirm every row in HANDOFF.md "⏱️ Jobs in flight". Log each background job there when
  it starts, and don't move on until its real result is confirmed.
- `beta` / `release-candidate` already contain all of `main` + the 23 Sep library updates (found 24 Sep).
- Open PRs: #118, #93 (automatic library updates, both already merged into `alpha`).
- Last checked 2026-11-02: `main` = PR #130 (library updates; #93/#118 closed). Open: #131–#134 (PHPUnit 10 → 13, one per tier).
- Next queue: #135 CVE-2026-111497 "HTTP2Shell" security review → #136 AI-instruction audit (report first,
  no edits until approved) → #137 polish audit + standing rule → Codex review → thorough docs update →
  self-hosted Swagger UI backup files → PHPUnit PRs #131–#134 → #94, #101.
- Switched off by default: SAML, age-gate, retention purge, entitlement enforcement;
  billing is test-mode only.

## Owner decisions, 2026-12-23
- One working branch: `claude/alpha-wip` (answers handoff Q1). Deep planning: Opus, high effort.
- Decisions are asked as Claude Questions; a GitHub issue for all work; commit after each block.
- Goal: make SIGNula.id ready to integrate with our own apps first (WebMS-Intra, Go2My.Link,
  CueRCode, iHymns, NetPLAYERapp), with a working, documented API.
- The domain is **signula.id** (not signulo).
- Social sign-in matching an existing email: an admin setting, default "ask them to sign in first".
  Microsoft and Facebook never link automatically.
- First-party apps skip consent; see standing rule 14. First integration: **iHymns**.

## App logout (#165)
- All session-ending paths go through `LogoutService` (`sessionsEnded`, `everythingEnded`,
  `accountClosed`). A new way of ending a session must call it.
  Simple expiry sends nothing. Own sign-out links must use `SecurityUtils::logoutUrl()`.
- One sign-out keeps `offline_access` refresh tokens (setting `oidc.logout.revoke_offline_access`).
- Front-channel logout is not offered (third-party cookie blocking makes it unreliable).

## Sign-in decisions (owner, 2026-12-24)
See `.claude/STANDING_RULES.md` rules 14 and 15 (consent on phone apps; local accounts stay).
