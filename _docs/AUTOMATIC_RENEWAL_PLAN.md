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
| 4 | Checkout: auto-renew box ticked by default, the agreement stated on the button, price including VAT, dates, how to cancel, the 14-day right; box off means a one-off purchase | Done for PayPal; cards since step 7. Not tried against a provider |
| 5 | Renewals, failed payments, a daily check against the provider | Done (migration 081). Not tried against a provider |
| 6 | Billing page with auto-renew on/off and cancel; deleting an account cancels at the provider | Done (migration 079). Not tried against a provider |
| 7 | Stripe: the same choice (#222, #223, #224 first) | Done; not tried against Stripe |
| 8 | Real refunds and credit notes | Done (migration 083). Not tried against a provider |
| 9 | Reminders, plan e-mails, 14-day withdrawal with full refund (all buyers), checkout and terms facts | Done (migration 084). Wording needs a lawyer. Not tried against a provider |
| 10 | Admin set-up check | Done. Not tried against a provider |
| 11 | Plan changes at the next renewal | Done for cards (migration 085). PayPal: not built. Not tried against Stripe |
| 12 | Provider sandbox test by the account holder | To do |

After these: enforce plan limits. Follow-ups: #225.

## Step 11: how it works, and what it leaves

`payments/PlanChanges.php`. Each change is a Stripe subscription schedule (current price to the paid-to date,
then the new one), so the subscription is not altered until then and releasing the schedule undoes it. Our plan
moves only when the first payment at the new price is recorded. Stopping a plan releases the schedule first; if
Stripe will not release it after three tries, turning renewal off cancels the subscription instead.

- PayPal plans say they cannot be changed online (revising needs the buyer's approval and a sandbox check).
- The admin users page's "Change tier" still sets only `tblUsers.accountTier`, not the subscription.
- A yearly customer may wait up to a year; there is no immediate upgrade.
- Newer Stripe API versions replace a phase's `iterations` with `duration`: change both together.
- Assumed, to confirm in step 12: Stripe refuses `cancel_at_period_end` while a schedule is attached; the
  checks listed in `_docs/setup/BILLING_SETUP.md` section 8.

## What step 1 leaves for later steps
- Provider date handling (Stripe invoice line period and both invoice layouts, PayPal next billing time) rests
  on search summaries of their documentation, not the documentation itself or a sandbox. Confirm in step 12.
- A plan that ends this way sends no "cancelled" e-mail and no `subscription.cancelled` partner webhook; the
  failed-payment e-mails after day 8 are never reached (step 5; step 9 added the ended-plan e-mail).
- A paused plan whose period has passed ends at once if made active (nothing pauses plans today).
- Most of `admin/api/tier-actions.php` calls the database with arguments in the wrong order, so it fails; only
  tier deletion was fixed. A refused deletion shows a general error, not the reason.
- A plan that ends here is now cancelled at the provider by the billing job (step 6).
- A payment that arrives after the end switches the plan back on only if the person has no other paid plan; if
  they do, it is refused and logged, so step 5 must handle that money.
- A plan that ends is now e-mailed about (step 9, `payments/PlanNotices.php`).

## Step 7: how it works, and what it leaves

- Box ticked: a Stripe subscription. Unticked: one payment (`mode: payment`); no subscription is made at Stripe
  and the plan is recorded as not renewing, so nothing can charge again.
- `CheckoutTerms::build()` sets every figure; `StripeProvider::createCheckoutSession()` is sent those and works
  nothing out again. VAT is a setting (#234): `Vat.php` works the price out and takes the VAT out of every sum
  recorded; no other code multiplies by a rate.
- A code comes off one payment only. Renewing: a Stripe coupon used once. It is refused together with a free
  trial. On one payment it is refused when it would leave nothing to pay. On a renewing plan a code for the whole
  first payment is accepted (the first period is free, then the full price); one that leaves less than Stripe takes
  (30p, $0.50, €0.50: `CheckoutTerms::tooSmallToTake()`) is refused. A use is held when the checkout is made and given back if the
  checkout expires or fails; a checkout with a code is open for one hour.
- Starting another card payment (or opening the checkout page with a code) closes this person's earlier open
  card checkouts first. If one cannot be checked or closed, no payment is started.
- Records hold what Stripe says it took. A free trial records nothing received (the pending row is closed at 0).
- Every request names API version `2025-02-24.acacia`; the webhook endpoint must be set to it
  (`_docs/setup/BILLING_SETUP.md`).

Step 12 must confirm (field names are from the official `stripe` package 17.7.0; behaviour is assumed):
- a once-only coupon comes off the first subscription invoice and no later one;
- `adaptive_pricing[enabled]=false` keeps the currency shown; a checkout with a trial reports `amount_total` 0;
- the expire call, the `checkout.session.expired` message, and the version chooser on the webhook endpoint.

Left:
- Money Stripe took that no plan could be given for is logged `critical`; the subscription is cancelled, and
  nothing is refunded automatically (step 8).
- Payment rows written before this step for trials still show the full price; none are corrected.
- Partner checkouts (`PartnerPaymentService`) are unchanged; they pass no tier and fail as before.

## Step 6: how it works, and what it leaves

- `payments/SubscriptionBilling.php` is the one place that stops or restarts payments. The page is
  `settings/billing.php` (`/account/billing` redirects to it).
- Off = PayPal suspend or Stripe `cancel_at_period_end`; on = PayPal activate or the same flag cleared, with a
  new agreement recorded and a recent sign-in. Cancel = PayPal cancel or Stripe delete (no refund, no proration).
- A plan shows "off" only once the provider has confirmed. What is not confirmed stays on the plan
  (`providerStopAsked`, or an ended plan or deleted account with `providerStoppedAt` empty) and `cron/billing.php`
  tries again, an hour later the first time and up to a day apart, until confirmed. **That job must be set up.**
- A provider "cancelled" or "expired" message keeps the paid time and turns renewal off.
- Asking to delete an account stops renewal at once (the owner's decision), paused at the provider where possible
  so the customer can turn it on again. Cancelling the request does not turn it back on.
- While a deletion is pending, renewal cannot be turned on and nothing can be bought (cancel the request first).
  The billing job also stops any plan still renewing on such an account: one first paid for after the request, or
  an account closed by the age rule. An account waiting for a parent's approval is left alone.
- Changes to one person's plan (customer, deletion request, job, administrator) take the same lock.
- A plan whose paid time is over, or for which Stripe is still collecting a payment, is cancelled rather than
  paused, because pausing would not stop that payment. The page says so. A payment taken before the stop still
  gives its period, without renewal; one that cannot be given a plan is recorded and logged for refunding.
- A lost reply when turning on is read again; if the provider cannot say, renewal is turned off again.
- A paused plan can be cancelled on the billing page, and no other plan can be bought until it is.
- Not done: a payment already under way when deletion is asked for (a card checkout left open, say) can still
  complete; the billing job then stops its renewal. Someone with a running plan and an older paused one sees only
  the running one on the billing page.
- Not done: an administrator setting a plan to "paused" tells the provider nothing; a cancel-at-period-end flag set in
  the Stripe dashboard is shown on the billing page (it asks Stripe) but not copied to our records.
- Assumed and to confirm in step 12: PayPal lets a suspended subscription be activated and takes no missed
  payment on activation; the next payment date after activating. SDK types confirm the paths, statuses and
  `cancel_at_period_end` (stripe 23.4.0, paypal-server-sdk 2.5.0).

## Step 5: how it works, and what it leaves

Already in place from steps 1, 4 and 6: ending plans after the 7 days, recording renewals and failed payments
from provider messages, retrying unconfirmed stops, and recording money that cannot renew a plan.

Step 5 added:
- `SubscriptionBilling::dailyCheck()`, run by `cron/billing.php` before anything is expired. Once a day for each
  plan PayPal or Stripe bills (hourly once past its paid-to date): records a payment we never heard of, shows a
  cancellation or a failed renewal, and stops again a renewal that is off here but still on there.
- A stopped plan is still looked at until its payments have been read once, a day or more after the stop.
- While a plan's payments cannot be read, nothing about it is changed. A plan ended for non-payment is then not
  cancelled at the provider for up to 3 days; after that it is, and the payments are still looked for.
- PayPal sign-ups with no plan a day after they were started are switched on if paid, otherwise cancelled and
  closed. One that was paid while the person has another plan is cancelled and logged as `critical` for a person
  to check; no payment row is written by this. One the buyer approved is left while it may still be paid, unless
  account deletion has been asked for (an account waiting for a parent's approval does not count).
- Card checkouts we never heard the end of are asked about after a day: paid ones are dealt with as their
  message would be, expired ones are marked cancelled.
- A cancelled plan is no longer switched back on by a late payment or status message. The exception is one the
  failed-payment steps cancelled, when the money is for later time.
- The site's own scheduler no longer tries to charge a plan PayPal or Stripe bills, or sends a payment reminder
  for a plan that will not renew.

Left:
- Step 12 must confirm: the id in PayPal's subscription transaction list is the sale id its messages carry (if
  not, a payment could be recorded twice); the shape of Stripe's invoice list.
- Not checked daily: refunds made on a provider's site whose message never arrives, one-off PayPal orders, card checkouts over 30 days old, and more than the
  last 12 paid Stripe invoices of a plan.
- An admin pause still tells the provider nothing (#230).

## What steps 2 and 3 leave for later steps

How it works: `PayPalProvider::createSubscription()` writes only the buyer's choice (`tblRenewalChoices`).
`activateSubscription()` makes our plan, once money has been taken; the return page (`subscription_id` in the
address) and the PayPal messages both use it.

Step 4 (the checkout choice):
- `payments/CheckoutTerms.php` is the one place for the price and words. Each pay button carries a fingerprint
  of its words; `checkout/process` rebuilds them and refuses a mismatch. **Change the words there.**
- Ticked on PayPal is a subscription; unticked is a one-off order. Both are in `tblRenewalChoices`.
- Discount codes are not supported on PayPal subscriptions (the owner's rule: first payment only). Cards: step 7.
- An unfinished PayPal subscription is cleared before another payment or capture
  (`PayPalProvider::clearEarlierSubscriptions()`). If PayPal refuses to cancel one nobody approved, it is given
  up after `APPROVAL_OPEN_SECONDS` (3 hours, an assumption). A tab that has already loaded PayPal's approval page
  could still approve it after that; the activation code then cancels it and flags the money.

For steps 5 and 8:
- Money recorded with no plan (description "Payment with no plan") and `critical` activity log lines need a
  person; no refund is made automatically.
- Unfinished subscriptions are now tidied by the daily check (step 5).
- `tblRenewalChoices` is in the personal data download (added in step 9).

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

Stripe: the version is now set (step 7).

## Refunds (step 8)

`payments/Refunds.php` is the one place a refund is asked for or recorded; `tblPaymentRefunds` holds one row
each. The row is saved before the provider is contacted, and a payment says money went back only once the
provider does. No clear answer stays `asked` ("do not refund again") until `Refunds::settle()` (billing job,
and before the payment is touched again) finds out. A full refund of the current period ends the plan and
renewal, whether made from the admin page (the box can be unticked) or at the provider. Credit notes are
`tblInvoices` rows of type `credit_note`, with their own numbers (`PREFIX-CN-…`), everything copied from the
invoice, made even while VAT is off.

To confirm in the sandbox (step 12): the event names below are sent; a Stripe invoice gives `payment_intent`;
`PAYMENT.SALE.REFUNDED` carries `sale_id` and `total_refunded_amount`; a 404 from PayPal's capture refund means
the payment is a sale; a repeated `PayPal-Request-Id` answers with the first refund (kept 45 days by the SDK's
notes; we repeat for one day only). A PayPal refund still unconfirmed after a day stays "not confirmed": check
it at PayPal and set the row's `status` by hand.

