# Plan: make paid plans real (SIGNula.id)

**Status (2027-01-01): waiting for the owner's decisions (end of this file). No limit has been built.**
Only item 8 (the prerequisite: partner sign-up, keys, dashboard, invitations, change tier; #179) is built; the
"What is true today" section below describes the code before that.
Read from the code and migrations on `claude/alpha-wip`. Written without running pages, tests or a database. Paths are from the top of the project.

## What is true today
1. **Buying a plan changes only how long ordinary activity history is kept** (`LogRetention.php`). Nothing else reads the purchase.
2. **A central check exists but nothing calls it.** `web/private_html/billing/Entitlements.php` has `has/limit/withinLimit/require`, a log-only mode and "allow on error". It is off: 048 set `entitlements.enforcement_enabled=true`, but `log_only=true` and the `entitlement_enforcement` toggle is 0.
3. **Three faults would appear if it were simply switched on:**
   - For a partner (customer organisation) it searches `tblSubscriptions.partnerID`, which checkout never fills. Every paying partner would count as Free.
   - Basic, Premium and Platinum have no `tblPlanFeatures` rows, so most values fall to the Free defaults.
   - Its optional APCu cache can hide a new purchase for 5 minutes.
4. **Two limits do work, but from an admin-set label (`accountTier`), not the purchase:**
   - API speed (`RateLimitMiddleware::getTier`).
   - Partner team size (`AccessControl::getMaxTeamMembers`). Its callers read `tblPartners.tier`, which does not exist. So inviting should fail with a database error, and the team page always shows 5.
5. **A customer has nothing to use a plan on.** `web/public_html/partners/register.php` writes columns that do not exist, and I found no other page that creates a partner. `partners/api-keys.php`, `partners/dashboard.php` and "change tier" in `admin/partners/list.php` have the same kind of fault. Nothing calls `Organization::create()`.
6. **Flat limits for everyone:** 10 API keys and 10 webhook addresses per partner (outgoing webhooks are off). App registration has no limit.

## What is sold, and what exists
Eight plans are active on `/pricing`: Free, Basic £9.99, Premium £29.99, Pro £49.99, Platinum £79.99, Enterprise £99.99 (012-era set), plus Starter £19 and Business £149 (switched on by 048). Enterprise "unlimited" costs less than Business. `SIGNula.com/pricing.php` shows six, with its own hand-typed list.

| Claim | Reality |
|---|---|
| Team members 5/10/25/50/200/unlimited | Exists; broken as above |
| API calls a month | Not enforced. Hourly limits exist: 1,000/10,000/50,000/100,000 |
| Activity history 30 d/90 d/1 y/2 y/unlimited | **True and enforced** |
| MFA, passkeys | True, free to all |
| "2 OAuth providers" on Free | No such limit |
| Activity/audit export, usage page, app logo on consent | Exist, free to all |
| Team roles | Exist, free to all |
| Webhooks | Built, switched off |
| Storage GB; custom branding/white-label; MFA or SSO enforcement; SCIM; custom OAuth providers; advanced analytics; bulk users; compliance reports; data residency; on-premise; log streaming | **Not there as a customer feature** |
| SAML | Built, off, no customer page |
| Phone support, account manager, 99–99.99% uptime, faster replies | Promises by people; nothing in code |
| MAU (monthly active users) | Not counted |

## Never limited by plan
- **Security:** every sign-in method, MFA, passkeys, recovery keys, breached-password check, password/e-mail change, linked accounts, sessions, security alerts and logs, API-key revocation and IP allow-lists, app-secret rotation, sign-in and API protection limits.
- **Rights:** data export, deletion, privacy tools, billing page, cancelling.
- **Sign-in through any app.** Exceeding a limit never stops an end user signing in.

## Which plan counts
| State | Plan on? |
|---|---|
| Active, trial | Yes |
| Payment late / grace | Yes, 7 days after the paid-to date |
| Renewal off or cancelled at period end | Yes, until the paid time ends |
| Plan change booked | Old plan until the change date |
| Partly refunded | Yes |
| Pending, paused, expired, cancelled now, fully refunded, withdrawn | No: Free |

This is exactly `SubscriptionRenewals::runningSql()`; reuse it and write no second rule.

## The build
**1. One central check: repair `Entitlements`, do not write another.**
- Partner lookup: the running plan of the partner's owner (`tblPartnerTeamMembers.isRootAdmin=1`), only rows with `partnerID IS NULL`. Use it or `tblPartners.accountTier`, whichever is higher. `accountTier` becomes "plan given free by us".
- If several plans run, take the highest. Remove APCu and the old-JSON fallback. Errors still allow and log.
- Add `Entitlements::refusal($partnerID, $key, $count)`: null, or the sentence to show.
- Add `Entitlements::words($tierID)`: the plan's true feature lines, built from the same rows.

**2. Where it is called (only when something is added)**
| Limit | Place |
|---|---|
| `apps.max` | `OAuthClientManager::registerClient()`, only if `partnerID` is set and not first-party. Count active apps. Today it returns `false`, so give it a reason both callers can show (`partners/admin/oauth-clients.php`, `partners/api/oauth-client-actions.php`) |
| `team.members` | `partners/api/team-actions.php`, `partners/accept-invite.php`; display in `partners/admin/team.php` and `index.php`. Replaces `getMaxTeamMembers` |
| API requests an hour | `RateLimitMiddleware::getTier()`, `api_key` case. Every plan name needs a `tblRateLimitConfig` row or a mapping |
| Activity history | Already done in `LogRetention`; no new call |

Do the count and the insert under one lock per partner, so two clicks cannot pass the limit.

**3. Our own apps.** Apps with `isFirstParty=1` or no partner are never counted. If one of our apps sits under a partner, mark that partner Enterprise. Fix "change tier" to write `accountTier`. Nothing is added to `authorize-idp`, `token`, `userinfo`, `saml/*` or login.

**4. What a blocked person sees**
- Owner: "Your Basic plan includes 5 apps and you have 5. Your apps keep working. To add another, remove one or change plan." with a Billing link.
- Other team admin: the same, ending "Ask <owner's name>, who manages the plan."
- Invited person: "This team is full. Ask the person who invited you." The invitation stays valid until it expires.
- API: the existing 429, naming the plan. JSON refusals use 402, code `plan_limit`.
- Billing page: "Apps 3 of 5, team 4 of 10".

**5. After a downgrade or an ended plan**
- Apps and team members above the limit **all keep working**. They can be edited, have secrets replaced and be removed; only adding stops. Nothing is switched off or picked for deletion.
- API speed drops at once. Repeat breaches trigger growing blocks (up to 24 hours), so warn first.
- `PlanChanges::terms()`, the cancel page and the `renewal_off`/`plan_ended` e-mails say what is above the new limit and when older history goes.
- Entries made while paid keep their paid-for period (decision 4). Also correct the privacy page: it says "no grace period" but the code keeps 30 days.

**6. Price pages made true**
- `/pricing`, `/checkout` and `SIGNula.com/pricing.php` (cards and table) all print `Entitlements::words()`. Stop printing the free-text `features`.
- Remove every "not there" line above, the uptime row, "unlimited", "we'll notify you when approaching limits", and "special pricing" unless the owner confirms it.
- Say "All security features are on every plan, including Free."
- Fix matching claims in `docs/faq.php` ("2 OAuth providers") and `support/index.php` (reply times).
- `admin/payments/tiers.php`: replace the unenforced limit boxes with the real numbers, saved to `tblPlanFeatures`.
- Checkout must refuse a plan with `isActive=0`.

**7. Setup check page.** In `BillingSetup::plans()` add blockers: limits not enforced, or a plan on sale without its rows. This fits the owner's "block real payments until nothing is left to fix".

**8. Prerequisite (own issue, with #179).** Rewrite `partners/register.php`: signed-in person, real columns, `pending`, creator becomes owner. Repair `api-keys.php` and the invitation queries. Without this, sell nothing.

## Migration 086 (adds and switches; deletes nothing)
- Catalogue: add `team.members`; set `isActive=0` on features that do not exist and on `oauth.link_providers`, so nobody wires them up later.
- Plan rows for every tier, including hidden ones; rate-limit rows for missing names.
- `isActive=0` on plans taken off sale (existing subscribers keep theirs).
- Toggle on, `log_only` left **true**. The owner switches to enforcing after reading the log (project rule).
- Update the complete-install SQL; check replay and fresh install.

## Tests
- Integration `EntitlementsPlanTest`: every state in the table; grace day 7 and 8; owner's plan reaches the partner; a partner's own customer does not change it; given plan; highest wins; missing row; database error allows.
- Pages: at the limit, one below, and above after a downgrade (all still work, adding refused); both app forms; invite and accept; two at once; log-only blocks nothing; first-party never counted.
- **Sign-in guard:** partner over every limit on an ended plan; OIDC sign-in, token refresh, MFA, passkey, export and deletion still work.
- Price pages: each number shown equals the enforced one; no "not there" phrase appears; hidden plan refused at checkout; setup page blocks while log-only.
- `LogRetentionTest`: history after an ended plan.

## Order
(a) fix the check, migration, tests → (b) partner sign-up and invitations → (c) calls and messages → (d) price pages, admin form, setup blockers → (e) log-only period, then the owner switches it on. Use one GitHub issue and an independent check per block.

## Decisions only the owner can make
1. **Which plans to sell?** *Recommend Free, Basic, Premium, Pro; Enterprise becomes "Contact us"; Starter, Business, Platinum come off sale.* Customers get a clear ladder. Keeping all eight means overlapping prices and plans promising things that do not exist. First confirm nobody has bought one.
2. **What numbers?** *Recommend (Free/Basic/Premium/Pro): apps 2/5/10/20; team 5/10/25/50; API requests an hour 1,000/10,000/50,000/75,000; history 30 days/90 days/1 year/2 years.* Lower numbers push people to pay sooner; higher ones are kinder but give less reason to pay. The app limit is new; existing apps stay.
3. **Above the limit after a downgrade?** *Recommend everything keeps working, nothing new can be added.* Alternative: switch extras off after notice; that earns more upgrades but breaks customers' live sign-ins.
4. **Activity history when a plan ends?** *Recommend entries made while paying stay for the period paid for, then go.* Today they are trimmed to 30 days once the plan has been over for 30 days, so a Pro customer loses nearly two years of history. Keeping it means holding personal data longer, so the lawyer should see the wording.
5. **Support promises?** *Recommend the same e-mail support for all, with no uptime or phone promise.* Promise faster replies only if someone will do it; otherwise customers could claim they did not get what they paid for.
6. **Paused plan?** *Recommend Free limits while paused, everything kept.* Leaving paid limits on would give the plan away free.
7. **Sell now, or build more first?** After this work, paying buys more apps, team places, API speed and history only. *Recommend launching honestly with those, then building webhooks and custom branding next.* Waiting delays income; selling today's wording means charging for things customers will not receive.

### Main files
- web/private_html/billing/Entitlements.php
- web/private_html/auth/OAuthClientManager.php
- web/public_html/partners/api/team-actions.php
- web/public_html/SIGNula.com/pricing.php
- web/private_html/payments/BillingSetup.php