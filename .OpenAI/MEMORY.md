# 🧠 Codex / OpenAI memory — SIGNula.id

This mirrors `.claude/MEMORY.md` (kept in sync; if they differ, the more recent one wins
and the other should be updated).

- Last synced: 2026-12-25 — working branch is `claude/alpha-wip` (the branch lines just below are old). Added the age rule decisions at the end.
- Earlier sync: 2026-09-24 — added standing rule 11 "Watchdog" (issue #129); handoff kept at `HANDOFF.md` (top of the project) so any AI tool can use it.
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

## Age rule (#170, owner decisions 2026-12-25)
- Everyone, existing accounts included (asked once). Date of birth checked, never kept. Minimum 13;
  where a country sets a higher consent age, 13 to 15 needs a parent. Open to 13+ without waiting for
  legal advice (review still wanted). First-party apps apply 13 to their own local accounts too;
  public content stays usable without an account. Apps are not told ages.
- Built in 9 blocks (plan on #170); the switch `compliance.age_gate.enabled` stays off until block 9
  and the owner says so. Rule: `web/private_html/auth/AgeRule.php`;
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
- Block 9: the switch is changed only at `/admin/age-rule` (`auth/AgeRuleSwitch.php`), by hand (owner);
  no migration sets it on and a missing setting means off. Scheduled jobs record `cron.last_run.*`.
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
