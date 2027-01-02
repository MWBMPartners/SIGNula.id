# 🤝 SIGNula.id — Session Handoff (live status)

> **For every AI tool.** Read `.claude/STANDING_RULES.md`, then this file.
> Older history: `.claude/archive/` (latest: `HANDOFF_2026-12-31.md`).

_Last updated: 2027-01-02 · working branch `claude/alpha-wip` (from `alpha`)_

## Where we are
- `alpha` has the first roll-out fixes (PR #169) on the old-branch work (#160), and the automatic renewal work
  up to 63ccfd2. `beta`, `release-candidate` and `main` do not.
- Tested on PHP 8.3 with MariaDB (older work also MySQL 8). **Not** tested on PHP 8.4, DreamHost/Apache, or real
  email, payment or sign-in providers. Deploying needs migrations 051 to 087.
- PayPal, crypto, app password sign-in and API registration are off.
- Standing test failures: #173. The CORS tests in `Unit/API/ResponseTest` also fail now and then. Some unit
  tests leave `php -S` servers running.

## Decisions (#162)
Domain signula.id · social linking: admin setting, default sign in first · first-party **websites** skip
consent; phone/desktop apps ask one tap (rule 14) · services keep their own local accounts (rule 15) · first integration: iHymns · lock-out 15 minutes, growing · apps never collect
passwords · minimum age 13 · different user ID per app.

## ⏱️ Jobs in flight
None.

## Before our own apps connect (#257): built, on `claude/alpha-wip`
Account-deleted notice, e-mail change confirmed before it takes effect (migration 087), First-party box on
registration, profile photo and `picture`. **No independent check.** A notice on disconnect is not built: the
owner is deciding. Noticed, not fixed: `/avatar/{uuid}/{size}` has no rewrite rule in `.htaccess`, so under Apache
that form probably does not work.

## Automatic renewal (#220): where it stands
Plan: **`_docs/AUTOMATIC_RENEWAL_PLAN.md`** (read it before touching billing). Setup:
`_docs/setup/BILLING_SETUP.md`. Steps 1 to 11 are built, on `claude/alpha-wip`. Step 10 is the setup check page
`/admin/payments/setup`; real payments are blocked until it allows them. Step 11 is changing plan at the next
payment date, cards only (`payments/PlanChanges.php`, test `Integration/Pages/PlanChangePagesTest.php`). Step 10
was independently checked (Claude), its later fixes not. Step 5's last fix and steps 7 to 9 have had
**no independent check**; none has had a second review. Stand-in providers only: nothing about schedules has
been tried against Stripe (`BILLING_SETUP.md` section 8). **Before publishing:** the seller's address and
e-mail must be set, and a lawyer must confirm the wording.
An independent check (Claude) of step 11 found two places showing an old price or period after the change
date; both are fixed, the fixes not re-checked.
Follow-ups cleared on 2027-01-01 (#249; parts of #241, #225, #230; see CHANGELOG). An independent
check (Claude) found two faults in them; both fixed, those fixes not re-checked. The dunning e-mails are handed a
`/support` address that does not exist (no template read in the migrations uses it), and the partner dashboard
links to it. What is left is listed on each issue.
**Next:** step 12 (sandbox test by the account holder).
Open follow-ups: #225, #230, #241, #245, #246 (refunds while blocked), #247 (partner keys).

## Plan limits and partner sign-up
Built (#179, #254), on `claude/alpha-wip`, migration 086. Plan (with the owner's decisions of 2027-01-02):
`_docs/PLAN_LIMITS_PLAN.md`. Limits are **watched, not enforced**, until the owner sets `entitlements.log_only`
to `false` (`BILLING_SETUP.md`, "Plan limits"). `billing/Entitlements.php` is the one place limits are read.
An independent check (Claude) found it not clean (history deleted after a refund or withdrawal; old feature claims
at checkout); a re-check was not clean either. Both rounds are fixed; the second round's fixes are not re-checked. Not tried: two additions at the same moment, real
email, MySQL. Still broken on the Plans page: saving the custom-tier settings, and reordering (#255).
**Still broken:** creating and changing discount codes (`partners/api/discount-actions.php`, refused with 503).
Before repairing it, checkout must honour a partner's code only for that partner's sales
(`PaymentManager::validateDiscountCode` does not look at the partner). Also: `BaseController::getUserByApiKey`
asks for a column `tblAPIKeys` does not have, so it never signs anyone in; ownership transfer is refused where the
root-admin triggers exist; members of a suspended partner are sent to the application form and cannot see invoices;
there is no "Reject" button.

## VAT (#234): built, VAT off
VAT and whether prices include it are settings, changed at `/admin/payments/vat` (`web/private_html/payments/Vat.php`
is the one place VAT is worked out). Needs migration 082. Independently checked (Claude); not tried
against any provider or on MySQL. The owner does not yet know whether the business is VAT registered (#233), so it
stays off. Gaps: #238 (usage and plan-change invoices), #239 (PayPal/crypto
buyer address), #236 (EU VAT).

## Next steps (tracked in #162)
| # | Task |
|---|---|
| 1 | Put the client library into iHymns (`_docs/IHYMNS_INTEGRATION.md`); nothing in iHymns is changed yet |
| 2 | Age rule, 13 and over (#170): all 9 blocks built, off; second check, then the owner turns it on; needed before new sign-ups go through SIGNula |
| 3 | Apple sign-in (#178); privacy work (#81, #101); secrets cleanup (#171) |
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
