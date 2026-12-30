# Automatic renewal: the plan (#220)

Written so any person or AI tool can carry on. Current state is in `HANDOFF.md`.

## Owner decisions (30 December 2026)
- Paid services have optional auto-renew, **on by default**, for every renewable purchase.
- A failed renewal payment keeps the plan **7 days**, then it ends.
- Sell to UK and EU customers from the start: an online withdrawal button is part of the work, and EU VAT needs
  advice.
- The crypto (Coinbase) option stays hidden until the account is confirmed to work.
- Plan limits are enforced after the billing work, before paid tiers are advertised.
- Recommendations taken unless the owner says otherwise: switching auto-renew off suspends at the provider
  (reversible) until the period ends; no free trials with PayPal at first; discount codes follow their own
  duration setting (default: first payment only); existing subscribers keep their price; plan changes start at
  the next renewal; a full refund of the current period ends the plan and stops renewal.

PayPal stays switched off until this is finished.

## Steps
| # | Step | State |
|---|---|---|
| 1 | Paid periods end (`SubscriptionRenewals`, both cron jobs, migration 077) | Done |
| 2 | Database: provider plan ids, the buyer's renewal choice, an `auto_renew` default setting, unique provider subscription id | To do |
| 3 | PayPal Subscriptions calls and a test stand-in; check webhook signatures against the raw request body | To do |
| 4 | Checkout: auto-renew box ticked by default, the agreement stated on the button, price including VAT, dates, how to cancel, the 14-day right; box off means a one-off purchase | To do |
| 5 | Renewals, failed payments, a daily check against the provider | To do |
| 6 | Billing page with auto-renew on/off and cancel; deleting an account cancels at the provider | To do |
| 7 | Stripe: the same choice (#222, #223, #224 first) | To do |
| 8 | Real refunds | To do |
| 9 | Reminder 7 days before renewal, legal wording, EU withdrawal button (UK and EU buyers), VAT advice | To do |
| 10 | Admin set-up check | To do |
| 11 | Plan changes at the next renewal | To do |
| 12 | Provider sandbox test by the account holder | To do |

After these: enforce plan limits. Follow-ups: #225.

## What step 1 leaves for later steps
- Ending a plan here cancels nothing at a provider. Step 5 must cancel (or check) the provider subscription when
  a plan ends for non-payment, or a provider could go on charging someone who has been able to buy again.
- A payment that arrives after the end switches the plan back on only if the person has no other paid plan; if
  they do, it is refused and logged, so step 5 must handle that money.
- A provider "cancelled" message still ends access at once, even inside a paid period (step 6).
- Nothing e-mails the person when the job ends a plan (step 9).
