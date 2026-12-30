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
| 2 | Database: provider plan ids, the buyer's renewal choice, an `auto_renew` default setting, unique provider subscription id | Done (migration 078) |
| 3 | PayPal Subscriptions calls and a test stand-in; check webhook signatures against the raw request body | Done; not tried against PayPal |
| 4 | Checkout: auto-renew box ticked by default, the agreement stated on the button, price including VAT, dates, how to cancel, the 14-day right; box off means a one-off purchase | Done for PayPal; cards always renew until step 7. Not tried against a provider |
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
- Provider date handling (Stripe invoice line period and both invoice layouts, PayPal next billing time) rests
  on search summaries of their documentation, not the documentation itself or a sandbox. Confirm in step 12.
- Stripe API version still not pinned (#224): refunds and other messages may also have moved fields.
- A trial checkout is still recorded as a full payment (#222).
- A plan that ends this way sends no "cancelled" e-mail and no `subscription.cancelled` partner webhook; the
  failed-payment e-mails after day 8 are never reached (steps 5 and 9).
- A paused plan whose period has passed ends at once if made active (nothing pauses plans today).
- Most of `admin/api/tier-actions.php` calls the database with arguments in the wrong order, so it fails; only
  tier deletion was fixed. A refused deletion shows a general error, not the reason.
- Ending a plan here cancels nothing at a provider. Step 5 must cancel (or check) the provider subscription when
  a plan ends for non-payment, or a provider could go on charging someone who has been able to buy again.
- A payment that arrives after the end switches the plan back on only if the person has no other paid plan; if
  they do, it is refused and logged, so step 5 must handle that money.
- A provider "cancelled" message still ends access at once, even inside a paid period (step 6).
- Nothing e-mails the person when the job ends a plan (step 9).

## What steps 2 and 3 leave for later steps

How it works: `PayPalProvider::createSubscription()` writes only the buyer's choice (`tblRenewalChoices`).
`activateSubscription()` makes our plan, once money has been taken; the return page (`subscription_id` in the
address) and the PayPal messages both use it.

Step 4 (the checkout choice):
- `payments/CheckoutTerms.php` is the one place for the price and words. Each pay button carries a fingerprint
  of its words; `checkout/process` rebuilds them and refuses a mismatch. **Change the words there** when step 6
  adds a cancel button and step 9 the withdrawal button: today they say to contact support.
- Ticked on PayPal is a subscription; unticked is a one-off order. Both are in `tblRenewalChoices`.
- Discount codes are not supported on subscriptions or card payments (the owner's rule: first payment only).
- An unfinished PayPal subscription is cleared before another payment or capture
  (`PayPalProvider::clearEarlierSubscriptions()`). If PayPal refuses to cancel one nobody approved, it is given
  up after `APPROVAL_OPEN_SECONDS` (3 hours, an assumption). A tab that has already loaded PayPal's approval page
  could still approve it after that; the activation code then cancels it and flags the money.
- Card checkout still charges the plan price with no VAT and ignores the site's success and cancel addresses
  (#223); the words, the Order
  Summary and the record show what is really charged. Step 7 gives cards the choice.

For steps 5, 6 and 8:
- Nothing cancels at PayPal when a plan ends here or an account is deleted.
- A PayPal "cancelled" message still ends access at once.
- Money recorded with no plan (description "Payment with no plan") and `critical` activity log lines need a
  person; no refund is made. `PAYMENT.SALE.REFUNDED` is not handled.
- A subscription the buyer never approves, or whose first payment never succeeds, stays open until they choose
  again. No job checks it.
- `tblRenewalChoices` is not in the personal data download.

To confirm with a PayPal sandbox (step 12). The SDK's types confirm the plan and subscription endpoints, their
fields and statuses, and the money and date fields used. They do not cover, and this code assumes:
- catalogue products (`POST /v1/catalogs/products`);
- webhook signature checking and that it accepts the event spliced in as received;
- the event names, and that `PAYMENT.SALE.COMPLETED` carries `billing_agreement_id`, `create_time` and
  `amount.total`;
- the link named `approve`, and `subscription_id` added to the return address;
- how long a `PayPal-Request-Id` is remembered, whether an unapproved subscription can be cancelled, how long
  its approval page stays usable (3 hours assumed), whether `subscription_id` is added to the cancel address
  too, and when `next_billing_time` moves and failed payments are retried (the plan stops after 2 failures in a row).

Stripe: the SDK types (versions 14 and 23.4.0) confirm both invoice layouts and the line period step 1 reads.
Which version the account sends is still open (#224).

