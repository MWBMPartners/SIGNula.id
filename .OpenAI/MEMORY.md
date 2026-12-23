# 🧠 Codex / OpenAI memory — SIGNula.id

This mirrors `.claude/MEMORY.md` (kept in sync; if they differ, the more recent one wins
and the other should be updated).

- Last synced: 2026-09-23 — standing rules revised; handoff kept at `HANDOFF.md` (top of the project) so any AI tool can use it.
- Working branch: `alpha` (pending owner answer Q1 in the handoff).
- Open PRs: #118, #93 (automatic library updates, both already merged into `alpha`).
- Next queue: owner's Codex review → thorough docs update → self-hosted Swagger UI backup
  files → tidy PRs #118/#93 → sync `beta`/`release-candidate` → #94, #101.
- Switched off by default: SAML, age-gate, retention purge, entitlement enforcement;
  billing is test-mode only.
- The domain is **signula.id** (not signulo).
- Social sign-in matching an existing email: an admin setting, default "ask them to sign in first".
  Microsoft and Facebook never link automatically.
- First-party apps skip consent; see standing rule 14. First integration: **iHymns**.
