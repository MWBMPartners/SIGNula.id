# 🧠 SIGNula.id — Lasting memory (facts & decisions)

> Short, durable facts that don't change often. Live progress is in `HANDOFF.md`;
> rules are in `STANDING_RULES.md`. Update this when a decision is made.

## Project
- Universal single-sign-on account system ("SIGNula ID"). PHP 8.4 (min 8.3), MySQL/MariaDB via
  MySQLi prepared statements, hosted on Dreamhost shared hosting (no command line / Composer in
  production — libraries are copied into the repo). Full brief: `.claude/CLAUDE.md`.
- Version `2.8.0-beta` (see `VERSION`).
- API description: `web/public_html/api/docs/openapi.yaml`; browsable page:
  `web/public_html/api/docs/swagger/` (loads from CDN; self-hosted backup copy still missing).

## Branches & process
- Four tiers: `alpha ▸ beta ▸ release-candidate ▸ main`. `main` is protected.
- Security fixes on `main` are auto-copied to the other tiers (`.github/workflows/backport.yml`).
- All GitHub Actions jobs use `runs-on: ubuntu-latest` (PR #128).
- From 2026-09-23: **no PR stacking** — one working branch, one PR into `alpha` later.
- Cloud sessions can only push to their own `claude/...` branch. Current working branch:
  `claude/review-merge-branches-main-ckh2sr` (24 Sep). Since 23 Dec it is `claude/alpha-wip` (below).
- 23 Sep: Dependabot library updates were merged by the owner's account (Salem874) into
  **all three** lower tiers (`alpha` #110/#116, `beta` #111/#126, `release-candidate` #117/#127).
  13 Oct: owner merged PR #130 into `main` (same updates; #93/#118 closed), so all four tiers match on these.
- Security/priority order (owner, 2 Nov): security reviews go to the top of the queue, e.g. #135
  (CVE-2026-111497 "HTTP2Shell", a Brotli decompression bug). Result 2 Nov: app code NOT vulnerable
  (no CURLOPT_ENCODING / Accept-Encoding anywhere; live test proved curl/streams don't decode br).
  Composer sets CURLOPT_ENCODING "" so dev machines/CI depend on patched system libbrotli.
  Keep it that way: don't add CURLOPT_ENCODING '' / 'br' to app code without a reason.
- Cloud-session network: cve.org, nvd.nist.gov, claude.dev and most security news sites are
  **blocked**; Anthropic's docs site (platform.claude.com) and GitHub are reachable.

## 🐕 Watchdog (owner rule 11, 2026-09-24 — issue #129)
- Every background job (helper agent, PR checks/CI, merge, backport, long command) gets a
  watchdog: log it in HANDOFF.md "⏱️ Jobs in flight", wait until it finishes, check the
  **real** result, and only then continue the queue.
- Start of every session: `.claude/hooks/session-watchdog.sh` runs automatically
  (SessionStart hook in `.claude/settings.json`; offline, never fails, bash 3.2-safe).
  Other AI tools run it by hand.
- Use in-session background timers/loops. The owner declined scheduled "remind me later"
  messages in an earlier session, so don't rely on them without approval.

## Model / tool routing (owner decision 2026-09-23)
- Deep analysis + planning: **Opus, one agent at a time** (replaces the old "Fable" rule).
- Building: Sonnet or Haiku; Opus only for complex builds.
- Review: Codex, loop until clean. Cross-check with a different AI than the one that built it.
- If a tool is unavailable/out of credit → switch to another, switch back later + full review.

## Switched-off-by-default features (owner must turn on)
- SAML (`saml.enabled=0`), age-gate, retention purge, entitlement enforcement (shadow mode),
  billing (test mode only; live keys = owner, issue #70).

## Environment notes
- Cloud sessions: Codex and dev-team plugins are **not installed** in the cloud container (owner OK with this, 2026-09-23);
  Codex reviews run from the owner's Mac.
- The live handoff is `HANDOFF.md` at the **top of the project** (owner decision 2026-09-23) so any
  AI tool can find it. Old versions go in `.claude/archive/`.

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
- Services using SIGNula.id keep their own local accounts; SIGNula is an extra option (rule 15).
- Phone/desktop apps never skip consent: one-tap "Continue" page. Https websites do (rule 14).
- Apps share user IDs only through "Same app as..." (super admin, same owner, set at registration).

## Age rule (#170, owner decisions 2026-12-25)
- Everyone, existing accounts included (asked once). Date of birth checked, never kept. Minimum 13;
  where a country sets a higher consent age, 13 to 15 needs a parent. Open to 13+ without waiting for
  legal advice (review still wanted). First-party apps apply 13 to their own local accounts too;
  public content stays usable without an account. Apps are not told ages.
- All 9 blocks built (plan on #170). Owner: the switch `compliance.age_gate.enabled` is turned on by
  hand only, at `/admin/age-rule` (`AgeRuleSwitch.php`); deploying must never turn it on, so no
  migration sets 1 and a missing setting means off. Checklist `_docs/setup/AGE_RULE_GO_LIVE.md`. Rule: `web/private_html/auth/AgeRule.php`;
  sign-up side: `AgeGate.php` and `/age-check` (block 2). Any new place that creates accounts asks
  `AgeGate::forNewAccount()`. Existing accounts (block 3): a new page that finds the signed-in person
  without `requireLogin()`, `Auth::requireAuth()` or `SessionManager` calls `Auth::stopIfAgeCheckDue()`.
- Outside the UK and EU: 13 except the countries listed on #170 (migration 065; lawyer to confirm). A new place that needs to know if
  someone is a child asks `AgeRule::isOn()`, `ready()` and `isChild()`.
- Parents' approval (block 4): `ParentApproval.php`, migration 066. No ActivityLogger for parent
  actions; no child-typed text or names in its e-mails.
- Pages (block 5): `/parent-approval` and the parent steps on `/age-check`. After inserting an account
  call `AgeGate::accountCreated()`. Parent links and codes must stay out of logs and sessions
  (only a redeemed ticket goes in the session).
- Scheduled work (block 6): `auth/AgeCleanup.php`, run by both cron files; migration 068 keeps a
  waiting account's date in `tblUsers.ageDeadline`. Deletion looks again under a row lock
  (`permanentlyDeleteAccount($id, true)`); lock the account row before writing an approval.
- Block 8: admins close an under-age account with `AgeGate::closeByAdministrator()` (Admin → Users);
  it cancels parents' approvals. The Terms, Privacy section 10, parent page and
  `_docs/DPIA_AGE_RULE_DRAFT.md` state the rule's ages and periods: change them with the code.
- New test users set `ageStatus='adult'`.
- Under-18 (block 7): profile details leaving SIGNula go through `auth/ChildDefaults.php` (no surname
  or photo; e-mail still given). A new output of names or photos to apps or partners uses it; a new
  way of issuing or honouring an app token asks `AgeRule::mayUseApp()`. The parent's choice for other
  companies' apps is `tblParentApprovals.otherApps` (migration 070). Apps must be correctly marked
  `isFirstParty`. Organisation admin pages still show members' names and photos (not an app).

## E-mail queue (#192, fixed 2026-12-25)
- Sender: `web/_scripts/process_email_queue.php` (not `EmailQueueProcessor.php`). Needs migration 069.
  Exit 0 well, 1 a message failed, 2 queue unusable. A database lock allows one sender at a time.
- Owner decision: all mail waiting at the fix is dropped. 069 cancels every waiting or half-sent row,
  only on the run that repairs the table.
- Tests: `_tests/Integration/Email/EmailQueueSenderTest.php` runs the real sender against a mail stand-in.

## Logging (#186)
- Use `app_log()`, never `error_log()`. Never put names, e-mail addresses, tokens or codes in a log
  message; use the user number. `utils/LogScrubber.php` cleans what reaches the logs.
- Owner decision (2026-12-28): log data already stored is kept (no deleting or rewriting for privacy).
  Log files are dated per day (`LogScrubber::datedFile`); `utils/LogRetention.php` deletes old logs.
- Activity/security logs are deleted by `LogRetention::database()` (migration 072). Add every new
  activity type to a list there (`LogTypesAreClassifiedTest` fails otherwise). Only `ORDINARY_TYPES`
  go with the plan's period; unlisted types get 7 years. Never shorter than the pricing page sells.

## Signed-in checks (#181, 28 Dec)
- `web/private_html/auth/SignInGate.php` is the one rule for "signed in but may not be used yet"
  (age question, confirm e-mail first). A new signed-in page uses `Auth::requireAuth()` or
  `Auth::stopIfSignInHeld()`; anything issuing a token, code or assertion asks `SignInGate`.

- 2026-12-29: API documentation is for signed-in people only (served through PHP from `web/private_html/api/docs/`); `/api/v1` is not offered to outside developers. Endpoint changes must update the OpenAPI file there.

## Signing in (#203, #204)
- Passkeys are discoverable and check the person; challenges are base64url and tied to the browser session.
- Anything that adds a way into an account asks `Auth::signedInRecently()` (10 minutes) and sends people to
  `Auth::reauthUrl()`; add the return address to `Auth::isReauthReturn()`.
- Browser test: `_tests/e2e/passkey_e2e.py`. Never run it on a live copy.
- Use `Auth::canConnectProvider()` wherever a sign-in provider is offered, started, comes back or counts as a way in.

## Checkout renewal choice (#220 step 4, 2026-12-30)
- Price and words at checkout come from `web/private_html/payments/CheckoutTerms.php` only; they are recorded in
  `tblRenewalChoices`. Change the wording there when a cancel button (step 6) or withdrawal button (step 9) exists.

## Daily provider check (#220 step 5, 2026-12-31)
- `SubscriptionBilling::dailyCheck()` (run by `cron/billing.php` before expiry) is the one reconciliation with
  PayPal and Stripe. It writes only what the provider confirms.
- A cancelled plan stays cancelled, except one cancelled for non-payment (`SubscriptionRenewals::UNPAID_REASON`).
- `BillingScheduler` must never charge a plan that PayPal or Stripe bills.

## VAT (#234, 2026-12-31)
- VAT and price listing are settings, changed only at `/admin/payments/vat`. `price`/`amount` everywhere is the
  full sum the buyer pays; `web/private_html/payments/Vat.php` is the only place a rate is applied.
